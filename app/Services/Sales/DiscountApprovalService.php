<?php

namespace App\Services\Sales;

use App\Enums\InsurerOutcome;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\BrokerSchemeControl;
use App\Models\DiscountApproval;
use App\Models\InsurerQuoteSelection;
use App\Models\DiscountApprovalAudit;
use App\Models\InsurerQuoteOption;
use App\Models\PricingRule;
use App\Models\ProviderScheme;
use App\Models\Quotation;
use App\Models\Scopes\BrandScope;
use App\Models\Task;
use App\Models\User;
use App\Notifications\StaffNotification;
use App\Services\Commercial\LocalAdjustment;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Services\Pricing\SchemeCatalogue;
use App\Services\Quotes\OfferedMotorQuote;
use App\Services\Tasks\TaskService;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DiscountApprovalService
{
    public function __construct(
        private SalesAuthorityResolver $authority,
        private QuotedCustomerPrice $prices,
        private SchemeCatalogue $schemes,
        private LocalAdjustment $adjustments,
        private TaskService $tasks,
        private FeeFunding $funding,
    ) {}

    public function saveFee(Quotation $quotation, InsurerQuoteOption $option, User $user, ?string $amount): ?DiscountApproval
    {
        $this->guardQuote($quotation, $option);

        if ($this->prices->isAccepted($quotation)) {
            throw ValidationException::withMessages([
                'amount' => 'This accepted price stays as recorded.',
            ]);
        }

        $signed = Money::of($amount ?? '0');

        if ($signed === null || BigDecimal::of($signed)->abs()->isGreaterThan('100000')) {
            throw ValidationException::withMessages([
                'amount' => 'Enter a fee using pounds and pence, such as -100.00.',
            ]);
        }

        if (! BigDecimal::of($signed)->isNegative()) {
            $option->agent_fee_adjustment = BigDecimal::of($signed)->isZero() ? null : $signed;
            $option->save();
            $this->supersede($option, $user, ['pending', 'amend', 'approved', 'escalated'], 'The negative fee was removed.');

            return null;
        }

        $reduction = (string) BigDecimal::of($signed)->abs()->toScale(2);
        $price = $this->prices->explain($option);
        $standard = (string) ($price['standard_total'] ?? $price['customer_total']);

        if (Money::greaterThan($reduction, $standard)) {
            throw ValidationException::withMessages([
                'amount' => 'That reduction is larger than the customer price.',
            ]);
        }

        $split = $this->funding->assess($option, $price, $reduction);
        $proposed = (string) $split['proposed'];
        $insurerTotal = Money::of($option->total) ?? (string) $option->total;
        $manager = $this->authority->manager($user, (string) $quotation->brand_id);

        $pending = DiscountApproval::query()
            ->where('insurer_quote_option_id', $option->id)
            ->where('adjustment', 'fee')
            ->where('status', 'pending')
            ->latest()
            ->first();

        if ($pending instanceof DiscountApproval && (string) $pending->adjustment_amount === $reduction) {
            $option->agent_fee_adjustment = $signed;
            $option->save();
            $before = $pending->only(['existing_price', 'proposed_price']);
            $pending->fill([
                'existing_price' => $split['customer_before'],
                'proposed_price' => $proposed,
                'insurer_total' => $insurerTotal,
                'funding_source' => $split['source'],
                'funding_breakdown' => $split,
                'authority_limit' => $split['available'],
                'rule_version' => $this->ruleVersion($price),
                'reason' => $this->feeReason($reduction, $split),
            ])->save();
            $this->audit($pending, $user, 'updated', $before);

            return $pending;
        }

        if (! $manager instanceof User) {
            throw ValidationException::withMessages([
                'amount' => 'No manager is available to approve this reduction.',
            ]);
        }

        $this->supersede($option, $user, ['pending', 'amend', 'approved', 'escalated'], 'A new fee amount replaced the previous decision.');

        return DB::transaction(function () use ($quotation, $option, $user, $signed, $reduction, $standard, $proposed, $insurerTotal, $split, $price, $manager): DiscountApproval {
            $option->agent_fee_adjustment = $signed;
            $option->save();

            $approval = DiscountApproval::query()->create([
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'insurer_quote_option_id' => $option->id,
                'requested_by' => $user->id,
                'assigned_to' => $manager->id,
                'adjustment' => 'fee',
                'calculation_basis' => 'amount',
                'existing_price' => $split['customer_before'],
                'proposed_price' => $proposed,
                'adjustment_amount' => $reduction,
                'insurer_total' => $insurerTotal,
                'funding_source' => $split['source'],
                'funding_breakdown' => $split,
                'authority_limit' => $split['available'],
                'reason' => $this->feeReason($reduction, $split),
                'status' => 'pending',
                'expires_at' => now()->addDays(7),
                'rule_version' => $this->ruleVersion($price),
                'within_authority' => false,
            ]);
            $approval->task_id = $this->openFeeTask($quotation, $manager, $approval, $reduction, (string) $split['path'])->id;
            $approval->save();
            $this->audit($approval, $user, 'requested', null);

            return $approval;
        });
    }

    public function releaseOtherOptions(Quotation $quotation, InsurerQuoteOption $selected, User $user): void
    {
        DiscountApproval::query()
            ->where('quotation_id', $quotation->id)
            ->where('insurer_quote_option_id', '!=', $selected->id)
            ->where('adjustment', 'fee')
            ->whereIn('status', ['pending', 'approved', 'amend', 'escalated'])
            ->get()
            ->each(function (DiscountApproval $approval) use ($user): void {
                $this->close($approval, $user, 'superseded', 'The selected insurer changed, so this approval no longer applies.');
            });
    }

    /**
     * @param  array{adjustment: string, basis: string, value: string, reason: string}  $input
     */
    public function request(Quotation $quotation, InsurerQuoteOption $option, User $user, array $input): DiscountApproval
    {
        $this->guardQuote($quotation, $option);
        $brandId = (string) $quotation->brand_id;
        $profile = $this->authority->for($user, $brandId);
        $product = (string) $quotation->product?->code;

        if ($profile->configured && ! $profile->sells($product)) {
            throw ValidationException::withMessages([
                'adjustment' => 'You are not authorised to sell this product.',
            ]);
        }

        if ($option->outcome === InsurerOutcome::Declined || ! OfferedMotorQuote::allows($option)) {
            throw ValidationException::withMessages([
                'option' => 'An insurer decline cannot be discounted.',
            ]);
        }

        $price = $this->prices->explain($option);

        if (($price['excluded'] ?? false) === true) {
            throw ValidationException::withMessages([
                'option' => 'This scheme is excluded by a brokerage rule. It is not an insurer decline.',
            ]);
        }

        $adjustment = $input['adjustment'];
        $funding = $adjustment === 'discount' ? 'commission' : 'broker_fee';

        if ($adjustment === 'waiver' && ! $profile->amendBrokerFees) {
            throw ValidationException::withMessages([
                'adjustment' => 'You cannot amend broker fees.',
            ]);
        }

        $existing = (string) $price['customer_total'];
        $amount = $this->adjustments->money($input['basis'], $input['value'], $existing);

        if (BigDecimal::of($amount)->isLessThanOrEqualTo('0')) {
            throw ValidationException::withMessages([
                'value' => 'Enter an adjustment above zero.',
            ]);
        }

        $cap = $this->cap($option, $adjustment, $funding, $existing);

        if (Money::greaterThan($amount, $cap)) {
            throw ValidationException::withMessages([
                'value' => 'That adjustment is outside the permitted commission and compliance limit.',
            ]);
        }

        if ($funding === 'commission' && BigDecimal::of((string) ($price['commission_discount'] ?? '0'))->isGreaterThan('0')) {
            throw ValidationException::withMessages([
                'adjustment' => 'A discount is already included on this price.',
            ]);
        }

        if (DiscountApproval::query()->where('insurer_quote_option_id', $option->id)->where('status', 'approved')->exists()) {
            throw ValidationException::withMessages([
                'adjustment' => 'A discount is already approved for this price.',
            ]);
        }

        if (DiscountApproval::query()->where('insurer_quote_option_id', $option->id)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages([
                'adjustment' => 'An approval request is already open for this price.',
            ]);
        }

        $limit = $this->limit($profile, $adjustment);
        $within = $this->within($profile, $adjustment, $input['basis'], $input['value'], $amount);
        $proposed = $adjustment === 'increase' ? Money::sum($existing, $amount) : Money::minus($existing, $amount);
        $manager = $within ? null : $this->authority->manager($user, $brandId);

        if (! $within && ! $manager instanceof User) {
            throw ValidationException::withMessages([
                'adjustment' => 'No manager is available to approve this request.',
            ]);
        }

        return DB::transaction(function () use ($quotation, $option, $user, $input, $adjustment, $funding, $existing, $amount, $proposed, $limit, $within, $manager, $price): DiscountApproval {
            $approval = DiscountApproval::query()->create([
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'insurer_quote_option_id' => $option->id,
                'requested_by' => $user->id,
                'assigned_to' => $within ? $user->id : $manager?->id,
                'decided_by' => $within ? $user->id : null,
                'adjustment' => $adjustment,
                'calculation_basis' => $input['basis'],
                'existing_price' => $existing,
                'proposed_price' => $proposed,
                'adjustment_amount' => $amount,
                'insurer_total' => Money::of($option->total) ?? (string) $option->total,
                'funding_source' => $funding,
                'authority_limit' => $limit,
                'reason' => $input['reason'],
                'status' => $within ? 'approved' : 'pending',
                'decided_at' => $within ? now() : null,
                'expires_at' => $within ? null : now()->addDays(7),
                'rule_version' => $this->ruleVersion($price),
                'within_authority' => $within,
            ]);

            if (! $within && $manager instanceof User) {
                $approval->task_id = $this->openTask($quotation, $manager, $approval)->id;
                $approval->save();
            }

            $this->audit($approval, $user, $within ? 'applied' : 'requested', null);

            return $approval;
        });
    }

    /**
     * @param  array{confirm_loss?: bool, confirm_remittance?: bool, acknowledge_review?: bool}  $confirmation
     */
    public function decide(DiscountApproval $approval, User $user, string $decision, ?string $notes, array $confirmation = []): DiscountApproval
    {
        $approval->loadMissing('quotation.product', 'option');
        $quotation = $approval->quotation;
        $option = $approval->option;

        if (! $quotation instanceof Quotation || ! $option instanceof InsurerQuoteOption || $quotation->brand_id !== $approval->brand_id) {
            abort(404);
        }

        if ((string) Context::get('brand_id') !== (string) $approval->brand_id) {
            abort(404);
        }

        $director = $this->authority->isDirector($user, (string) $approval->brand_id);
        $open = $approval->status === 'pending' || ($approval->status === 'escalated' && $director);

        if (! $open) {
            throw ValidationException::withMessages([
                'decision' => $approval->status === 'escalated'
                    ? 'A director has to decide this loss.'
                    : 'This request has already been decided.',
            ]);
        }

        if ($approval->requested_by === $user->id) {
            throw ValidationException::withMessages([
                'decision' => 'You cannot approve your own request.',
            ]);
        }

        if (! $this->authority->canApprove($user, (string) $approval->brand_id) && ! $director) {
            abort(403);
        }

        if ($approval->expires_at !== null && $approval->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'decision' => 'This request has expired.',
            ]);
        }

        if ($decision === 'amend') {
            return $this->askForAmendment($approval, $user, $notes);
        }

        if ($decision === 'rejected') {
            return $this->close($approval, $user, 'rejected', $notes);
        }

        $price = $this->prices->explain($option);
        $insurerTotal = Money::of($option->total) ?? (string) $option->total;
        $fresh = $approval->adjustment === 'fee'
            ? $this->funding->assess($option, $price, (string) $approval->adjustment_amount)
            : null;
        $currentPrice = $fresh['customer_before'] ?? $price['customer_total'];

        if ((string) $approval->existing_price !== (string) $currentPrice || (string) $approval->insurer_total !== $insurerTotal || $approval->rule_version !== $this->ruleVersion($price)) {
            throw ValidationException::withMessages([
                'decision' => 'This approval is against an earlier price.',
            ]);
        }

        if (is_array($fresh) && (string) ($approval->funding_breakdown['uncovered'] ?? '0.00') !== (string) $fresh['uncovered']) {
            throw ValidationException::withMessages([
                'decision' => 'This approval is against an earlier price.',
            ]);
        }

        if ($decision === 'escalate') {
            return $this->escalate($approval, $user, $notes, $fresh ?? []);
        }

        if ($option->outcome === InsurerOutcome::Declined || ($price['excluded'] ?? false) === true) {
            throw ValidationException::withMessages([
                'decision' => 'An insurer decline or brokerage exclusion cannot be approved.',
            ]);
        }

        $cap = $this->cap($option, $approval->adjustment, $approval->funding_source, (string) $price['customer_total']);

        if (Money::greaterThan((string) $approval->adjustment_amount, $cap)) {
            throw ValidationException::withMessages([
                'decision' => 'That adjustment is outside the permitted commission and compliance limit.',
            ]);
        }

        if ($approval->adjustment !== 'fee' && $approval->funding_source === 'commission' && BigDecimal::of((string) ($price['commission_discount'] ?? '0'))->isGreaterThan('0')) {
            throw ValidationException::withMessages([
                'decision' => 'A discount is already included on this price.',
            ]);
        }

        if (is_array($fresh) && ($fresh['path'] ?? '') === 'loss') {
            $this->funding->authoriseLoss($user, (string) $approval->brand_id, $fresh, $notes, $confirmation, $this->authority);
            $fresh['authorised_shortfall'] = $fresh['uncovered'];
            $approval->funding_breakdown = $fresh;
            $approval->funding_source = 'broker_loss';
            $approval->save();
        } elseif (is_array($fresh)) {
            $fresh['authorised_shortfall'] = '0.00';
            $approval->funding_breakdown = $fresh;
            $approval->save();
        }

        return $this->close($approval, $user, 'approved', $notes);
    }

    /**
     * @param  array<string, mixed>  $price
     */
    public function ruleVersion(array $price): string
    {
        $ids = array_values(array_unique(array_filter(array_merge(
            is_array($price['applied_rule_ids'] ?? null) ? $price['applied_rule_ids'] : [],
            is_array($price['referral_rule_ids'] ?? null) ? $price['referral_rule_ids'] : [],
            is_array($price['exclusion_rule_ids'] ?? null) ? $price['exclusion_rule_ids'] : [],
        ), 'is_string')));

        if ($ids === []) {
            return 'none';
        }

        return PricingRule::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get()
            ->map(fn (PricingRule $rule): string => $rule->id.'@'.$rule->updated_at?->timestamp)
            ->implode('|');
    }

    private function close(DiscountApproval $approval, User $user, string $status, ?string $notes): DiscountApproval
    {
        return DB::transaction(function () use ($approval, $user, $status, $notes): DiscountApproval {
            $before = $approval->only(['status', 'proposed_price', 'existing_price']);
            $approval->fill([
                'status' => $status,
                'decided_by' => $user->id,
                'decided_at' => now(),
                'decision_notes' => $notes,
            ])->save();
            $this->finishTask($approval);
            $this->audit($approval, $user, $status, $before);

            if ($status === 'approved' && $approval->adjustment === 'fee') {
                $this->snapshot($approval);
            }

            return $approval;
        });
    }

    private function askForAmendment(DiscountApproval $approval, User $user, ?string $notes): DiscountApproval
    {
        return DB::transaction(function () use ($approval, $user, $notes): DiscountApproval {
            $before = $approval->only(['status']);
            $approval->fill([
                'status' => 'amend',
                'decided_by' => $user->id,
                'decided_at' => now(),
                'decision_notes' => $notes,
            ])->save();
            $task = $approval->task;

            if ($task instanceof Task && ! in_array($task->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
                $this->tasks->updateStatus($task, TaskStatus::Waiting);
            }

            $this->audit($approval, $user, 'amend', $before);

            return $approval;
        });
    }

    private function snapshot(DiscountApproval $approval): void
    {
        $quotation = $approval->quotation;

        if (! $quotation instanceof Quotation || $this->prices->isAccepted($quotation)) {
            return;
        }

        $selection = InsurerQuoteSelection::query()
            ->where('quotation_id', $quotation->id)
            ->where('insurer_quote_option_id', $approval->insurer_quote_option_id)
            ->whereNull('superseded_at')
            ->latest('selected_at')
            ->first();

        if (! $selection instanceof InsurerQuoteSelection) {
            return;
        }

        $stored = is_array($selection->snapshot) ? $selection->snapshot : [];
        $breakdown = is_array($approval->funding_breakdown) ? $approval->funding_breakdown : [];
        $stored['approved_customer_price'] = (string) $approval->proposed_price;
        $stored['agent_fee_adjustment'] = (string) $approval->option?->agent_fee_adjustment;
        $stored['fee_approved_at'] = now()->toIso8601String();
        $stored['broker_funded_shortfall'] = (string) ($breakdown['authorised_shortfall'] ?? $breakdown['uncovered'] ?? '0.00');
        $stored['margin_status'] = ($breakdown['margin_unknown'] ?? false) === true ? 'unknown' : 'recorded';
        $stored['insurer_premium'] = (string) $approval->insurer_total;
        $selection->annual_premium = $approval->proposed_price;
        $selection->snapshot = $stored;
        $selection->save();
    }

    /**
     * @param  list<string>  $statuses
     */
    private function supersede(InsurerQuoteOption $option, User $user, array $statuses, string $notes): void
    {
        DiscountApproval::query()
            ->where('insurer_quote_option_id', $option->id)
            ->where('adjustment', 'fee')
            ->whereIn('status', $statuses)
            ->get()
            ->each(function (DiscountApproval $approval) use ($user, $notes): void {
                $this->close($approval, $user, 'superseded', $notes);
            });
    }

    /**
     * @param  array<string, mixed>  $split
     */
    private function feeReason(string $reduction, array $split): string
    {
        $loss = ($split['path'] ?? '') === 'loss' ? ' Uncovered customer reduction '.$split['uncovered'].'.' : '';
        $margin = ($split['margin_unknown'] ?? false) === true ? ' Margin unknown.' : '';

        return 'Additional reduction '.$reduction.'. Broker fee '.$split['broker'].'. Commission '.$split['commission'].'.'.$loss.$margin;
    }

    /**
     * @param  array<string, mixed>  $position
     */
    private function escalate(DiscountApproval $approval, User $user, ?string $notes, array $position): DiscountApproval
    {
        if (($position['path'] ?? '') !== 'loss') {
            throw ValidationException::withMessages([
                'decision' => 'Only a loss-making reduction can be escalated to a director.',
            ]);
        }

        $quotation = $approval->quotation;
        $director = $quotation instanceof Quotation
            ? $this->authority->director($user, (string) $quotation->brand_id)
            : null;

        if (! $director instanceof User) {
            throw ValidationException::withMessages([
                'decision' => 'No director is available for this brand.',
            ]);
        }

        return DB::transaction(function () use ($approval, $user, $notes, $director, $quotation): DiscountApproval {
            $before = $approval->only(['status', 'assigned_to']);
            $approval->fill([
                'status' => 'escalated',
                'assigned_to' => $director->id,
                'decision_notes' => $notes,
            ])->save();
            $task = $approval->task;

            if ($task instanceof Task) {
                $task->fill([
                    'assigned_user_id' => $director->id,
                    'status' => TaskStatus::Open,
                    'title' => 'Director approval for a loss-making price reduction',
                ])->save();
            }

            $link = $quotation instanceof Quotation
                ? route('quotations.show', ['quotation' => $quotation, 'section' => 'results'])
                : url('/');
            $director->notify(new StaffNotification(
                'Loss approval escalated',
                'A brokerage loss needs director approval.',
                $link,
                ['approval_id' => $approval->id],
            ));
            $this->audit($approval, $user, 'escalated', $before);

            return $approval;
        });
    }

    private function openFeeTask(Quotation $quotation, User $manager, DiscountApproval $approval, string $reduction, string $path = 'funded'): Task
    {
        $link = route('quotations.show', ['quotation' => $quotation, 'section' => 'results']);
        $title = ($path === 'loss' ? 'Approve loss-making ' : 'Approve additional ').$this->spokenPounds($reduction).' price reduction';
        Context::add('brand_id', $quotation->brand_id);
        $task = $this->tasks->create([
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'assigned_user_id' => $manager->id,
            'title' => $title,
            'description' => $quotation->reference.' '.$link,
            'priority' => TaskPriority::High,
            'due_at' => now()->addDays(2),
        ], $quotation->customer);
        $manager->notify(new StaffNotification(
            'Approval requested',
            $title,
            $link,
            ['approval_id' => $approval->id],
        ));

        return $task;
    }

    private function spokenPounds(string $amount): string
    {
        $scaled = Money::of($amount) ?? $amount;
        $formatted = Money::format($scaled);

        return str_ends_with($scaled, '.00') ? (string) preg_replace('/\.00$/', '', $formatted) : $formatted;
    }

    private function finishTask(DiscountApproval $approval): void
    {
        $task = $approval->task;

        if (! $task instanceof Task || in_array($task->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
            return;
        }

        $this->tasks->updateStatus($task, TaskStatus::Completed);
    }

    private function openTask(Quotation $quotation, User $manager, DiscountApproval $approval): Task
    {
        $existing = $approval->task;

        if ($existing instanceof Task && ! in_array($existing->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
            return $existing;
        }

        $link = route('quotations.show', ['quotation' => $quotation, 'section' => 'results']);
        Context::add('brand_id', $quotation->brand_id);
        $task = $this->tasks->create([
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'assigned_user_id' => $manager->id,
            'title' => 'Approve discount on '.$quotation->reference,
            'description' => 'Review the requested adjustment. '.$link,
            'priority' => TaskPriority::High,
            'due_at' => now()->addDays(2),
        ], $quotation->customer);
        $manager->notify(new StaffNotification(
            'Approval requested',
            'Approve discount on '.$quotation->reference,
            $link,
            ['approval_id' => $approval->id],
        ));

        return $task;
    }

    /**
     * @param  array<string, mixed>|null  $before
     */
    private function audit(DiscountApproval $approval, User $user, string $action, ?array $before): void
    {
        DiscountApprovalAudit::query()->create([
            'brand_id' => $approval->brand_id,
            'discount_approval_id' => $approval->id,
            'user_id' => $user->id,
            'action' => $action,
            'original_value' => $approval->existing_price,
            'proposed_value' => $approval->proposed_price,
            'funding_source' => $approval->funding_source,
            'reason' => $approval->reason,
            'rule_version' => $approval->rule_version,
            'before' => $before,
            'after' => $approval->only(['status', 'existing_price', 'proposed_price', 'adjustment_amount', 'funding_source', 'decided_by']),
        ]);
    }

    private function guardQuote(Quotation $quotation, InsurerQuoteOption $option): void
    {
        $quotation->loadMissing('latestVersion', 'product');

        if ($option->quote_version_id !== $quotation->latestVersion?->id || $quotation->brand_id === null) {
            throw ValidationException::withMessages([
                'option' => 'Choose a price from the current quotation.',
            ]);
        }
    }

    private function cap(InsurerQuoteOption $option, string $adjustment, string $funding, string $base): string
    {
        $cap = $adjustment === 'increase' ? $base : $base;
        $option->loadMissing('quoteVersion.quotation');
        $quotation = $option->quoteVersion?->quotation;
        $key = $quotation === null ? null : $this->schemes->keyForQuote($option);

        if ($quotation === null || $key === null) {
            return $cap;
        }

        $scheme = ProviderScheme::query()
            ->withoutGlobalScope(BrandScope::class)
            ->with('control')
            ->where('brand_id', $quotation->brand_id)
            ->where('provider_key', $key)
            ->first();
        $control = $scheme?->control;

        if (! $control instanceof BrokerSchemeControl || $control->permitted_limit === null || $control->approved_at === null || $control->adjustment_status !== 'active') {
            return $cap;
        }

        if ($control->funding_source === $funding && $control->adjustment_direction === ($adjustment === 'increase' ? 'increase' : 'discount')) {
            return Money::greaterThan($cap, (string) $control->permitted_limit) ? (string) $control->permitted_limit : $cap;
        }

        return $cap;
    }

    private function limit(SalesAuthorityProfile $profile, string $adjustment): string
    {
        return match ($adjustment) {
            'waiver' => $profile->maxFeeWaiver,
            'increase' => $profile->maxPriceIncrease,
            default => $profile->maxFixedDiscount,
        };
    }

    private function within(SalesAuthorityProfile $profile, string $adjustment, string $basis, string $requested, string $amount): bool
    {
        if (! $profile->configured) {
            return false;
        }

        $limit = $this->limit($profile, $adjustment);

        if ($basis === 'percent') {
            if ($adjustment !== 'discount' || BigDecimal::of($profile->maxPercentDiscount)->isLessThanOrEqualTo('0')) {
                return false;
            }

            if (BigDecimal::of($requested)->isGreaterThan($profile->maxPercentDiscount)) {
                return false;
            }

            return BigDecimal::of($profile->maxFixedDiscount)->isLessThanOrEqualTo('0') || ! Money::greaterThan($amount, $profile->maxFixedDiscount);
        }

        return BigDecimal::of($limit)->isGreaterThan('0') && BigDecimal::of($amount)->isLessThanOrEqualTo($limit);
    }
}

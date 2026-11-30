<?php

namespace App\Services\Sales;

use App\Enums\InsurerOutcome;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\BrokerReferral;
use App\Models\BrokerReferralEvent;
use App\Models\InsurerQuoteOption;
use App\Models\PricingRule;
use App\Models\Quotation;
use App\Models\Task;
use App\Models\User;
use App\Notifications\StaffNotification;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Services\Quotes\OfferedMotorQuote;
use App\Services\Tasks\TaskService;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BrokerReferralService
{
    public function __construct(
        private QuotedCustomerPrice $prices,
        private SalesAuthorityResolver $authority,
        private TaskService $tasks,
        private DiscountApprovalService $versions,
    ) {}

    public function sync(Quotation $quotation): void
    {
        $quotation->loadMissing('latestVersion.options', 'product');
        $version = $quotation->latestVersion;

        if ($version !== null) {
            $version->setRelation('quotation', $quotation);
            $version->options->each(function (InsurerQuoteOption $option) use ($version): void {
                $option->setRelation('quoteVersion', $version);
            });
            $this->prices->prepare($version->options);
        }

        foreach ($quotation->latestVersion?->options ?? [] as $option) {
            if (! $option instanceof InsurerQuoteOption || ! OfferedMotorQuote::allows($option)) {
                continue;
            }

            $price = $this->prices->explain($option);
            $ids = array_values(array_unique(array_filter(array_merge(
                is_array($price['referral_rule_ids'] ?? null) ? $price['referral_rule_ids'] : [],
                is_array($price['exclusion_rule_ids'] ?? null) ? $price['exclusion_rule_ids'] : [],
            ), 'is_string')));

            foreach ($ids as $ruleId) {
                $this->ensure($quotation, $option, $ruleId, $price);
            }
        }
    }

    /**
     * @param  array{kind: string, reason: string, evidence: ?string}  $input
     */
    public function open(Quotation $quotation, InsurerQuoteOption $option, User $user, array $input): BrokerReferral
    {
        $quotation->loadMissing('product');
        $profile = $this->authority->for($user, (string) $quotation->brand_id);

        if (! $profile->requestOverrides && ! $user->hasPermission('products.configure', (string) $quotation->brand_id)) {
            abort(403);
        }

        if ($option->quote_version_id !== $quotation->latestVersion?->id) {
            throw ValidationException::withMessages([
                'option' => 'Choose a price from the current quotation.',
            ]);
        }

        if ($option->outcome === InsurerOutcome::Declined) {
            throw ValidationException::withMessages([
                'option' => 'An insurer decline cannot be referred for broker approval.',
            ]);
        }

        $existing = BrokerReferral::query()
            ->where('insurer_quote_option_id', $option->id)
            ->where('kind', $input['kind'])
            ->whereIn('status', ['open', 'more_information', 'referred_to_insurer', 'awaiting_insurer'])
            ->first();

        if ($existing instanceof BrokerReferral) {
            return $existing;
        }

        return $this->create($quotation, $option, $user, $input['kind'], $input['reason'], $input['evidence'] ?? null, null, $option->outcome?->value);
    }

    public function decide(BrokerReferral $referral, User $user, string $decision, string $notes): BrokerReferral
    {
        $referral->loadMissing('quotation', 'option');

        if ((string) Context::get('brand_id') !== (string) $referral->brand_id || $referral->quotation?->brand_id !== $referral->brand_id) {
            abort(404);
        }

        if (in_array($referral->status, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages([
                'decision' => 'This referral has already been decided.',
            ]);
        }

        if ($referral->requested_by === $user->id && $decision === 'approved') {
            throw ValidationException::withMessages([
                'decision' => 'You cannot approve your own referral.',
            ]);
        }

        if (! $this->authority->canApprove($user, (string) $referral->brand_id)) {
            abort(403);
        }

        $option = $referral->option;

        if ($decision === 'approved') {
            if ($referral->kind === 'scheme_exclusion' || $option?->outcome === InsurerOutcome::Declined) {
                throw ValidationException::withMessages([
                    'decision' => 'Approving this referral does not override a brokerage exclusion or an insurer decline.',
                ]);
            }

            if ($option instanceof InsurerQuoteOption && ($this->prices->explain($option)['excluded'] ?? false) === true) {
                throw ValidationException::withMessages([
                    'decision' => 'Approving this referral does not override a brokerage exclusion or an insurer decline.',
                ]);
            }
        }

        return DB::transaction(function () use ($referral, $user, $decision, $notes): BrokerReferral {
            $before = ['status' => $referral->status];
            $referral->fill([
                'status' => $decision,
                'decided_by' => $user->id,
                'decided_at' => now(),
                'decision_notes' => $notes,
            ])->save();
            $this->event($referral, $user, $decision, $notes, $before);
            $this->finishTask($referral, $decision);

            return $referral;
        });
    }

    /**
     * @param  array<string, mixed>  $price
     */
    private function ensure(Quotation $quotation, InsurerQuoteOption $option, string $ruleId, array $price): void
    {
        $exists = BrokerReferral::query()
            ->where('insurer_quote_option_id', $option->id)
            ->where('pricing_rule_id', $ruleId)
            ->exists();

        if ($exists) {
            return;
        }

        $rule = PricingRule::query()->find($ruleId);

        if (! $rule instanceof PricingRule) {
            return;
        }

        $kind = match ($rule->rule_type) {
            'licensing_referral' => 'licensing',
            'age_band' => 'age',
            'scheme_exclusion' => 'scheme_exclusion',
            default => 'other',
        };
        $response = is_array($option->response_data) ? $option->response_data : [];
        $actor = $quotation->creator instanceof User ? $quotation->creator : null;

        $this->create(
            $quotation,
            $option,
            $actor,
            $kind,
            (string) ($rule->rationale ?: $rule->name),
            null,
            $rule,
            $option->outcome?->value,
            $this->versions->ruleVersion($price),
            $response,
        );
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function create(
        Quotation $quotation,
        InsurerQuoteOption $option,
        ?User $actor,
        string $kind,
        string $reason,
        ?string $evidence,
        ?PricingRule $rule,
        ?string $outcome,
        ?string $version = null,
        array $response = [],
    ): BrokerReferral {
        $manager = $actor instanceof User
            ? ($this->authority->manager($actor, (string) $quotation->brand_id) ?? $actor)
            : $this->authority->anyManager((string) $quotation->brand_id);

        if (! $manager instanceof User) {
            return BrokerReferral::query()->create([
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'insurer_quote_option_id' => $option->id,
                'pricing_rule_id' => $rule?->id,
                'requested_by' => $actor?->id,
                'kind' => $kind,
                'provider' => $option->provider,
                'insurer_name' => $response['insurer_name'] ?? $option->insurer?->name,
                'scheme_code' => $response['scheme_id'] ?? $response['scheme'] ?? null,
                'reason' => $reason,
                'evidence' => $evidence,
                'status' => 'open',
                'rule_version' => $version ?? 'none',
                'insurer_outcome' => $outcome,
            ]);
        }

        return DB::transaction(function () use ($quotation, $option, $actor, $kind, $reason, $evidence, $rule, $outcome, $version, $response, $manager): BrokerReferral {
            $referral = BrokerReferral::query()->create([
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'insurer_quote_option_id' => $option->id,
                'pricing_rule_id' => $rule?->id,
                'requested_by' => $actor?->id,
                'assigned_to' => $manager->id,
                'kind' => $kind,
                'provider' => $option->provider,
                'insurer_name' => $response['insurer_name'] ?? $option->insurer?->name,
                'scheme_code' => $response['scheme_id'] ?? $response['scheme'] ?? null,
                'reason' => $reason,
                'evidence' => $evidence,
                'status' => 'open',
                'rule_version' => $version ?? 'none',
                'insurer_outcome' => $outcome,
            ]);
            $referral->task_id = $this->openTask($quotation, $manager, $referral)->id;
            $referral->save();
            $this->event($referral, $actor, 'opened', $reason, null);

            return $referral;
        });
    }

    private function openTask(Quotation $quotation, User $manager, BrokerReferral $referral): Task
    {
        $existing = $referral->task;

        if ($existing instanceof Task && ! in_array($existing->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
            return $existing;
        }

        $link = route('quotations.show', ['quotation' => $quotation, 'section' => 'results']);
        Context::add('brand_id', $quotation->brand_id);
        $task = $this->tasks->create([
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'assigned_user_id' => $manager->id,
            'title' => 'Review referral on '.$quotation->reference,
            'description' => $referral->reason.' '.$link,
            'priority' => TaskPriority::High,
            'due_at' => now()->addDays(2),
        ], $quotation->customer);
        $manager->notify(new StaffNotification(
            'Referral opened',
            'Review referral on '.$quotation->reference,
            $link,
            ['referral_id' => $referral->id],
        ));

        return $task;
    }

    private function finishTask(BrokerReferral $referral, string $decision): void
    {
        $task = $referral->task;

        if (! $task instanceof Task || in_array($task->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
            return;
        }

        $status = in_array($decision, ['approved', 'rejected'], true) ? TaskStatus::Completed : TaskStatus::Waiting;
        $this->tasks->updateStatus($task, $status);
    }

    /**
     * @param  array<string, mixed>|null  $before
     */
    private function event(BrokerReferral $referral, ?User $user, string $action, ?string $notes, ?array $before): void
    {
        BrokerReferralEvent::query()->create([
            'brand_id' => $referral->brand_id,
            'broker_referral_id' => $referral->id,
            'user_id' => $user?->id,
            'action' => $action,
            'notes' => $notes,
            'before' => $before,
            'after' => ['status' => $referral->status],
        ]);
    }
}

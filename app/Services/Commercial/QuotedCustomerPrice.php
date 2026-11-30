<?php

namespace App\Services\Commercial;

use App\Enums\ESignPackStatus;
use App\Enums\PurchaseStatus;
use App\Models\BrokerSchemeControl;
use App\Models\ESignPack;
use App\Models\InsurerQuoteConfirmation;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\ProviderScheme;
use App\Models\Quotation;
use App\Models\Scopes\BrandScope;
use App\Services\Pricing\PricingRuleEvaluator;
use App\Services\Pricing\SchemeCatalogue;
use App\Services\Quotes\OfferedMotorQuote;
use App\Services\Sales\SelectionGate;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * Separates the insurer's returned premium from the customer total.
 * IPT and insurer fees stay as returned. Published local rules and one
 * authorised scheme adjustment are applied to the customer total only.
 */
class QuotedCustomerPrice
{
    /** @var array<string, Collection<string, ProviderScheme>> */
    private array $schemesByBrand = [];

    /** @var array<string, bool> */
    private array $protectedQuotations = [];

    /** @var array<string, array<string, mixed>> */
    private array $explained = [];

    /** @var array<string, array<string, mixed>> */
    private array $displayed = [];

    private bool $prepared = false;

    public function __construct(
        private RuleResolver $rules,
        private SchemeCatalogue $schemes,
        private PricingRuleEvaluator $pricingRules,
        private SelectionGate $sales,
    ) {}

    public function prepare(iterable $options): void
    {
        $models = collect($options)->filter(fn (mixed $option): bool => $option instanceof InsurerQuoteOption)->values();

        if ($models->isEmpty()) {
            return;
        }

        $this->prepared = true;
        $this->explained = [];
        $this->displayed = [];
        $this->sales->remember($models->pluck('id'));
        $brandIds = $models
            ->map(fn (InsurerQuoteOption $option): ?string => $option->quoteVersion?->quotation?->brand_id)
            ->filter(fn (?string $brandId): bool => is_string($brandId) && $brandId !== '')
            ->unique()
            ->values();

        foreach ($brandIds as $brandId) {
            $this->schemesForBrand($brandId);
            $this->pricingRules->rememberBrand($brandId);
            $this->rules->rememberBrand($brandId);
        }
    }

    public function isAccepted(Quotation $quotation): bool
    {
        return $this->priceIsProtected($quotation);
    }

    /**
     * @return array<string, mixed>
     */
    public function explain(InsurerQuoteOption $option): array
    {
        $key = (string) $option->getKey();

        if ($this->prepared && $key !== '' && array_key_exists($key, $this->explained)) {
            return $this->explained[$key];
        }

        $returned = Money::of($option->total ?? $option->gross_premium) ?? '0.00';
        $result = $this->commercial($option, $returned);
        $option->loadMissing('quoteVersion.quotation');
        $audience = $option->quoteVersion?->quotation?->source === 'quote_buy' ? 'customer' : 'agent';
        $decision = $this->schemeDecision($option, $result['customer_total'], $audience);
        $explained = $this->present($option, $result, $returned, $decision, $audience);

        if ($this->prepared && $key !== '') {
            $this->explained[$key] = $explained;
        }

        return $explained;
    }

    /**
     * @return array{amount: string, original: string, applied: bool, label: ?string, issue: ?string, price: array<string, mixed>}
     */
    public function display(InsurerQuoteOption $option): array
    {
        $key = (string) $option->getKey();

        if ($this->prepared && $key !== '' && array_key_exists($key, $this->displayed)) {
            return $this->displayed[$key];
        }

        $locked = $this->lockedSelection($option);
        $shown = $locked;

        if ($shown === null) {
            $price = $this->explain($option);
            $amount = ($price['adjustment_applied'] ?? false) === true
                ? (string) $price['customer_total']
                : (Money::of($option->total) ?? (string) $price['customer_total']);
            $shown = [
                'amount' => $amount,
                'original' => (string) $price['original_total'],
                'applied' => ($price['adjustment_applied'] ?? false) === true,
                'label' => $price['adjustment_label'],
                'issue' => $price['adjustment_issue'],
                'excluded' => ($price['excluded'] ?? false) === true,
                'referral' => ($price['referral'] ?? false) === true,
                'price' => $price,
            ];
        }

        if ($this->prepared && $key !== '') {
            $this->displayed[$key] = $shown;
        }

        return $shown;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public function forStoredResult(Quotation $quotation, array $result): array
    {
        $premium = is_numeric($result['premium'] ?? null) ? Money::of((string) $result['premium']) : null;
        $plain = [
            'customer_total' => $premium ?? '0.00',
            'original_total' => $premium ?? '0.00',
            'adjustment_applied' => false,
            'adjustment_label' => null,
            'adjustment_issue' => null,
        ];

        if (($result['status'] ?? '') !== 'quoted' || $premium === null || BigDecimal::of($premium)->isLessThanOrEqualTo('0')) {
            return $plain;
        }

        $quotation->loadMissing('latestVersion.options', 'product');
        $scheme = trim((string) ($result['scheme_id'] ?? $result['scheme'] ?? ''));
        $insurer = trim((string) ($result['insurer'] ?? ''));
        $match = $quotation->latestVersion?->options?->first(function (InsurerQuoteOption $option) use ($premium, $scheme, $insurer): bool {
            $response = is_array($option->response_data) ? $option->response_data : [];
            $optionScheme = trim((string) ($response['scheme_id'] ?? $response['scheme'] ?? ''));

            return OfferedMotorQuote::allows($option)
                && Money::of($option->total) === $premium
                && $optionScheme === $scheme
                && trim((string) ($response['insurer_name'] ?? $option->insurer?->name ?? '')) === $insurer;
        });

        if ($match instanceof InsurerQuoteOption) {
            $locked = $this->lockedStored($quotation, $premium, $scheme, $insurer);

            if ($locked !== null) {
                return $locked;
            }

            $price = $this->explain($match);

            return [
                'customer_total' => ($price['adjustment_applied'] ?? false) === true ? $price['customer_total'] : $premium,
                'original_total' => $premium,
                'adjustment_applied' => ($price['adjustment_applied'] ?? false) === true,
                'adjustment_label' => $price['adjustment_label'],
                'adjustment_issue' => $price['adjustment_issue'],
                'excluded' => ($price['excluded'] ?? false) === true,
                'exclusion_reason' => $price['exclusion_reason'] ?? null,
                'referral' => ($price['referral'] ?? false) === true,
                'referral_reason' => $price['referral_reason'] ?? null,
                'badges' => $price['rule_badges'] ?? [],
                'selection_blocked' => ($price['selection_blocked'] ?? false) === true,
                'customer_review' => ($price['customer_review'] ?? false) === true,
                'pending_approval' => ($price['pending_approval'] ?? false) === true,
                'approval_message' => $price['approval_message'] ?? null,
            ];
        }

        return $this->priceWithoutOption($quotation, $result, $premium);
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(BrokerSchemeControl $control): array
    {
        $control->loadMissing('scheme');
        $decision = $this->decide($control, $control->scheme, '1200.00', 'agent');

        return $decision;
    }

    /**
     * @return array<string, mixed>
     */
    private function commercial(InsurerQuoteOption $option, string $returned): array
    {
        $blank = [
            'applied' => false,
            'insurer_premium' => $this->money($option->gross_premium),
            'ipt' => $this->money($option->ipt),
            'insurer_fees' => $this->money($option->fees),
            'broker_fees' => '0.00',
            'discount' => '0.00',
            'customer_total' => $returned,
            'note' => 'Commercial rules are not applied to a demonstration or test result.',
            'lines' => [],
        ];

        if (! in_array($option->result_source, ['uat', 'production'], true) || $option->gross_premium === null || $option->gross_premium === '') {
            return $blank;
        }

        $option->loadMissing('quoteVersion.quotation');
        $quotation = $option->quoteVersion?->quotation;

        if ($quotation === null) {
            return $blank;
        }

        $resolved = $this->rules->resolve(new RuleContext(
            brandId: (string) $quotation->brand_id,
            productId: $quotation->product_id,
            insurerId: $option->insurer_id,
            schemeId: $option->scheme_id,
            channel: $quotation->source === 'quote_buy' ? 'direct' : 'telephone',
            transactionType: 'new_business',
            sampleAmount: $returned,
        ));

        $brokerFees = '0.00';
        $lines = [];

        foreach ($resolved['fees'] as $fee) {
            if (! is_array($fee)) {
                continue;
            }

            $amount = $this->money($fee['amount'] ?? 0);
            $brokerFees = $this->money((float) $brokerFees + (float) $amount);
            $lines[] = (string) ($fee['name'] ?? 'Published fee').': '.$amount.'. '.(string) ($fee['reason'] ?? '');
        }

        $discount = '0.00';

        if (is_array($resolved['discount'] ?? null)) {
            $discount = $this->money($resolved['discount']['amount'] ?? 0);
            $lines[] = (string) ($resolved['discount']['name'] ?? 'Published discount').': '.$discount.'. The insurer premium is unchanged.';
        }

        foreach ($resolved['recorded'] ?? [] as $recorded) {
            if (is_array($recorded)) {
                $lines[] = (string) ($recorded['name'] ?? 'Recorded rule').': not deducted from the insurer premium.';
            }
        }

        foreach ($resolved['conflicts'] ?? [] as $conflict) {
            $lines[] = (string) $conflict;
        }

        return [
            'applied' => true,
            'insurer_premium' => $returned,
            'ipt' => $this->money($option->ipt),
            'insurer_fees' => $this->money($option->fees),
            'broker_fees' => $brokerFees,
            'discount' => $discount,
            'customer_total' => $this->money(max(0, (float) $returned + (float) $brokerFees - (float) $discount)),
            'note' => 'IPT is the amount returned by the insurer and is not added again. The insurer premium is unchanged.',
            'lines' => $lines,
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function present(InsurerQuoteOption $option, array $result, string $returned, array $decision, string $audience): array
    {
        $result['original_total'] = $returned;
        $result['adjustment_applied'] = $decision['applied'] === true;
        $result['adjustment_label'] = $decision['label'];
        $result['adjustment_issue'] = $decision['issue'];
        $result['adjustment_amount'] = $decision['amount'];
        $result['funding_source'] = $decision['funding_source'];
        $result['rule_id'] = $decision['rule_id'];
        $result['rule_updated_at'] = $decision['rule_updated_at'];
        $result['broker_charge'] = $decision['broker_charge'];
        $result['commission_discount'] = $decision['commission_discount'];
        $result['ipt_known'] = $option->ipt !== null && $option->ipt !== '';
        $result['fees_known'] = $option->fees !== null && $option->fees !== '';
        $result['broker_fee_known'] = $option->broker_fee !== null && $option->broker_fee !== '';

        if ($decision['applied'] === true) {
            $result['applied'] = true;
            $result['customer_total'] = $decision['customer_total'];
            $result['discount'] = Money::sum($result['discount'], $decision['commission_discount']);
            $result['broker_fees'] = Money::sum($result['broker_fees'], $decision['broker_charge']);
            $result['lines'][] = $decision['label'].'. The insurer premium, IPT and insurer fees are unchanged.';
            $result['note'] = 'The insurer premium is unchanged. IPT returned by the insurer is not added again.';
        }

        $rules = in_array($option->result_source, ['uat', 'production', 'manual'], true)
            ? $this->pricingRules->apply($option, (string) $result['customer_total'], $audience)
            : [
                'excluded' => false,
                'exclusion_reason' => null,
                'referral' => false,
                'referral_reason' => null,
                'badges' => [],
                'matches' => [],
                'issue' => null,
                'applied' => false,
                'referral_rule_ids' => [],
                'exclusion_rule_ids' => [],
                'applied_rule_ids' => [],
            ];
        $result['excluded'] = $rules['excluded'] === true;
        $result['exclusion_reason'] = $rules['exclusion_reason'];
        $result['referral'] = $rules['referral'] === true;
        $result['referral_reason'] = $rules['referral_reason'];
        $result['rule_badges'] = $rules['badges'];
        $result['rule_matches'] = $rules['matches'];
        $result['referral_rule_ids'] = $rules['referral_rule_ids'] ?? [];
        $result['exclusion_rule_ids'] = $rules['exclusion_rule_ids'] ?? [];
        $result['applied_rule_ids'] = $rules['applied_rule_ids'] ?? [];

        if ($rules['issue'] !== null) {
            $result['adjustment_issue'] = trim(((string) ($result['adjustment_issue'] ?? '')).' '.$rules['issue']);
        }

        if ($rules['excluded'] !== true && $rules['applied'] === true) {
            $result['applied'] = true;
            $result['adjustment_applied'] = true;
            $result['customer_total'] = $rules['customer_total'];
            $result['adjustment_label'] = implode(' · ', array_values(array_filter([$result['adjustment_label'], $rules['label']], fn (mixed $part): bool => filled($part))));
            $result['adjustment_amount'] = Money::sum((string) ($result['adjustment_amount'] ?? '0.00'), $rules['commission_discount'], $rules['broker_charge']);
            $result['discount'] = Money::sum($result['discount'], $rules['commission_discount']);
            $result['broker_fees'] = Money::sum($result['broker_fees'], $rules['broker_charge']);
            $result['commission_discount'] = Money::sum((string) ($result['commission_discount'] ?? '0.00'), $rules['commission_discount']);
            $result['broker_charge'] = Money::sum((string) ($result['broker_charge'] ?? '0.00'), $rules['broker_charge']);
            $result['lines'][] = $rules['label'].'. The insurer premium is unchanged.';
            $result['note'] = 'The insurer premium is unchanged. IPT returned by the insurer is not added again.';
        }

        return $this->sales->decorate($option, $result);
    }

    /**
     * @return array<string, mixed>
     */
    private function schemeDecision(InsurerQuoteOption $option, string $base, string $audience): array
    {
        $idle = $this->idle($base);

        if (! in_array($option->result_source, ['uat', 'production', 'manual'], true) || ! OfferedMotorQuote::allows($option)) {
            return $idle;
        }

        $option->loadMissing('quoteVersion.quotation');
        $quotation = $option->quoteVersion?->quotation;
        $key = $quotation === null ? null : $this->schemes->keyForQuote($option);

        if ($quotation === null || $key === null) {
            return $idle;
        }

        $scheme = $this->schemeByKey((string) $quotation->brand_id, $key);

        if (! $scheme instanceof ProviderScheme || ! $scheme->control instanceof BrokerSchemeControl) {
            return $idle;
        }

        return $this->decide($scheme->control, $scheme, $base, $audience);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function priceWithoutOption(Quotation $quotation, array $result, string $premium): array
    {
        $plain = $this->unchanged($premium);
        $provider = (string) ($result['provider'] ?? '');

        if (! in_array($provider, ['nvt', 'open_gi', 'direct'], true)) {
            $provider = $quotation->product?->code === 'taxi' ? 'nvt' : '';
        }

        if ($provider === '') {
            return $plain;
        }

        $schemeName = trim((string) ($result['scheme'] ?? ''));
        $schemeCode = trim((string) ($result['scheme_id'] ?? ''));

        if ($schemeCode === '') {
            $schemeCode = $schemeName;
        }

        $key = $this->schemes->providerKey(
            $provider,
            (string) ($quotation->product?->code ?: 'unspecified'),
            trim((string) ($result['insurer'] ?? '')) ?: null,
            $schemeCode !== '' ? $schemeCode : null,
            $schemeName !== '' ? $schemeName : null,
        );
        $scheme = $this->schemeByKey((string) $quotation->brand_id, $key);

        if (! $scheme instanceof ProviderScheme || ! $scheme->control instanceof BrokerSchemeControl) {
            return $plain;
        }

        $decision = $this->decide($scheme->control, $scheme, $premium, 'customer');
        $base = $decision['applied'] === true ? $decision['customer_total'] : $premium;
        $rules = $this->pricingRules->applyKnown($quotation, $scheme, $base, 'customer');
        $applied = $rules['excluded'] !== true && ($decision['applied'] === true || $rules['applied'] === true);

        return [
            'customer_total' => $rules['excluded'] === true ? $base : ($rules['applied'] === true ? $rules['customer_total'] : $base),
            'original_total' => $premium,
            'adjustment_applied' => $applied,
            'adjustment_label' => $applied ? implode(' · ', array_values(array_filter([$decision['label'] ?? null, $rules['label']], fn (mixed $part): bool => filled($part)))) : null,
            'adjustment_issue' => $rules['issue'] ?? $decision['issue'],
            'excluded' => $rules['excluded'] === true,
            'exclusion_reason' => $rules['exclusion_reason'],
            'referral' => $rules['referral'] === true,
            'referral_reason' => $rules['referral_reason'],
            'badges' => $rules['badges'],
            'selection_blocked' => $rules['excluded'] === true || $rules['referral'] === true,
            'customer_review' => $rules['excluded'] === true || $rules['referral'] === true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decide(BrokerSchemeControl $control, ?ProviderScheme $scheme, string $base, string $audience): array
    {
        $idle = $this->idle($base);
        $direction = (string) $control->adjustment_direction;

        if (! in_array($direction, ['discount', 'increase'], true)) {
            return $idle;
        }

        $amount = $control->adjustment_basis === 'percent'
            ? Money::percentOf($base, (string) $control->adjustment_value)
            : Money::of($control->adjustment_value);

        if ($amount === null || BigDecimal::of($amount)->isLessThanOrEqualTo('0')) {
            return $idle;
        }

        $calculated = $direction === 'discount' ? Money::minus($base, $amount) : Money::sum($base, $amount);
        $issue = $this->blockReason($control, $scheme, $amount, $base, $audience, $direction);
        $applied = $issue === null;

        return [
            'applied' => $applied,
            'amount' => $amount,
            'customer_total' => $applied ? $calculated : $base,
            'example_total' => $calculated,
            'label' => $applied ? $this->label($control, $amount, $direction) : null,
            'example_label' => $this->label($control, $amount, $direction),
            'issue' => $issue,
            'direction' => $direction,
            'funding_source' => $control->funding_source,
            'rule_id' => $control->id,
            'rule_updated_at' => $control->updated_at?->toIso8601String(),
            'broker_charge' => $applied && $direction === 'increase' ? $amount : '0.00',
            'commission_discount' => $applied && $direction === 'discount' ? $amount : '0.00',
            'limit' => $control->permitted_limit !== null ? (string) $control->permitted_limit : null,
        ];
    }

    private function blockReason(BrokerSchemeControl $control, ?ProviderScheme $scheme, string $amount, string $base, string $audience, string $direction): ?string
    {
        $today = now()->toDateString();

        if ($scheme?->discovery_status === 'inactive' || ! $control->active) {
            return 'This scheme adjustment is paused or inactive, so the customer price is unchanged.';
        }

        if ($control->referral_only || ! $control->new_business) {
            return 'This scheme is not an adjustable new-business offer, so the customer price is unchanged.';
        }

        if ($audience === 'customer' && ! $control->customer_available) {
            return 'This adjustment is not available on the customer journey.';
        }

        if ($audience === 'agent' && ! $control->agent_available) {
            return 'This adjustment is not available on the agent journey.';
        }

        if ($control->effective_until !== null && $control->effective_until->toDateString() < $today) {
            return 'This adjustment has expired, so the customer price is unchanged.';
        }

        if ($control->effective_from !== null && $control->effective_from->toDateString() > $today) {
            return 'This adjustment is scheduled and is not applied yet.';
        }

        if ($control->adjustment_status !== 'active' || $control->approved_at === null) {
            return 'This adjustment is not approved, so the customer price is unchanged.';
        }

        $expectedFunding = $direction === 'discount' ? 'commission' : 'broker_fee';

        if ($control->funding_source !== $expectedFunding || $control->permitted_limit === null) {
            return $direction === 'discount'
                ? 'Commission funding is not recorded, so this discount has not been applied.'
                : 'An authorised broker charge is not recorded, so this increase has not been applied.';
        }

        if (Money::greaterThan($amount, (string) $control->permitted_limit)) {
            return 'This adjustment is above the permitted limit of '.Money::format((string) $control->permitted_limit).', so the customer price is unchanged.';
        }

        if ($direction === 'discount' && Money::greaterThan($amount, $base)) {
            return 'This discount is larger than the insurer price, so it has not been applied.';
        }

        return null;
    }

    private function label(BrokerSchemeControl $control, string $amount, string $direction): string
    {
        if ($control->adjustment_basis === 'percent') {
            $percent = rtrim(rtrim((string) Money::of($control->adjustment_value), '0'), '.');

            return $percent.'% '.$direction.' included';
        }

        $scaled = Money::of($amount) ?? $amount;
        $spoken = str_ends_with($scaled, '.00')
            ? '£'.number_format((float) $scaled, 0)
            : Money::format($scaled);

        return $spoken.' '.$direction.' included';
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @return array<string, mixed>
     */
    private function unchanged(string $premium): array
    {
        return [
            'customer_total' => $premium,
            'original_total' => $premium,
            'adjustment_applied' => false,
            'adjustment_label' => null,
            'adjustment_issue' => null,
            'excluded' => false,
            'referral' => false,
            'badges' => [],
            'selection_blocked' => false,
            'customer_review' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function idle(string $base): array
    {
        return [
            'applied' => false,
            'amount' => '0.00',
            'customer_total' => $base,
            'example_total' => $base,
            'label' => null,
            'issue' => null,
            'direction' => null,
            'funding_source' => null,
            'rule_id' => null,
            'rule_updated_at' => null,
            'broker_charge' => '0.00',
            'commission_discount' => '0.00',
            'limit' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lockedSelection(InsurerQuoteOption $option): ?array
    {
        $option->loadMissing('quoteVersion.quotation');
        $quotation = $option->quoteVersion?->quotation;

        if ($quotation === null || ! $this->priceIsProtected($quotation)) {
            return null;
        }

        $selection = InsurerQuoteSelection::query()
            ->where('quotation_id', $quotation->id)
            ->where('insurer_quote_option_id', $option->id)
            ->whereNull('superseded_at')
            ->first();

        if (! $selection instanceof InsurerQuoteSelection) {
            return null;
        }

        $snapshot = is_array($selection->snapshot) ? $selection->snapshot : [];
        $adjustment = is_array($snapshot['adjustment'] ?? null) ? $snapshot['adjustment'] : [];
        $customer = Money::of($selection->annual_premium) ?? (Money::of($option->total) ?? '0.00');
        $original = Money::of($snapshot['total'] ?? $option->total) ?? $customer;
        $applied = ($adjustment['applied'] ?? false) === true;

        return [
            'amount' => $customer,
            'original' => $original,
            'applied' => $applied,
            'label' => $adjustment['label'] ?? null,
            'issue' => null,
            'excluded' => false,
            'referral' => false,
            'price' => [
                'customer_total' => $customer,
                'original_total' => $original,
                'adjustment_applied' => $applied,
                'adjustment_label' => $adjustment['label'] ?? null,
                'adjustment_issue' => null,
                'adjustment_amount' => $adjustment['amount'] ?? '0.00',
                'excluded' => false,
                'referral' => false,
                'accepted_price' => true,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lockedStored(Quotation $quotation, string $premium, string $scheme, string $insurer): ?array
    {
        if (! $this->priceIsProtected($quotation)) {
            return null;
        }

        $selection = InsurerQuoteSelection::query()
            ->where('quotation_id', $quotation->id)
            ->whereNull('superseded_at')
            ->first();
        $snapshot = is_array($selection?->snapshot) ? $selection->snapshot : [];

        if (($snapshot['scheme_id'] ?? null) !== $scheme || ($snapshot['insurer_name'] ?? null) !== $insurer || Money::of($snapshot['total'] ?? null) !== $premium) {
            return null;
        }

        $customer = Money::of($selection->annual_premium) ?? $premium;

        return [
            'customer_total' => $customer,
            'original_total' => $premium,
            'adjustment_applied' => ($snapshot['adjustment']['applied'] ?? false) === true,
            'adjustment_label' => $snapshot['adjustment']['label'] ?? null,
            'adjustment_issue' => null,
            'excluded' => false,
            'referral' => false,
            'badges' => [],
            'accepted_price' => true,
        ];
    }

    private function priceIsProtected(Quotation $quotation): bool
    {
        if ($this->prepared && array_key_exists($quotation->id, $this->protectedQuotations)) {
            return $this->protectedQuotations[$quotation->id];
        }

        $purchased = $quotation->purchase_status === PurchaseStatus::CheckoutCompleted || filled($quotation->purchased_broker_reference);
        $signed = $purchased || ESignPack::query()
            ->where('quotation_id', $quotation->id)
            ->where('status', ESignPackStatus::Signed)
            ->exists();
        $confirmed = $signed || InsurerQuoteConfirmation::query()->where('quotation_id', $quotation->id)->exists();

        $protected = $signed || $confirmed || $purchased;

        if ($this->prepared) {
            $this->protectedQuotations[$quotation->id] = $protected;
        }

        return $protected;
    }

    private function schemeByKey(string $brandId, string $key): ?ProviderScheme
    {
        if (! $this->prepared) {
            $scheme = ProviderScheme::query()
                ->withoutGlobalScope(BrandScope::class)
                ->with('control')
                ->where('brand_id', $brandId)
                ->where('provider_key', $key)
                ->first();

            return $scheme instanceof ProviderScheme ? $scheme : null;
        }

        $scheme = $this->schemesForBrand($brandId)->get($key);

        return $scheme instanceof ProviderScheme ? $scheme : null;
    }

    /**
     * @return Collection<string, ProviderScheme>
     */
    private function schemesForBrand(string $brandId): Collection
    {
        if (! isset($this->schemesByBrand[$brandId])) {
            $this->schemesByBrand[$brandId] = ProviderScheme::query()
                ->withoutGlobalScope(BrandScope::class)
                ->with('control')
                ->where('brand_id', $brandId)
                ->get()
                ->groupBy('provider_key')
                ->map(fn (Collection $schemes): ?ProviderScheme => $schemes->first());
        }

        return $this->schemesByBrand[$brandId];
    }

    private function money(mixed $amount): string
    {
        return number_format(max(0, (float) $amount), 2, '.', '');
    }
}

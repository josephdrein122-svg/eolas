<?php

namespace App\Services\Pricing;

use App\Models\InsurerQuoteOption;
use App\Models\PricingRule;
use App\Models\ProviderScheme;
use App\Models\Quotation;
use App\Models\Scopes\BrandScope;
use App\Services\Commercial\LocalAdjustment;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

class PricingRuleEvaluator
{
    /** @var array<string, Collection<int, PricingRule>> */
    private array $rulesByBrand = [];

    /** @var array<string, Collection<string, ProviderScheme>> */
    private array $schemesByBrand = [];

    private bool $remembered = false;

    public function __construct(
        private LocalAdjustment $adjustments,
        private SchemeCatalogue $schemes,
    ) {}

    public function rememberBrand(string $brandId): void
    {
        $this->remembered = true;
        $this->rulesForBrand($brandId);
        $this->schemesForBrand($brandId);
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(InsurerQuoteOption $option, string $base, string $audience): array
    {
        $option->loadMissing('quoteVersion.quotation.product');
        $quotation = $option->quoteVersion?->quotation;

        if ($quotation === null) {
            return $this->idle($base);
        }

        return $this->applyKnown($quotation, $this->schemeFor($option, $quotation), $base, $audience);
    }

    /**
     * @return array<string, mixed>
     */
    public function applyKnown(Quotation $quotation, ?ProviderScheme $scheme, string $base, string $audience): array
    {
        $facts = QuotationFacts::from($quotation);
        $matched = $this->activeRules($quotation, $facts)
            ->filter(fn (PricingRule $rule): bool => $this->audienceAllows($rule, $audience) && $this->scopeAllows($rule, $quotation, $scheme) && $this->conditionMatches($rule, $facts, $base))
            ->values();

        return $this->outcome($matched, $base, $facts);
    }

    /**
     * Read-only inspection of one rule, including a draft. The quotation is not saved.
     *
     * @return array<string, mixed>
     */
    public function measure(PricingRule $rule, InsurerQuoteOption $option, string $currentTotal): array
    {
        $option->loadMissing('quoteVersion.quotation.product');
        $quotation = $option->quoteVersion->quotation;
        $facts = QuotationFacts::from($quotation);
        $scheme = $this->schemeFor($option, $quotation);
        $inScope = $this->scopeAllows($rule, $quotation, $scheme);
        $matched = $inScope && $this->conditionMatches($rule, $facts, $currentTotal);
        $authorised = $rule->isAuthorised() && $rule->isCurrentOn($facts->asOf) && $this->audienceAllows($rule, $quotation->source === 'quote_buy' ? 'customer' : 'agent');
        $proposal = $matched ? $this->propose($rule, $currentTotal) : ['amount' => null, 'issue' => null, 'total' => $currentTotal];

        return [
            'rule' => $rule->name,
            'type' => $rule->typeLabel(),
            'scheme' => $scheme?->scheme_code ?: 'Any scheme',
            'in_scope' => $inScope,
            'matched' => $matched,
            'condition' => $this->conditionText($rule, $facts, $matched, $currentTotal),
            'original' => $currentTotal,
            'proposed_adjustment' => $proposal['amount'],
            'proposed_total' => $proposal['total'],
            'final_if_authorised' => $authorised && $matched && $proposal['issue'] === null ? $proposal['total'] : $currentTotal,
            'issue' => $proposal['issue'],
            'referral' => $matched && $rule->action === 'refer' ? (string) ($rule->rationale ?: $rule->name) : null,
            'exclusion' => $matched && $rule->action === 'exclude' ? (string) ($rule->rationale ?: $rule->name) : null,
            'authorised' => $authorised,
            'stored_price_unchanged' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function outcome(Collection $matched, string $base, QuotationFacts $facts): array
    {
        $idle = $this->idle($base);
        $exclusions = $matched->filter(fn (PricingRule $rule): bool => $rule->action === 'exclude')->values();
        $referrals = $matched->filter(fn (PricingRule $rule): bool => $rule->action === 'refer')->values();

        if ($exclusions->isNotEmpty()) {
            $reason = (string) ($exclusions->first()->rationale ?: $exclusions->first()->name);

            return array_merge($idle, [
                'excluded' => true,
                'exclusion_reason' => $reason,
                'badges' => ['Not offered by this brokerage'],
                'matches' => $exclusions->map(fn (PricingRule $rule): string => $rule->name)->all(),
                'exclusion_rule_ids' => $exclusions->map(fn (PricingRule $rule): string => $rule->id)->all(),
            ]);
        }

        $result = $idle;
        $labels = [];

        foreach (['discount', 'increase'] as $action) {
            $choice = $this->choose($matched->where('action', $action)->values());

            if ($choice['conflict']) {
                $result['issue'] = 'Overlapping pricing rules are not combined. None of that adjustment is applied.';
                $result['conflicts'][] = $result['issue'];

                continue;
            }

            if (! $choice['winner'] instanceof PricingRule) {
                continue;
            }

            $proposal = $this->propose($choice['winner'], $base);

            if ($proposal['issue'] !== null || $proposal['amount'] === null) {
                $result['issue'] = $proposal['issue'];

                continue;
            }

            $labels[] = $this->label($choice['winner'], $proposal['amount']);
            $result['applied'] = true;
            $result['matches'][] = $choice['winner']->name;
            $result['applied_rule_ids'][] = $choice['winner']->id;

            if ($action === 'discount') {
                $result['commission_discount'] = $proposal['amount'];
            } else {
                $result['broker_charge'] = $proposal['amount'];
            }
        }

        if ($result['applied'] === true) {
            $result['customer_total'] = Money::sum(Money::minus($base, $result['commission_discount']), $result['broker_charge']);
            $result['label'] = implode(' · ', $labels);
            $result['badges'] = $labels;
        }

        if ($referrals->isNotEmpty()) {
            $reason = (string) ($referrals->first()->rationale ?: $referrals->first()->name);
            $result['referral'] = true;
            $result['referral_reason'] = $reason;
            $result['badges'][] = 'Manager referral required';
            $result['matches'][] = $referrals->first()->name;
            $result['referral_rule_ids'] = $referrals->map(fn (PricingRule $rule): string => $rule->id)->all();
        }

        return $result;
    }

    /**
     * @param  Collection<int, PricingRule>  $rules
     * @return array{winner: ?PricingRule, conflict: bool}
     */
    private function choose(Collection $rules): array
    {
        if ($rules->isEmpty()) {
            return ['winner' => null, 'conflict' => false];
        }

        $ranked = $rules->sortBy('priority')->values();
        $top = $ranked->first();
        $tied = $ranked->filter(fn (PricingRule $rule): bool => $rule->priority === $top->priority);

        if ($tied->count() > 1) {
            return ['winner' => null, 'conflict' => true];
        }

        return ['winner' => $top, 'conflict' => false];
    }

    /**
     * @return array{amount: ?string, issue: ?string, total: string}
     */
    private function propose(PricingRule $rule, string $base): array
    {
        if (! in_array($rule->action, ['discount', 'increase'], true)) {
            return ['amount' => null, 'issue' => null, 'total' => $base];
        }

        $amount = $this->adjustments->money((string) $rule->calculation_basis, (string) $rule->adjustment_value, $base);

        if (BigDecimal::of($amount)->isLessThanOrEqualTo('0')) {
            return ['amount' => null, 'issue' => 'This rule has no adjustment to apply.', 'total' => $base];
        }

        $allowed = $rule->rule_type === 'premium_band' && $rule->action === 'discount'
            ? ['commission', 'broker_fee']
            : [$rule->action === 'discount' ? 'commission' : 'broker_fee'];

        if (! in_array($rule->funding_source, $allowed, true) || $rule->permitted_limit === null) {
            return ['amount' => $amount, 'issue' => 'Funding or a permitted limit is not recorded, so this adjustment is not applied.', 'total' => $base];
        }

        if (Money::greaterThan($amount, (string) $rule->permitted_limit)) {
            return ['amount' => $amount, 'issue' => 'This adjustment is above the permitted limit of '.Money::format((string) $rule->permitted_limit).'.', 'total' => $base];
        }

        if ($rule->action === 'discount' && Money::greaterThan($amount, $base)) {
            return ['amount' => $amount, 'issue' => 'This discount is larger than the customer price, so it has not been applied.', 'total' => $base];
        }

        $total = $rule->action === 'discount' ? Money::minus($base, $amount) : Money::sum($base, $amount);

        return ['amount' => $amount, 'issue' => null, 'total' => $total];
    }

    /**
     * @return Collection<int, PricingRule>
     */
    private function activeRules(Quotation $quotation, QuotationFacts $facts): Collection
    {
        $rules = $this->remembered
            ? $this->rulesForBrand((string) $quotation->brand_id)
            : PricingRule::query()
                ->where('brand_id', $quotation->brand_id)
                ->where('status', 'active')
                ->whereNotNull('approved_at')
                ->get();

        return $rules
            ->filter(fn (PricingRule $rule): bool => $rule->isCurrentOn($facts->asOf))
            ->values();
    }

    /**
     * @return Collection<int, PricingRule>
     */
    private function rulesForBrand(string $brandId): Collection
    {
        if (! isset($this->rulesByBrand[$brandId])) {
            $this->rulesByBrand[$brandId] = PricingRule::query()
                ->where('brand_id', $brandId)
                ->where('status', 'active')
                ->whereNotNull('approved_at')
                ->get();
        }

        return $this->rulesByBrand[$brandId];
    }

    private function scopeAllows(PricingRule $rule, Quotation $quotation, ?ProviderScheme $scheme): bool
    {
        if ($rule->brand_id !== $quotation->brand_id) {
            return false;
        }

        $product = $quotation->product?->code;

        if ($rule->product_code !== null && $rule->product_code !== $product) {
            return false;
        }

        if ($rule->provider_scheme_id !== null && $rule->provider_scheme_id !== $scheme?->id) {
            return false;
        }

        return true;
    }

    private function audienceAllows(PricingRule $rule, string $audience): bool
    {
        return $rule->audience === 'both' || $rule->audience === $audience;
    }

    private function conditionMatches(PricingRule $rule, QuotationFacts $facts, ?string $premium = null): bool
    {
        if (! $this->predicate($rule->condition_field, $rule->condition_operator, $rule->condition_value, $rule->condition_value_to, $facts, $premium)) {
            return false;
        }

        foreach ($rule->extra_conditions ?? [] as $extra) {
            if (! is_array($extra)) {
                return false;
            }

            $matched = $this->predicate(
                (string) ($extra['field'] ?? ''),
                (string) ($extra['operator'] ?? ''),
                (string) ($extra['value'] ?? ''),
                isset($extra['value_to']) ? (string) $extra['value_to'] : null,
                $facts,
                $premium,
            );

            if (! $matched) {
                return false;
            }
        }

        return true;
    }

    private function predicate(string $field, string $operator, string $value, ?string $valueTo, QuotationFacts $facts, ?string $premium): bool
    {
        $expected = mb_strtolower(trim($value));

        return match ($field) {
            'postcode_district' => $this->textMatches($facts->postcodeDistrict, $operator, $expected),
            'postcode' => $this->textMatches($facts->postcode, $operator, $expected),
            'licensing_authority' => $this->textMatches($facts->licensingAuthority, $operator, $expected),
            'occupation' => $this->textMatches($facts->occupation, $operator, $expected),
            'claims' => $facts->claims !== null && $facts->claims === $expected,
            'convictions' => $facts->convictions !== null && $facts->convictions === $expected,
            'location' => PricingPlaces::matches($value, $facts->postcode),
            'driver_age' => $this->numberMatches($operator, $value, $valueTo, $facts->driverAge),
            'licence_years' => $this->numberMatches($operator, $value, $valueTo, $facts->licenceYears),
            'ncb_years' => $this->numberMatches($operator, $value, $valueTo, $facts->ncbYears),
            'vehicle_age' => $this->numberMatches($operator, $value, $valueTo, $facts->vehicleAge),
            'vehicle_value' => $this->numberMatches($operator, $value, $valueTo, $facts->vehicleValue),
            'annual_premium' => $this->numberMatches($operator, $value, $valueTo, is_numeric($premium) ? (int) round((float) $premium) : null),
            default => false,
        };
    }

    private function textMatches(?string $actual, string $operator, string $expected): bool
    {
        if ($actual === null || $expected === '') {
            return false;
        }

        $actual = mb_strtolower(trim($actual));
        $compact = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $actual));
        $prefix = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $expected));

        return match ($operator) {
            'eq' => $actual === $expected,
            'starts_with' => $prefix !== '' && str_starts_with($compact, $prefix),
            default => false,
        };
    }

    private function numberMatches(string $operator, string $value, ?string $valueTo, ?int $actual): bool
    {
        if ($actual === null || ! is_numeric($value)) {
            return false;
        }

        $from = (float) $value;
        $until = is_numeric($valueTo) ? (float) $valueTo : $from;

        return match ($operator) {
            'eq' => (float) $actual === $from,
            'gt' => (float) $actual > $from,
            'gte' => (float) $actual >= $from,
            'lt' => (float) $actual < $from,
            'lte' => (float) $actual <= $from,
            'between' => (float) $actual >= min($from, $until) && (float) $actual <= max($from, $until),
            default => false,
        };
    }

    private function conditionText(PricingRule $rule, QuotationFacts $facts, bool $matched, ?string $premium = null): string
    {
        return ($matched ? 'Matched' : 'Did not match').' '.PricingAdjustmentDesk::describe($rule);
    }

    private function label(PricingRule $rule, string $amount): string
    {
        $kind = match (true) {
            $rule->rule_type === 'premium_band' && $rule->action === 'discount' && $rule->funding_source === 'broker_fee' => 'broker discount',
            $rule->rule_type === 'premium_band' && $rule->action === 'discount' => 'insurer discount',
            $rule->action === 'increase' => 'broker charge',
            default => 'discount',
        };

        if ($rule->calculation_basis === 'percent') {
            $percent = rtrim(rtrim((string) Money::of($rule->adjustment_value), '0'), '.');

            return $percent.'% '.$kind.' included';
        }

        $scaled = Money::of($amount) ?? $amount;
        $formatted = Money::format($scaled);
        $spoken = str_ends_with($scaled, '.00') ? (string) preg_replace('/\.00$/', '', $formatted) : $formatted;
        return $spoken.' '.$kind.' included';
    }

    private function schemeFor(InsurerQuoteOption $option, Quotation $quotation): ?ProviderScheme
    {
        $key = $this->schemes->keyForQuote($option);

        if ($key === null) {
            return null;
        }

        if (! $this->remembered) {
            return ProviderScheme::query()
                ->withoutGlobalScope(BrandScope::class)
                ->where('brand_id', $quotation->brand_id)
                ->where('provider_key', $key)
                ->first();
        }

        $scheme = $this->schemesForBrand((string) $quotation->brand_id)->get($key);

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
                ->where('brand_id', $brandId)
                ->get()
                ->groupBy('provider_key')
                ->map(fn (Collection $schemes): ?ProviderScheme => $schemes->first());
        }

        return $this->schemesByBrand[$brandId];
    }

    /**
     * @return array<string, mixed>
     */
    private function idle(string $base): array
    {
        return [
            'applied' => false,
            'customer_total' => $base,
            'label' => null,
            'issue' => null,
            'badges' => [],
            'excluded' => false,
            'exclusion_reason' => null,
            'referral' => false,
            'referral_reason' => null,
            'conflicts' => [],
            'commission_discount' => '0.00',
            'broker_charge' => '0.00',
            'matches' => [],
            'referral_rule_ids' => [],
            'exclusion_rule_ids' => [],
            'applied_rule_ids' => [],
        ];
    }
}

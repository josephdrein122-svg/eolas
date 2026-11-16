<?php

namespace App\Services\Commercial;

use App\Enums\RuleAuthority;
use App\Enums\RuleKind;
use App\Enums\RuleStatus;
use App\Models\CommercialRule;
use App\Models\Product;
use App\Models\Scheme;
use App\Models\User;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CommercialRuleWorkflow
{
    public function __construct(
        private RuleValidator $validator,
        private ConfigurationAuditRecorder $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function draft(User $user, Product $product, array $input): CommercialRule
    {
        $kind = RuleKind::tryFrom((string) ($input['kind'] ?? ''));

        if (! $kind instanceof RuleKind) {
            throw ValidationException::withMessages(['kind' => 'Choose a supported rule type.']);
        }

        $definition = RuleCatalogue::definition($kind);

        if (in_array($definition['authority'], [RuleAuthority::Regulatory, RuleAuthority::Technical], true)) {
            throw ValidationException::withMessages(['kind' => 'Regulatory and technical rules are not edited from this screen.']);
        }

        $field = fn (string $key): string => trim((string) ($input[$key] ?? ''));
        $brandWide = $field('brand_wide') === '1';
        $replaces = $this->replaced($field('replaces_id') !== '' ? $field('replaces_id') : null, $product, $kind);
        $basis = $definition['basis'];

        if ($kind === RuleKind::Promotion && $field('calculation_basis') === 'percentage') {
            $basis = 'percentage';
        }

        $value = $this->requiredMoney($input, $basis);

        $rule = CommercialRule::query()->create([
            'brand_id' => Context::get('brand_id'),
            'family_id' => $replaces?->family_id ?? (string) Str::ulid(),
            'version' => $replaces ? $replaces->version + 1 : 1,
            'product_id' => $brandWide ? null : $product->id,
            'insurer_id' => $field('insurer_id') !== '' ? $field('insurer_id') : null,
            'scheme_id' => $brandWide || $field('scheme_id') === '' ? null : $field('scheme_id'),
            'supersedes_id' => $replaces?->id,
            'kind' => $kind,
            'name' => $this->requiredText($input, 'name', 160),
            'description' => $this->optionalText($input, 'description', 2000),
            'authority' => $definition['authority'],
            'channel' => $field('channel') !== '' ? $field('channel') : null,
            'transaction_type' => $field('transaction_type') !== '' ? $field('transaction_type') : null,
            'risk_category' => $field('risk_category') !== '' ? $field('risk_category') : null,
            'calculation_basis' => $basis,
            'value' => $value,
            'maximum_amount' => $field('maximum_amount') !== '' ? $field('maximum_amount') : null,
            'postcode_scope' => $field('postcode_scope') !== '' ? $field('postcode_scope') : null,
            'postcode_pattern' => $this->optionalText($input, 'postcode_pattern', 80),
            'outcome' => $field('outcome') !== '' ? $field('outcome') : null,
            'eligibility_operator' => $field('eligibility_operator') !== '' ? $field('eligibility_operator') : null,
            'eligibility_value' => $this->optionalText($input, 'eligibility_value', 40),
            'eligibility_value_to' => $this->optionalText($input, 'eligibility_value_to', 40),
            'application_method' => $definition['application'],
            'applies_to_quote' => $definition['applies_to_quote'],
            'allows_override' => $definition['allows_override'],
            'needs_compliance' => $definition['needs_compliance'],
            'priority' => max(0, min(100, (int) ($input['priority'] ?? 0))),
            'status' => RuleStatus::Draft,
            'approval_evidence' => $this->optionalText($input, 'approval_evidence', 1000),
            'authority_evidence' => $this->optionalText($input, 'authority_evidence', 1000),
            'reason' => $this->optionalText($input, 'reason', 500),
            'effective_from' => $field('effective_from') !== '' ? $field('effective_from') : null,
            'effective_until' => $field('effective_until') !== '' ? $field('effective_until') : null,
            'created_by' => $user->id,
        ]);

        $this->guardScope($rule, $product, $kind);
        $this->audit->record($rule, 'rule.draft', null, $rule->only(['name', 'kind', 'version', 'authority', 'applies_to_quote']), $rule->reason, $product->id);

        return $rule;
    }

    public function validate(CommercialRule $rule): CommercialRule
    {
        $this->assertStatus($rule, RuleStatus::Draft);
        $messages = $this->validator->conflicts($rule);

        if ($messages !== []) {
            throw ValidationException::withMessages(['rule' => implode(' ', $messages)]);
        }

        $before = $rule->status->value;
        $rule->forceFill(['status' => RuleStatus::Validated, 'validated_at' => now()])->save();
        $this->audit->record($rule, 'rule.validate', ['status' => $before], ['status' => $rule->status->value], null, $rule->product_id);

        return $rule;
    }

    public function submit(CommercialRule $rule): CommercialRule
    {
        $this->assertStatus($rule, RuleStatus::Validated);
        $before = $rule->status->value;
        $rule->status = RuleStatus::PendingApproval;
        $rule->save();
        $this->audit->record($rule, 'rule.submit', ['status' => $before], ['status' => $rule->status->value], null, $rule->product_id);

        return $rule;
    }

    public function approve(CommercialRule $rule, User $user): CommercialRule
    {
        $this->assertStatus($rule, RuleStatus::PendingApproval);
        $this->assertDifferentActor($rule, $user, 'approve');

        if ($rule->authority === RuleAuthority::Insurer && blank($rule->authority_evidence)) {
            throw ValidationException::withMessages(['authority_evidence' => 'An insurer-controlled rule needs the insurer authority evidence before approval.']);
        }

        $before = $rule->status->value;
        $rule->forceFill([
            'status' => RuleStatus::Approved,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ])->save();
        $this->audit->record($rule, 'rule.approve', ['status' => $before], ['status' => $rule->status->value], null, $rule->product_id);

        return $rule;
    }

    public function compliance(CommercialRule $rule, User $user): CommercialRule
    {
        $this->assertDifferentActor($rule, $user, 'give compliance approval for');

        if (! $rule->needs_compliance) {
            throw ValidationException::withMessages(['rule' => 'This rule does not require compliance approval.']);
        }

        if (! in_array($rule->status, [RuleStatus::Approved, RuleStatus::PendingApproval], true)) {
            throw ValidationException::withMessages(['rule' => 'Validate and submit the rule before compliance approval.']);
        }

        $rule->forceFill([
            'compliance_approved_by' => $user->id,
            'compliance_approved_at' => now(),
        ])->save();
        $this->audit->record($rule, 'rule.compliance', null, ['compliance_approved_at' => $rule->compliance_approved_at?->toIso8601String()], null, $rule->product_id);

        return $rule;
    }

    public function publish(CommercialRule $rule, User $user): CommercialRule
    {
        $this->assertStatus($rule, RuleStatus::Approved);
        $this->assertDifferentActor($rule, $user, 'publish');

        if ($rule->needs_compliance && $rule->compliance_approved_at === null) {
            throw ValidationException::withMessages(['rule' => 'Compliance approval is required before this rule can be published.']);
        }

        $definition = RuleCatalogue::definition($rule->kind);
        $before = $rule->status->value;
        $rule->forceFill([
            'status' => RuleStatus::Published,
            'published_by' => $user->id,
            'published_at' => now(),
            'applies_to_quote' => $definition['applies_to_quote'],
            'application_method' => $definition['application'],
        ])->save();

        if ($rule->effective_from === null || $rule->effective_from->toDateString() <= now()->toDateString()) {
            CommercialRule::query()
                ->where('family_id', $rule->family_id)
                ->whereKeyNot($rule->id)
                ->where('status', RuleStatus::Published)
                ->update(['status' => RuleStatus::Superseded->value]);
        }

        $this->audit->record($rule, 'rule.publish', ['status' => $before], [
            'status' => $rule->status->value,
            'version' => $rule->version,
            'applies_to_quote' => $rule->applies_to_quote,
            'nvt' => 'not_called',
        ], $rule->reason, $rule->product_id);

        return $rule;
    }

    public function tab(CommercialRule $rule): string
    {
        return match (RuleCatalogue::definition($rule->kind)['group']) {
            'fee', 'discount' => 'pricing',
            'postcode' => 'postcodes',
            'eligibility' => 'eligibility',
            'availability' => 'insurers',
            default => 'overview',
        };
    }

    private function replaced(mixed $id, Product $product, RuleKind $kind): ?CommercialRule
    {
        if (! is_string($id) || $id === '') {
            return null;
        }

        $rule = CommercialRule::query()->whereKey($id)->where('kind', $kind)->first();

        if (! $rule instanceof CommercialRule || ($rule->product_id !== null && $rule->product_id !== $product->id)) {
            throw ValidationException::withMessages(['replaces_id' => 'Choose a rule from this product to replace.']);
        }

        return $rule;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function requiredMoney(array $input, string $basis): ?string
    {
        if (! in_array($basis, ['fixed', 'percentage'], true)) {
            return ($input['value'] ?? '') !== '' ? (string) $input['value'] : null;
        }

        if (! isset($input['value']) || ! is_numeric($input['value']) || (float) $input['value'] < 0) {
            throw ValidationException::withMessages(['value' => 'Enter a zero or positive amount.']);
        }

        return number_format((float) $input['value'], 2, '.', '');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function requiredText(array $input, string $key, int $max): string
    {
        $value = trim((string) ($input[$key] ?? ''));

        if ($value === '' || strlen($value) > $max) {
            throw ValidationException::withMessages([$key => 'Enter '.$key.' within '.$max.' characters.']);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function optionalText(array $input, string $key, int $max): ?string
    {
        $value = trim((string) ($input[$key] ?? ''));

        if ($value === '') {
            return null;
        }

        if (strlen($value) > $max) {
            throw ValidationException::withMessages([$key => 'Shorten '.$key.'.']);
        }

        return $value;
    }

    private function guardScope(CommercialRule $rule, Product $product, RuleKind $kind): void
    {
        $messages = [];

        if ($rule->channel !== null && ! in_array($rule->channel, ['direct', 'telephone', 'aggregator', 'broker'], true)) {
            $messages['channel'] = 'Choose a supported sales channel.';
        }

        if ($rule->transaction_type !== null && ! in_array($rule->transaction_type, ['new_business', 'renewal', 'mta'], true)) {
            $messages['transaction_type'] = 'Choose a supported transaction type.';
        }

        if ($rule->risk_category !== null && ! in_array($rule->risk_category, ['standard', 'fleet', 'high_value', 'young_driver'], true)) {
            $messages['risk_category'] = 'Choose a supported risk category.';
        }

        if ($rule->postcode_scope !== null && ! in_array($rule->postcode_scope, ['full', 'outward', 'district', 'area', 'zone'], true)) {
            $messages['postcode_scope'] = 'Choose a supported postcode scope.';
        }

        if ($rule->eligibility_operator !== null && ! in_array($rule->eligibility_operator, ['eq', 'gt', 'gte', 'lt', 'lte', 'between'], true)) {
            $messages['eligibility_operator'] = 'Choose a supported operator.';
        }

        if ($rule->maximum_amount !== null && ! is_numeric($rule->maximum_amount)) {
            $messages['maximum_amount'] = 'Enter a numeric maximum.';
        }

        if ($rule->scheme_id !== null) {
            $scheme = Scheme::query()->whereKey($rule->scheme_id)->where('product_id', $product->id)->first();

            if (! $scheme instanceof Scheme || ($rule->insurer_id !== null && $scheme->insurer_id !== $rule->insurer_id)) {
                $messages['scheme_id'] = 'Choose a scheme that belongs to this product and insurer.';
            }
        }

        if ($kind === RuleKind::Postcode && ($rule->postcode_scope === null || $rule->postcode_pattern === null || $rule->outcome === null)) {
            $messages['postcode_pattern'] = 'A postcode rule needs a scope, pattern and outcome.';
        }

        if (in_array($kind, [RuleKind::VehicleAge, RuleKind::VehicleValue, RuleKind::ReferralThreshold], true) && ($rule->eligibility_operator === null || $rule->eligibility_value === null || $rule->outcome === null)) {
            $messages['eligibility_operator'] = 'Choose an operator, a value and an outcome.';
        }

        if ($kind === RuleKind::ChannelRestriction && ($rule->channel === null || $rule->outcome === null)) {
            $messages['channel'] = 'Choose the channel and the outcome.';
        }

        if ($kind === RuleKind::ProductAvailability && ! in_array($rule->outcome, ['enabled', 'suspended'], true)) {
            $messages['outcome'] = 'Choose enabled or suspended.';
        }

        if (in_array($rule->outcome, ['eligible', 'refer', 'excluded', 'enabled', 'suspended', null], true) === false) {
            $messages['outcome'] = 'Choose a supported outcome.';
        }

        if ($messages !== []) {
            $rule->delete();

            throw ValidationException::withMessages($messages);
        }
    }

    private function assertStatus(CommercialRule $rule, RuleStatus $status): void
    {
        if ($rule->status !== $status) {
            throw ValidationException::withMessages(['rule' => 'This rule is '.$rule->status->label().'.']);
        }
    }

    private function assertDifferentActor(CommercialRule $rule, User $user, string $action): void
    {
        if ($rule->created_by === $user->id) {
            abort(403, 'You cannot '.$action.' a rule you drafted.');
        }
    }
}

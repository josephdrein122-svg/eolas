<?php

namespace App\Services\Commercial;

use App\Enums\RuleKind;
use App\Enums\RuleStatus;
use App\Models\CommercialRule;
use App\Models\InsurerAgreement;
use App\Models\Quotation;

/**
 * Read-only material for Eòlas Intelligence. Nothing in this class publishes a rule or changes a premium.
 */
class CommercialIntelligence
{
    public function __construct(private RuleValidator $validator) {}

    /**
     * @return array<string, mixed>
     */
    public function review(?string $productId = null): array
    {
        $rules = CommercialRule::query()->where('status', RuleStatus::Published)->get();

        if ($productId !== null) {
            $rules = $rules->filter(fn (CommercialRule $rule): bool => $rule->product_id === null || $rule->product_id === $productId);
        }

        $expiring = $rules->filter(function (CommercialRule $rule): bool {
            return $rule->effective_until !== null
                && $rule->effective_until->toDateString() >= now()->toDateString()
                && $rule->effective_until->toDateString() <= now()->addDays(30)->toDateString()
                && in_array($rule->kind, [...RuleCatalogue::discountKinds(), RuleKind::InsurerFundedDiscount], true);
        })->values();

        $conflicts = [];

        foreach ($rules as $rule) {
            foreach ($this->validator->conflicts($rule) as $message) {
                $conflicts[$message] = $message;
            }
        }

        return [
            'published' => $rules->count(),
            'agreements' => InsurerAgreement::query()->where('status', 'published')->count(),
            'expiring' => $expiring,
            'conflicts' => array_values($conflicts),
            'quotations' => Quotation::query()->when($productId, fn ($query) => $query->where('product_id', $productId))->count(),
            'can_publish' => false,
        ];
    }
}

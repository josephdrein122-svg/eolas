<?php

namespace App\Services\Commercial;

use App\Models\Quotation;

class ConfigurationSnapshot
{
    public function __construct(private RuleResolver $resolver) {}

    /**
     * @return array<string, mixed>
     */
    public function capture(Quotation $quotation): array
    {
        $resolved = $this->resolver->resolve(new RuleContext(
            brandId: $quotation->brand_id,
            productId: $quotation->product_id,
            channel: $quotation->sales_channel,
            transactionType: 'new_business',
            on: $quotation->inception_date,
        ));

        return [
            'version' => $resolved['version'],
            'fees' => $resolved['fees'],
            'discount' => $resolved['discount'],
            'recorded' => $resolved['recorded'],
            'eligibility' => $resolved['eligibility'],
            'availability' => $resolved['availability'],
            'conflicts' => $resolved['conflicts'],
            'insurer_premium_changed' => false,
        ];
    }
}

<?php

namespace App\Integrations\Brooms\Mappers;

use App\Integrations\Brooms\BroomsFrames;
use App\Integrations\Brooms\BroomsXmlBuilder;
use DOMDocument;
use DOMElement;

/**
 * Wedding policy type WD. Frame and child order follow the supplied
 * create-brooms document. Bank details are not part of that document.
 */
class WeddingBroomsMapper
{
    public function policyType(): string
    {
        return 'WD';
    }

    /**
     * @param  array<string, mixed>  $product
     */
    public function append(DOMDocument $dom, DOMElement $policy, array $product, BroomsXmlBuilder $builder): void
    {
        $bpy = is_array($product['bpy'] ?? null) ? $product['bpy'] : [];
        $bpy['Ptype'] = $this->policyType();

        $builder->frame($dom, $policy, 'bpy', BroomsFrames::WEDDING_POLICY, $bpy);
        $builder->frame($dom, $policy, 'GD', BroomsFrames::CONSENT, BroomsFrames::consent($this->frameValues($product, 'GD')));
        $builder->frame($dom, $policy, 'WEDI', BroomsFrames::CEREMONY, $this->frameValues($product, 'WEDI'));
        $builder->frame($dom, $policy, 'WEDD', BroomsFrames::WEDDING_COVER, $this->frameValues($product, 'WEDD'));
        $builder->frame($dom, $policy, 'DC', BroomsFrames::PAYMENT, $this->frameValues($product, 'DC'));
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>
     */
    private function frameValues(array $product, string $frame): array
    {
        $values = $product[$frame] ?? [];

        return is_array($values) ? $values : [];
    }
}

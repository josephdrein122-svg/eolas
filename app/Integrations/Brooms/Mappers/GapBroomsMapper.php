<?php

namespace App\Integrations\Brooms\Mappers;

use App\Integrations\Brooms\BroomsFrames;
use App\Integrations\Brooms\BroomsXmlBuilder;
use DOMDocument;
use DOMElement;

/**
 * GAP policy type GP. Frame and child order follow the supplied create-brooms
 * document. GAPX and NEGX belong to create-apm and are not written.
 */
class GapBroomsMapper
{
    public function policyType(): string
    {
        return 'GP';
    }

    /**
     * @param  array<string, mixed>  $product
     */
    public function append(DOMDocument $dom, DOMElement $policy, array $product, BroomsXmlBuilder $builder): void
    {
        $bpy = is_array($product['bpy'] ?? null) ? $product['bpy'] : [];
        $bpy['Ptype'] = $this->policyType();

        $builder->frame($dom, $policy, 'bpy', BroomsFrames::GAP_POLICY, $bpy);
        $builder->frame($dom, $policy, 'GD', BroomsFrames::CONSENT, BroomsFrames::consent($this->frameValues($product, 'GD')));
        $builder->frame($dom, $policy, 'GAPQ', BroomsFrames::GAP_QUOTE, $this->frameValues($product, 'GAPQ'));
        $builder->frame($dom, $policy, 'DC', BroomsFrames::PAYMENT, $this->frameValues($product, 'DC'));
        $builder->frame($dom, $policy, 'BFH', BroomsFrames::ACCOUNT, $this->frameValues($product, 'BFH'));
        $builder->frame($dom, $policy, 'GAPP', BroomsFrames::GAP_PREMIUM, $this->frameValues($product, 'GAPP'));
        $builder->frame($dom, $policy, 'EARN', BroomsFrames::EARNED, $this->frameValues($product, 'EARN'));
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

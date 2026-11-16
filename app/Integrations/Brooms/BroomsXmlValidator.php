<?php

namespace App\Integrations\Brooms;

use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;

class BroomsXmlValidator
{
    /**
     * @return list<string>
     */
    public function validate(string $xml): array
    {
        $dom = $this->document($xml);
        $xpath = new DOMXPath($dom);

        if ($this->text($xpath, 'char20.1') !== 'create-brooms') {
            throw new InvalidArgumentException('BROOMS XML is not a create-brooms request.');
        }

        if ($this->text($xpath, 'messageType') !== 'OICXS') {
            throw new InvalidArgumentException('BROOMS XML is missing messageType OICXS.');
        }

        foreach (['bcm', 'Ptype', 'queue', 'broomsclient', 'broomspolicy'] as $element) {
            if ($xpath->query('//*[local-name()="'.$element.'"]')->length === 0) {
                throw new InvalidArgumentException('BROOMS XML is missing '.$element.'.');
            }
        }

        $ptype = $this->text($xpath, 'Ptype');
        $expected = match ($ptype) {
            'GP' => BroomsFrames::GAP_ORDER,
            'WD' => BroomsFrames::WEDDING_ORDER,
            default => null,
        };

        if ($expected !== null && $this->policyFrames($xpath) !== $expected) {
            throw new InvalidArgumentException('BROOMS policy frames are not in the expected order for '.$ptype.'.');
        }

        $this->assertChildren($xpath, 'bcm', BroomsFrames::CLIENT);

        foreach ($this->policyFrames($xpath) as $frame) {
            $children = $this->childrenFor($ptype, $frame);

            if ($children !== null) {
                $this->assertChildren($xpath, $frame, $children);
            }
        }

        $missing = [];

        if ($ptype === '') {
            $missing[] = 'Ptype';
        }

        if ($this->text($xpath, 'licenceKey') === '') {
            $missing[] = 'licenceKey';
        }

        if ($this->text($xpath, 'Brand') === '') {
            $missing[] = 'Brand';
        }

        return $missing;
    }

    /**
     * @param  list<string>  $expected
     */
    private function assertChildren(DOMXPath $xpath, string $parent, array $expected): void
    {
        $nodes = $xpath->query('//*[local-name()="'.$parent.'"]');
        $frame = $nodes === false ? null : $nodes->item(0);
        $names = [];

        if ($frame instanceof DOMElement) {
            foreach ($frame->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $names[] = $child->localName ?? '';
                }
            }
        }

        if ($names !== $expected) {
            throw new InvalidArgumentException('BROOMS '.$parent.' fields are not in the expected order.');
        }
    }

    /**
     * @return list<string>|null
     */
    private function childrenFor(string $ptype, string $frame): ?array
    {
        return match ($frame) {
            'bpy' => $ptype === 'WD' ? BroomsFrames::WEDDING_POLICY : BroomsFrames::GAP_POLICY,
            'GD' => BroomsFrames::CONSENT,
            'DC' => BroomsFrames::PAYMENT,
            'GAPQ' => BroomsFrames::GAP_QUOTE,
            'BFH' => BroomsFrames::ACCOUNT,
            'GAPP' => BroomsFrames::GAP_PREMIUM,
            'EARN' => BroomsFrames::EARNED,
            'WEDI' => BroomsFrames::CEREMONY,
            'WEDD' => BroomsFrames::WEDDING_COVER,
            default => null,
        };
    }

    private function document(string $xml): DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument;
        $loaded = $dom->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            throw new InvalidArgumentException('BROOMS XML is not well formed.');
        }

        return $dom;
    }

    /**
     * @return list<string>
     */
    private function policyFrames(DOMXPath $xpath): array
    {
        $nodes = $xpath->query('//*[local-name()="broomspolicy"]/*');
        $names = [];

        if ($nodes === false) {
            return [];
        }

        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $names[] = $node->localName ?? '';
            }
        }

        return $names;
    }

    private function text(DOMXPath $xpath, string $name): string
    {
        $nodes = $xpath->query('//*[local-name()="'.$name.'"]');

        if ($nodes === false || $nodes->length === 0) {
            return '';
        }

        return trim((string) $nodes->item(0)?->textContent);
    }
}

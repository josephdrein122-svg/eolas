<?php

namespace App\Integrations\Brooms;

use DOMDocument;
use DOMXPath;
use InvalidArgumentException;

class BroomsResponseParser
{
    /**
     * @return array{result: string, status: string, policy_reference: string}
     */
    public function parse(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument;
        $loaded = $dom->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            throw new InvalidArgumentException('BROOMS response XML is not well formed.');
        }

        $xpath = new DOMXPath($dom);
        $text = function (string $name) use ($xpath): string {
            $nodes = $xpath->query('//*[local-name()="'.$name.'"]');

            if ($nodes === false || $nodes->length === 0) {
                return '';
            }

            return trim((string) $nodes->item(0)?->textContent);
        };

        return [
            'result' => $text('result'),
            'status' => $text('status'),
            'policy_reference' => $text('policyRef'),
        ];
    }
}

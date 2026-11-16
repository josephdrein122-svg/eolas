<?php

namespace App\Integrations\HostedQuotes;

use DOMDocument;
use DOMElement;

/**
 * Reads the sendToBroker and retrieveQuote status samples from Guide v29.
 * An APM policy reference is an import reference. It is not a bound policy.
 */
class SendToBrokerResponse
{
    /**
     * @return array{state: ?string, status: string, description: ?string, message_id: ?string, import_reference: ?string, policy_issued: false}
     */
    public function parse(string $xml): array
    {
        $document = $this->document($xml);
        $state = $this->first($document, 'State');
        $message = $document->getElementsByTagName('messageID')->item(0);

        return [
            'state' => $state,
            'status' => $this->status($state),
            'description' => $this->first($document, 'Description'),
            'message_id' => $message instanceof DOMElement ? trim($message->textContent) ?: null : null,
            'import_reference' => $this->first($document, 'APMPolicyReference'),
            'policy_issued' => false,
        ];
    }

    /**
     * @return list<array{sequence: ?string, state: ?string, status: string, description: ?string, import_reference: ?string, policy_issued: false}>
     */
    public function parseRetrieval(string $xml): array
    {
        $document = $this->document($xml);
        $imports = [];

        foreach ($document->getElementsByTagName('import') as $import) {
            if (! $import instanceof DOMElement) {
                continue;
            }

            $state = $this->child($import, 'State');
            $imports[] = [
                'sequence' => $import->getAttribute('seq') ?: null,
                'state' => $state,
                'status' => $this->status($state),
                'description' => $this->child($import, 'Description'),
                'import_reference' => $this->child($import, 'APMPolicyReference'),
                'policy_issued' => false,
            ];
        }

        return $imports;
    }

    private function status(?string $state): string
    {
        return match ($state) {
            'S' => 'delivered',
            'F' => 'failed',
            'Q' => 'queued',
            'U' => 'undeliverable',
            default => 'investigation',
        };
    }

    private function document(string $xml): DOMDocument
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded !== true) {
            throw HostedQuotesException::invalidXml();
        }

        return $document;
    }

    private function first(DOMDocument $document, string $name): ?string
    {
        $node = $document->getElementsByTagName($name)->item(0);

        if (! $node instanceof DOMElement) {
            return null;
        }

        $value = trim($node->textContent);

        return $value === '' ? null : $value;
    }

    private function child(DOMElement $parent, string $name): ?string
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->nodeName === $name) {
                $value = trim($child->textContent);

                return $value === '' ? null : $value;
            }
        }

        return null;
    }
}

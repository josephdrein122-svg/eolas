<?php

namespace App\Integrations\HostedQuotes;

/**
 * Removes authentication material from a stored Open GI payload.
 * Underwriting values, including the risk document, stay intact.
 */
class OpenGiDiagnosticRedactor
{
    public function secrets(string $document): string
    {
        $document = preg_replace('/<(?:\w+:)?Password\b[^>]*>.*?<\/(?:\w+:)?Password>/is', '<Password>[withheld]</Password>', $document) ?? $document;
        $document = preg_replace('/<(?:\w+:)?BinarySecurityToken\b[^>]*>.*?<\/(?:\w+:)?BinarySecurityToken>/is', '<BinarySecurityToken>[withheld]</BinarySecurityToken>', $document) ?? $document;

        return preg_replace('/(Authorization:\s*(?:Basic|Bearer)\s+)\S+/i', '$1[withheld]', $document) ?? $document;
    }

    public function export(string $document): string
    {
        $document = $this->secrets($document);

        foreach (['accounts', 'brands'] as $group) {
            foreach (config('integrations.providers.hosted_quotes.'.$group, []) as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                foreach (['requestor_id', 'broker_reference'] as $key) {
                    $secret = trim((string) ($entry[$key] ?? ''));

                    if ($secret !== '') {
                        $document = str_replace($secret, '[withheld]', $document);
                    }
                }
            }
        }

        return $document;
    }
}

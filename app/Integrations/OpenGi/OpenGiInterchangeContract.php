<?php

namespace App\Integrations\OpenGi;

use DOMDocument;

/**
 * Reads the OpenInterchange WSDL when a local or configured file is available.
 * A missing file does not contact Open GI.
 */
class OpenGiInterchangeContract
{
    /**
     * Named processMessage arguments used by the verified create-brooms envelope.
     *
     * @var list<string>
     */
    public const PARAMETERS = [
        'messageType',
        'branch',
        'marsReference',
        'bNumber',
        'licenceKey',
        'xmlSubmission',
        'timeout',
    ];

    /**
     * @return array{loaded: bool, service: ?string, port: ?string, operation: ?string, parameters: list<string>}
     */
    public function describe(?string $path = null): array
    {
        $empty = [
            'loaded' => false,
            'service' => null,
            'port' => null,
            'operation' => null,
            'parameters' => [],
        ];
        $path ??= config('integrations.providers.open_gi_interchange.wsdl');

        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return $empty;
        }

        $dom = new DOMDocument;

        if ($dom->load($path) !== true) {
            return $empty;
        }

        $service = $this->attribute($dom, 'service', 'name');
        $port = $this->attribute($dom, 'port', 'name');
        $operation = null;
        $parameters = [];

        foreach ($dom->getElementsByTagName('operation') as $node) {
            $name = $node->getAttribute('name');

            if ($name === 'processMessage') {
                $operation = $name;
            }
        }

        foreach ($dom->getElementsByTagName('part') as $node) {
            $name = $node->getAttribute('name');

            if ($name !== '' && $node->parentNode?->nodeName === 'message' && str_contains((string) $node->parentNode?->attributes?->getNamedItem('name')?->nodeValue, 'Request')) {
                $parameters[] = $name;
            }
        }

        return [
            'loaded' => $service === 'OpenInterchange' && $port === 'OpenInterchangePort' && $operation === 'processMessage',
            'service' => $service,
            'port' => $port,
            'operation' => $operation,
            'parameters' => $parameters,
        ];
    }

    private function attribute(DOMDocument $dom, string $tag, string $name): ?string
    {
        $node = $dom->getElementsByTagName($tag)->item(0);

        if ($node === null) {
            return null;
        }

        $value = $node->getAttribute($name);

        return $value === '' ? null : $value;
    }
}

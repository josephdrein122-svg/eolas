<?php

namespace App\Integrations\HostedQuotes;

use DOMDocument;
use DOMElement;
use DOMXPath;

class HostedQuotesResponseParser
{
    /**
     * @return array{
     *     errors: list<array{id: string, message: string}>,
     *     list_names: list<string>,
     *     lists: list<array{name: string, abi_list_name: string, ogi_list_name: string, items: list<array{abi_code: string, abi_description: string, vt: string, vt_code: string, vt_description: string}>}>
     * }
     */
    public function parse(string $xml): array
    {
        $document = $this->document($xml);
        $xpath = new DOMXPath($document);
        $errors = [];

        foreach ($xpath->query('//Error') ?: [] as $error) {
            if (! $error instanceof DOMElement) {
                continue;
            }

            $errors[] = [
                'id' => $this->childText($error, 'Id'),
                'message' => $this->childText($error, 'Message'),
            ];
        }

        if ($errors !== []) {
            $first = $errors[0];
            throw HostedQuotesException::provider($first['id'], $first['message']);
        }

        $listNames = [];
        $lists = [];

        foreach ($xpath->query('/Response/List') ?: [] as $list) {
            if (! $list instanceof DOMElement) {
                continue;
            }

            $items = [];

            foreach ($list->getElementsByTagName('ListItem') as $item) {
                if (! $item instanceof DOMElement) {
                    continue;
                }

                $items[] = [
                    'abi_code' => $item->getAttribute('abiCode'),
                    'abi_description' => $item->getAttribute('abiDescription'),
                    'vt' => $item->getAttribute('vt'),
                    'vt_code' => $item->getAttribute('vtCode'),
                    'vt_description' => $item->getAttribute('vtDescription'),
                ];
            }

            if ($items === []) {
                $name = trim($list->textContent);
                if ($name !== '') {
                    $listNames[] = $name;
                }

                continue;
            }

            $lists[] = [
                'name' => $list->getAttribute('ogiListName') !== ''
                    ? $list->getAttribute('ogiListName')
                    : $list->getAttribute('Name'),
                'abi_list_name' => $list->getAttribute('abiListName'),
                'ogi_list_name' => $list->getAttribute('ogiListName'),
                'items' => $items,
            ];
        }

        return [
            'errors' => [],
            'list_names' => $listNames,
            'lists' => $lists,
        ];
    }

    private function document(string $xml): DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $loaded = $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded !== true || ! $document->documentElement instanceof DOMElement) {
            throw HostedQuotesException::invalidXml();
        }

        return $document;
    }

    private function childText(DOMElement $element, string $name): string
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $name) {
                return trim($child->textContent);
            }
        }

        return '';
    }
}

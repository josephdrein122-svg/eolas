<?php

namespace App\Integrations\HostedQuotes;

use DOMDocument;
use DOMElement;

/**
 * Reads a getVehicleModels or getVehicleSpecs response.
 * Model names are taken from the provider document and are not matched to a registration.
 */
class HostedQuotesVehicleResponse
{
    /**
     * @return array{
     *     result: string,
     *     provider_code: ?string,
     *     provider_message: ?string,
     *     models: list<array{name: ?string, text: ?string, attributes: array<string, string>}>,
     *     specifications: list<array{
     *         identifier: ?string,
     *         type: ?string,
     *         engine_capacity: ?string,
     *         year_production_starts: ?string,
     *         year_production_end: ?string,
     *         abi_code: ?string,
     *         doors: ?string,
     *         body_type: ?string,
     *         fuel_type: ?string,
     *         transmission_type: ?string
     *     }>,
     *     abi_codes: list<string>,
     *     descriptions: list<string>
     * }
     */
    public function parse(string $xml): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded !== true) {
            throw HostedQuotesException::invalidXml();
        }

        $error = $document->getElementsByTagName('Error')->item(0);
        $models = [];

        foreach ($document->getElementsByTagName('Model') as $model) {
            if (! $model instanceof DOMElement) {
                continue;
            }

            $attributes = [];

            foreach ($model->attributes ?? [] as $attribute) {
                $attributes[$attribute->name] = $attribute->value;
            }

            $text = $this->hasElementChild($model) ? '' : trim($model->textContent);
            $name = $attributes['Name'] ?? ($text !== '' ? $text : null);
            $models[] = [
                'name' => $name,
                'text' => $text !== '' ? $text : null,
                'attributes' => $attributes,
            ];
        }

        $abiCodes = [];

        foreach (['AbiCode', 'ABICode'] as $name) {
            foreach ($document->getElementsByTagName($name) as $code) {
                $value = trim($code->textContent);

                if ($value !== '') {
                    $abiCodes[] = $value;
                }
            }
        }

        $specifications = [];

        foreach ($document->getElementsByTagName('Spec') as $spec) {
            if (! $spec instanceof DOMElement) {
                continue;
            }

            $plan = null;

            foreach ($spec->childNodes as $child) {
                if ($child instanceof DOMElement && $child->nodeName === 'CarPlanDefinition') {
                    $plan = $child;
                }
            }

            $specifications[] = [
                'identifier' => $spec->getAttribute('Identifier') !== '' ? $spec->getAttribute('Identifier') : null,
                'type' => $this->child($spec, 'Type'),
                'engine_capacity' => $this->child($spec, 'EngineCapacity'),
                'year_production_starts' => $this->child($spec, 'YearProductionStarts'),
                'year_production_end' => $this->child($spec, 'YearProductionEnd'),
                'abi_code' => $this->child($spec, 'AbiCode') ?? $this->child($spec, 'ABICode'),
                'doors' => $plan instanceof DOMElement ? $this->child($plan, 'Doors') : null,
                'body_type' => $plan instanceof DOMElement ? $this->child($plan, 'BodyType') : null,
                'fuel_type' => $plan instanceof DOMElement ? $this->child($plan, 'FuelType') : null,
                'transmission_type' => $plan instanceof DOMElement ? $this->child($plan, 'TransmissionType') : null,
            ];
        }

        $descriptions = [];

        foreach (['Description', 'VehicleDescription'] as $name) {
            foreach ($document->getElementsByTagName($name) as $description) {
                $value = trim($description->textContent);

                if ($value !== '') {
                    $descriptions[] = $value;
                }
            }
        }

        $message = null;
        $code = null;

        if ($error instanceof DOMElement) {
            $code = $this->child($error, 'Id');
            $message = trim(implode(' ', array_filter([
                $this->child($error, 'Message'),
                $this->child($error, 'Details'),
            ])));
        }

        return [
            'result' => $error instanceof DOMElement ? 'provider_validation' : 'ok',
            'provider_code' => $code,
            'provider_message' => $message !== '' ? $message : null,
            'models' => $models,
            'specifications' => $specifications,
            'abi_codes' => array_values(array_unique($abiCodes)),
            'descriptions' => $descriptions,
        ];
    }

    private function hasElementChild(DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                return true;
            }
        }

        return false;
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

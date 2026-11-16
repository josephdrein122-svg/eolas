<?php

namespace App\Services\Home;

/**
 * Compares the shared Home questions with what is known about Open GI HostedQuotes.
 * No XML tag is invented. A false mapping means the inner documents have not been verified.
 */
class HomeMappingReadiness
{
    public function __construct(private HomeRiskCatalogue $catalogue) {}

    /**
     * @return list<array{question: string, field: string, type: string, mapped: bool, enumeration: null, missing: string, conditional: string|null}>
     */
    public function rows(): array
    {
        $rows = [];

        foreach ($this->catalogue->fields() as $field) {
            $when = is_array($field['show_when'] ?? null) ? $field['show_when'] : null;
            $rows[] = [
                'question' => (string) $field['label'],
                'field' => (string) $field['name'],
                'type' => (string) $field['type'],
                'mapped' => false,
                'enumeration' => null,
                'missing' => 'No field inside requestXML or riskXML is confirmed for this question.',
                'conditional' => is_array($when)
                    ? 'Shown when '.(string) ($when['field'] ?? '').' is '.(string) ($when['value'] ?? '').'.'
                    : null,
            ];
        }

        return $rows;
    }

    /**
     * Facts still required before a Home risk document can be built.
     * No XML element is supplied here.
     *
     * @return list<string>
     */
    public function missingSchema(): array
    {
        return [
            'HostedQuoteRiskHome.xsd was not found. HostedQuoteRiskMotor.xsd is a Motor schema and is not a Home mapping.',
            'The published HostedQuotes XSD describes the SOAP wrappers. It does not define the Home risk structure.',
            'No Home XML element, XPath, data type, required flag, occurrence, length, or enumeration restriction is confirmed.',
            'No Home question is linked to an ABI or VT list. Motor list names are not used for Home.',
            'Home getListNames for the tested arrangement returned Open GI error 3009, so that product is not treated as activated.',
            'No BrokerReference is configured. A field lookup that requires one is refused.',
            'Guide v29 section 6.7 documents getSchemes. It has not been authorised, so no Home scheme request is sent.',
            'getQuote and Home riskXML are not built. Home rating stays off.',
        ];
    }
}

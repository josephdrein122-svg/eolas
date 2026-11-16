<?php

namespace App\Integrations\Brooms;

/**
 * Validates and parses a create-brooms document without contacting Open GI.
 */
class MockBroomsClient implements BroomsClient
{
    public function __construct(
        private BroomsXmlValidator $validator,
        private BroomsResponseParser $parser,
    ) {}

    public function submit(string $xml): array
    {
        if (config('integrations.providers.brooms.simulate') === 'timeout') {
            throw new BroomsTimeoutException('Open GI BROOMS did not respond before the timeout. No live call was made.');
        }

        $missing = $this->validator->validate($xml);
        $response = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Envelope xmlns="http://schemas.xmlsoap.org/soap/envelope/">
    <Body>
        <result>MOCK</result>
        <status>not_submitted</status>
        <policyRef></policyRef>
    </Body>
</Envelope>
XML;

        return [
            'status' => 'not_submitted',
            'missing' => $missing,
            'response' => $this->parser->parse($response),
            'redacted_request' => (new BroomsXmlBuilder)->redact($xml),
        ];
    }
}

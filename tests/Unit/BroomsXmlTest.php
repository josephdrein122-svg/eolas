<?php

namespace Tests\Unit;

use App\Integrations\Brooms\BroomsFrames;
use App\Integrations\Brooms\BroomsResponseParser;
use App\Integrations\Brooms\BroomsXmlBuilder;
use App\Integrations\Brooms\BroomsXmlValidator;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;

class BroomsXmlTest extends TestCase
{
    public function test_gap_xml_matches_the_sanitised_create_brooms_fixture(): void
    {
        $fixture = require __DIR__.'/../Fixtures/Brooms/sanitised-gap.php';
        $xml = $this->builder()->build('gap', $fixture['client'], $fixture['product']);

        $this->assertSame([], (new BroomsXmlValidator)->validate($xml));
        $this->assertSame(BroomsFrames::GAP_ORDER, $this->childNames($xml, 'broomspolicy'));

        foreach ($fixture['expected'] as $frame => $children) {
            $this->assertSame($children, $this->frame($xml, $frame));
        }

        $this->assertStringContainsString('<messageType>OICXS</messageType>', $xml);
        $this->assertStringContainsString('<char20.1>create-brooms</char20.1>', $xml);
        $this->assertStringContainsString('<queue>1</queue>', $xml);
        $this->assertStringNotContainsString('<WEDI', $xml);
        $this->assertStringNotContainsString('<GAPX', $xml);
        $this->assertStringNotContainsString('<NEGX', $xml);
        $this->assertStringNotContainsString('<notes', $xml);
        $this->assertStringNotContainsString('TBC', $xml);
        $this->assertStringNotContainsString('SUPERSECRET', (new BroomsXmlBuilder)->redact($xml));
        $this->assertStringContainsString('[redacted]', (new BroomsXmlBuilder)->redact($xml));
    }

    public function test_wedding_xml_matches_the_sanitised_create_brooms_fixture(): void
    {
        $fixture = require __DIR__.'/../Fixtures/Brooms/sanitised-wedding.php';
        $xml = $this->builder()->build('wedding', $fixture['client'], $fixture['product']);

        $this->assertSame([], (new BroomsXmlValidator)->validate($xml));
        $this->assertSame(BroomsFrames::WEDDING_ORDER, $this->childNames($xml, 'broomspolicy'));

        foreach ($fixture['expected'] as $frame => $children) {
            $this->assertSame($children, $this->frame($xml, $frame));
        }

        $this->assertStringNotContainsString('<GAPQ', $xml);
        $this->assertStringNotContainsString('<BFH', $xml);
        $this->assertStringNotContainsString('<GAPP', $xml);
        $this->assertStringNotContainsString('SUPERSECRET', (new BroomsXmlBuilder)->redact($xml));
    }

    public function test_a_mock_response_parses_without_inventing_a_policy_reference(): void
    {
        $parsed = (new BroomsResponseParser)->parse(<<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Envelope xmlns="http://schemas.xmlsoap.org/soap/envelope/">
    <Body>
        <result>MOCK</result>
        <status>not_submitted</status>
        <policyRef></policyRef>
    </Body>
</Envelope>
XML);

        $this->assertSame('not_submitted', $parsed['status']);
        $this->assertSame('', $parsed['policy_reference']);
    }

    private function builder(): BroomsXmlBuilder
    {
        return new BroomsXmlBuilder('SUPERSECRET', 'MARS-TEST', 'B-TEST', 30, '0');
    }

    /**
     * @return list<string>
     */
    private function childNames(string $xml, string $name): array
    {
        return array_keys($this->frame($xml, $name));
    }

    /**
     * @return array<string, string>
     */
    private function frame(string $xml, string $name): array
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument;
        $dom->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $nodes = (new DOMXPath($dom))->query('//*[local-name()="'.$name.'"]');
        $parent = $nodes === false ? null : $nodes->item(0);
        $values = [];

        if ($parent instanceof DOMElement) {
            foreach ($parent->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $values[$child->localName] = $child->textContent;
                }
            }
        }

        return $values;
    }
}

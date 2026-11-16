<?php

namespace App\Integrations\Brooms;

use App\Integrations\Brooms\Mappers\GapBroomsMapper;
use App\Integrations\Brooms\Mappers\WeddingBroomsMapper;
use DateTimeImmutable;
use DateTimeInterface;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;

/**
 * Shared create-brooms envelope. Product mappers own the policy frames.
 * Credentials come from configuration and are never written into source.
 */
class BroomsXmlBuilder
{
    public function __construct(
        private string $licenceKey = '',
        private string $marsReference = '',
        private string $bNumber = '',
        private int $timeoutSeconds = 30,
        private string $branch = '0',
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            licenceKey: (string) config('integrations.providers.brooms.licence_key', ''),
            marsReference: (string) config('integrations.providers.brooms.mars_reference', ''),
            bNumber: (string) config('integrations.providers.brooms.b_number', ''),
            timeoutSeconds: (int) config('integrations.providers.brooms.timeout_seconds', 30),
            branch: (string) config('integrations.providers.brooms.branch', '0'),
        );
    }

    /**
     * @param  array<string, mixed>  $client
     * @param  array<string, mixed>  $product
     */
    public function build(string $productCode, array $client, array $product = []): string
    {
        $mapper = $this->mapper($productCode);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $envelope = $dom->createElementNS('http://schemas.xmlsoap.org/soap/envelope/', 'Envelope');
        $dom->appendChild($envelope);
        $body = $dom->createElementNS('http://schemas.xmlsoap.org/soap/envelope/', 'Body');
        $envelope->appendChild($body);

        $stream = $dom->createElementNS('www.opengi.co.uk', 'xStreamMessage');
        $body->appendChild($stream);
        $process = $dom->createElementNS('www.opengi.co.uk', 'processMessage');
        $stream->appendChild($process);

        $this->text($dom, $process, 'messageType', 'OICXS');
        $this->text($dom, $process, 'branch', $this->branch);
        $this->text($dom, $process, 'marsReference', $this->marsReference);
        $this->text($dom, $process, 'bNumber', $this->bNumber);
        $this->text($dom, $process, 'licenceKey', $this->licenceKey);

        $submission = $dom->createElement('xmlSubmission');
        $process->appendChild($submission);
        $execute = $dom->createElement('xmlexecute');
        $submission->appendChild($execute);

        $job = $dom->createElement('job');
        $execute->appendChild($job);
        $this->text($dom, $job, 'queue', '1');
        $this->text($dom, $job, 'branch', $this->branch);

        $parameters = $dom->createElement('parameters');
        $execute->appendChild($parameters);
        $yzt = $dom->createElement('yzt');
        $parameters->appendChild($yzt);
        $this->text($dom, $yzt, 'char20.1', 'create-brooms');

        $data = $dom->createElement('broomsdata');
        $execute->appendChild($data);
        $broomsClient = $dom->createElement('broomsclient');
        $data->appendChild($broomsClient);
        $this->frame($dom, $broomsClient, 'bcm', BroomsFrames::CLIENT, $client);

        $policy = $dom->createElement('broomspolicy');
        $data->appendChild($policy);
        $mapper->append($dom, $policy, $product, $this);

        $this->text($dom, $process, 'timeout', (string) $this->timeoutSeconds);

        return $dom->saveXML() ?: '';
    }

    public function redact(string $xml): string
    {
        return (string) preg_replace('/(<licenceKey>)(.*?)(<\/licenceKey>)/s', '$1[redacted]$3', $xml);
    }

    /**
     * @param  list<string>  $order
     * @param  array<string, mixed>  $values
     */
    public function frame(DOMDocument $dom, DOMElement $parent, string $name, array $order, array $values): void
    {
        $frame = $dom->createElement($name);
        $parent->appendChild($frame);

        foreach ($order as $child) {
            $this->text($dom, $frame, $child, $this->scalar($values[$child] ?? ''));
        }
    }

    public function text(DOMDocument $dom, DOMElement $parent, string $name, string $value): void
    {
        $element = $dom->createElement($name);
        $element->appendChild($dom->createTextNode($value));
        $parent->appendChild($element);
    }

    public function scalar(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('d/m/Y');
        }

        if ($value === null) {
            return '';
        }

        $text = trim((string) $value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) !== 1) {
            return $text;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $parsed instanceof DateTimeImmutable ? $parsed->format('d/m/Y') : $text;
    }

    private function mapper(string $productCode): GapBroomsMapper|WeddingBroomsMapper
    {
        return match ($productCode) {
            'gap' => new GapBroomsMapper,
            'wedding' => new WeddingBroomsMapper,
            default => throw new InvalidArgumentException('No BROOMS mapper is configured for '.$productCode.'.'),
        };
    }
}

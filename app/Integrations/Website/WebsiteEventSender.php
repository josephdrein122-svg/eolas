<?php

namespace App\Integrations\Website;

use App\Support\Redactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Posts one idempotent signed event to the Eòlas ingestion receiver.
 * Retries use the same event id and body. Open GI is not called.
 */
class WebsiteEventSender
{
    /**
     * @param  (callable(string, array<string, string>, string): array{status: int, body: string})|null  $transport
     */
    public function __construct(private mixed $transport = null) {}

    /**
     * @param  array<string, mixed>  $event
     */
    public function send(string $source, array $event): WebsiteEventResult
    {
        $eventId = is_string($event['event_id'] ?? null) ? $event['event_id'] : '';

        if (! in_array($source, ['gap', 'wedding'], true) || $eventId === '') {
            return new WebsiteEventResult(false, false, 0, null, $eventId === '' ? null : $eventId, null, 'The source and a stable event id are required.');
        }

        if (! (bool) config('integrations.website_senders.enabled', false)) {
            Log::info('website-event.disabled', [
                'source' => $source,
                'event_id' => $eventId,
                'event_type' => $event['event_type'] ?? null,
            ]);

            return WebsiteEventResult::disabled($eventId);
        }

        $endpoint = rtrim((string) config('integrations.website_senders.endpoint', ''), '/');
        $secret = (string) config('integrations.ingestion.sources.'.$source.'.secret', '');

        if ($endpoint === '' || $secret === '') {
            return new WebsiteEventResult(false, false, 0, null, $eventId, null, 'The ingestion URL or signing secret is not configured.');
        }

        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp."\n".$body, $secret);
        $url = $endpoint.'/'.$source;
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'X-Eolas-Timestamp' => $timestamp,
            'X-Eolas-Signature' => $signature,
        ];
        $attempts = 0;
        $lastStatus = null;
        $lastBody = null;
        $retries = max(0, (int) config('integrations.website_senders.retry_times', 2));

        while ($attempts <= $retries) {
            $attempts++;

            try {
                $response = $this->dispatch($url, $headers, $body);
            } catch (ConnectionException $exception) {
                $this->logAttempt($source, $event, $attempts, null, $exception->getMessage());

                if ($attempts <= $retries) {
                    $this->pause();

                    continue;
                }

                return new WebsiteEventResult(false, false, $attempts, null, $eventId, null, 'The ingestion receiver could not be reached.');
            }

            $lastStatus = $response['status'];
            $lastBody = $response['body'];
            $this->logAttempt($source, $event, $attempts, $lastStatus, null);

            if ($lastStatus < 500 && $lastStatus !== 429) {
                return new WebsiteEventResult($lastStatus >= 200 && $lastStatus < 300, false, $attempts, $lastStatus, $eventId, $lastBody, null);
            }

            if ($attempts <= $retries) {
                $this->pause();
            }
        }

        return new WebsiteEventResult(false, false, $attempts, $lastStatus, $eventId, $lastBody, 'The ingestion receiver did not accept the event.');
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, body: string}
     */
    private function dispatch(string $url, array $headers, string $body): array
    {
        if (is_callable($this->transport)) {
            $response = ($this->transport)($url, $headers, $body);

            return [
                'status' => (int) $response['status'],
                'body' => (string) $response['body'],
            ];
        }

        $timeout = max(1, (int) config('integrations.website_senders.timeout_seconds', 10));
        $response = Http::connectTimeout(3)
            ->timeout($timeout)
            ->withHeaders($headers)
            ->withBody($body, 'application/json')
            ->post($url);

        return [
            'status' => $response->status(),
            'body' => $response->body(),
        ];
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function logAttempt(string $source, array $event, int $attempt, ?int $status, ?string $error): void
    {
        Log::info('website-event.attempt', Redactor::scrub([
            'source' => $source,
            'event_id' => $event['event_id'] ?? null,
            'event_type' => $event['event_type'] ?? null,
            'quote_reference' => $event['quote_reference'] ?? null,
            'attempt' => $attempt,
            'status' => $status,
            'error' => $error,
        ]));
    }

    private function pause(): void
    {
        $milliseconds = max(0, (int) config('integrations.website_senders.retry_milliseconds', 0));

        if ($milliseconds > 0) {
            Sleep::for($milliseconds)->milliseconds();
        }
    }
}

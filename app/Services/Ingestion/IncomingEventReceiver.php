<?php

namespace App\Services\Ingestion;

use App\Enums\IngestionEventType;
use App\Enums\IngestionStatus;
use App\Enums\IntegrationProvider;
use App\Jobs\ProcessIngestionEvent;
use App\Models\Brand;
use App\Models\IngestionEvent;
use App\Models\IntegrationAuditEvent;
use App\Support\Redactor;
use Illuminate\Http\JsonResponse;

class IncomingEventReceiver
{
    public function __construct(private IngestionSignature $signatures) {}

    public function accept(string $provider, string $body, ?string $timestamp, ?string $signature): JsonResponse
    {
        $source = IntegrationProvider::tryFrom($provider);

        if (! in_array($source, [IntegrationProvider::Gap, IntegrationProvider::Wedding], true)) {
            return response()->json(['message' => 'Unknown source.'], 404);
        }

        $secret = (string) config('integrations.ingestion.sources.'.$source->value.'.secret', '');

        if (! $this->signatures->valid($secret, (string) $timestamp, $body, strtolower((string) $signature))) {
            $this->reject($source, 'The signature was rejected.');

            return response()->json(['message' => 'The signature was rejected.'], 401);
        }

        $decoded = json_decode($body, true);

        if (! is_array($decoded)) {
            return response()->json(['message' => 'The event body must be a JSON object.'], 422);
        }

        $eventType = IngestionEventType::tryFrom((string) ($decoded['event_type'] ?? ''));
        $eventId = InboundValues::text($decoded['event_id'] ?? null, 100);

        if (! $eventType instanceof IngestionEventType || $eventId === null) {
            return response()->json(['message' => 'The event id and event type are required.'], 422);
        }

        $brandCode = (string) config('integrations.ingestion.sources.'.$source->value.'.brand_code', '');
        $brand = $brandCode === '' ? null : Brand::query()->where('code', $brandCode)->first();

        if (! $brand instanceof Brand) {
            return response()->json(['message' => 'The source brand is not configured.'], 422);
        }

        $payload = Redactor::scrub($decoded);
        unset($payload['brand_id']);

        $existing = IngestionEvent::withoutGlobalScopes()
            ->where('provider', $source)
            ->where('external_event_id', $eventId)
            ->first();

        if ($existing instanceof IngestionEvent && $existing->status === IngestionStatus::Processed && ! in_array($existing->brooms_status, ['timeout', 'failed'], true)) {
            return $this->present($existing);
        }

        if ($existing instanceof IngestionEvent && $existing->status !== IngestionStatus::Processed) {
            $existing->fill([
                'payload' => $payload,
                'status' => IngestionStatus::Accepted,
                'error_message' => null,
                'source_website' => InboundValues::text($payload['source_website'] ?? null),
                'sales_channel' => InboundValues::text($payload['sales_channel'] ?? null, 50),
            ])->save();
            $event = $existing;
        } elseif ($existing instanceof IngestionEvent) {
            $event = $existing;
        } else {
            $event = IngestionEvent::query()->create([
                'brand_id' => $brand->id,
                'provider' => $source,
                'event_type' => $eventType,
                'external_event_id' => $eventId,
                'status' => IngestionStatus::Accepted,
                'source_website' => InboundValues::text($payload['source_website'] ?? null),
                'sales_channel' => InboundValues::text($payload['sales_channel'] ?? null, 50),
                'payload' => $payload,
            ]);
        }

        ProcessIngestionEvent::dispatch($event->id);

        return $this->present($event->fresh() ?? $event);
    }

    private function present(IngestionEvent $event): JsonResponse
    {
        return response()->json([
            'status' => $event->status->value,
            'event_id' => $event->external_event_id,
            'customer_id' => $event->customer_id,
            'quotation_id' => $event->quotation_id,
            'policy_id' => $event->policy_id,
            'reconciliation_status' => $event->reconciliation_status?->value,
            'message' => $event->error_message,
        ]);
    }

    private function reject(IntegrationProvider $provider, string $message): void
    {
        IntegrationAuditEvent::query()->create([
            'provider' => $provider,
            'operation' => 'ingest.rejected',
            'status' => 'rejected',
            'request_meta' => ['live_call_made' => false],
            'error_message' => $message,
            'occurred_at' => now(),
        ]);
    }
}

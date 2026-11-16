<?php

namespace App\Integrations\Brooms;

use App\Enums\IntegrationProvider;
use App\Models\IngestionEvent;
use App\Models\InsurancePolicy;
use App\Models\IntegrationAuditEvent;
use InvalidArgumentException;

class BroomsPolicySubmission
{
    public function __construct(
        private BroomsClient $client,
        private BroomsPolicyFields $fields,
    ) {}

    public function submit(InsurancePolicy $policy, IngestionEvent $event): void
    {
        if (in_array($event->brooms_status, ['not_submitted', 'already_recorded'], true)) {
            return;
        }

        $policy->loadMissing(['product', 'externalReferences']);

        if ($policy->externalReferences->contains(fn ($reference): bool => $reference->system === 'brooms' && $reference->external_type === 'policy')) {
            $event->brooms_status = 'already_recorded';
            $event->error_message = 'An Open GI policy reference is already recorded, so create-brooms was not sent.';
            $event->save();

            return;
        }

        try {
            [$client, $product] = $this->fields->forPolicy($policy);
            $xml = BroomsXmlBuilder::fromConfig()->build($policy->product->code, $client, $product);

            $result = $this->client->submit($xml);
            $this->audit($result['status'], $result['redacted_request'], $result['response'], $result['missing'], null);
            $event->brooms_status = 'not_submitted';
            $event->error_message = $result['missing'] === []
                ? null
                : 'BROOMS mapping is incomplete ('.implode(', ', $result['missing']).'). No Open GI call was made.';
        } catch (BroomsTimeoutException $exception) {
            $this->audit('timeout', null, ['live_call_made' => false], [], $exception->getMessage());
            $event->brooms_status = 'timeout';
            $event->error_message = $exception->getMessage();
        } catch (InvalidArgumentException $exception) {
            $this->audit('failed', null, ['live_call_made' => false], [], $exception->getMessage());
            $event->brooms_status = 'failed';
            $event->error_message = $exception->getMessage();
        }

        $event->save();
    }

    /**
     * @param  array<string, mixed>|null  $response
     * @param  list<string>  $missing
     */
    private function audit(string $status, ?string $xml, ?array $response, array $missing, ?string $error): void
    {
        IntegrationAuditEvent::query()->create([
            'provider' => IntegrationProvider::Brooms,
            'operation' => 'create-brooms',
            'status' => $status,
            'request_meta' => [
                'live_call_made' => false,
                'xml' => $xml,
                'missing' => $missing,
            ],
            'response_meta' => $response,
            'error_message' => $error,
            'occurred_at' => now(),
        ]);
    }
}

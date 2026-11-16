<?php

namespace App\Services\Ai;

use App\Models\AiAuditEvent;
use App\Models\User;
use Illuminate\Support\Facades\Context;

class AiConnectionProbe
{
    public function __construct(
        private AiTransmissionPolicy $transmission,
        private AiChatClient $client,
    ) {}

    /**
     * @return array{sent: bool, message: string}
     */
    public function run(User $user): array
    {
        if (! $this->transmission->keyStored() || ! (bool) config('eolas_ai.enabled')) {
            return $this->refused($user, 'no_key', 'No replacement key is stored. Nothing was sent.');
        }

        if (! $this->transmission->mayRunConnectionTest()) {
            return $this->refused($user, 'not_approved', 'The provider and the connection-test data category have not been approved. The synthetic check was not sent.');
        }

        $result = $this->client->complete(
            $user,
            'connection_test',
            'Reply with the single word ready.',
            'Reply with the single word ready.',
        );
        $ready = $result['ok'] && is_string($result['text']) && $this->isReady($result['text']);
        $sent = in_array($result['reason'], ['completed', 'rate_limited', 'provider_error'], true);

        $this->record($user, $ready ? 'acknowledged' : ($result['reason'] === 'completed' ? 'unexpected' : $result['reason']), $sent);

        $message = match (true) {
            $ready => 'The provider answered the synthetic check. No customer, quotation, or email was included.',
            $result['reason'] === 'rate_limited' => 'The provider is limiting requests. The synthetic check was not repeated.',
            $result['reason'] === 'unavailable' => 'The provider did not respond. No customer record was included.',
            default => 'A synthetic check was sent. The reply was not the expected acknowledgement, so the reply text is not shown.',
        };

        return ['sent' => $sent, 'message' => $message];
    }

    /**
     * @return array{sent: bool, message: string}
     */
    private function refused(User $user, string $outcome, string $message): array
    {
        $this->record($user, $outcome, false);

        return ['sent' => false, 'message' => $message];
    }

    private function isReady(string $text): bool
    {
        $normalised = strtolower(trim($text));
        $normalised = trim($normalised, " \t\n\r\0\x0B.!?\"'`");

        return $normalised === 'ready';
    }

    private function record(User $user, string $outcome, bool $sent): void
    {
        $brandId = Context::get('brand_id');

        if (! is_string($brandId) || $brandId === '') {
            return;
        }

        AiAuditEvent::query()->create([
            'brand_id' => $brandId,
            'user_id' => $user->id,
            'event' => 'connection_test',
            'outcome' => $outcome,
            'metadata' => [
                'sent' => $sent,
                'provider' => config('eolas_ai.provider'),
                'model' => config('eolas_ai.model'),
                'synthetic' => true,
            ],
            'occurred_at' => now(),
        ]);
    }
}

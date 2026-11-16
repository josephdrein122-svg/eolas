<?php

namespace App\Services\Ai;

use App\Models\AiAuditEvent;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AiChatClient
{
    public function __construct(private AiTransmissionPolicy $transmission) {}

    /**
     * @return array{ok: bool, text: ?string, reason: string, tokens: int}
     */
    public function complete(User $user, string $purpose, string $system, string $userText): array
    {
        if (! $this->transmission->allows($purpose)) {
            $this->record($user, $purpose, 'not_approved', false, 0, '0.000000');

            return ['ok' => false, 'text' => null, 'reason' => 'not_approved', 'tokens' => 0];
        }

        if ($this->overDailyLimit() || $this->overMonthlyLimit()) {
            $this->record($user, $purpose, 'limit', false, 0, '0.000000');

            return ['ok' => false, 'text' => null, 'reason' => 'limit', 'tokens' => 0];
        }

        $attempt = 0;

        while ($attempt < 2) {
            $attempt++;

            try {
                $response = Http::connectTimeout(5)
                    ->timeout((int) config('eolas_ai.timeout_seconds'))
                    ->withToken((string) config('eolas_ai.api_key'))
                    ->acceptJson()
                    ->post($this->endpoint(), [
                        'model' => config('eolas_ai.model'),
                        'temperature' => 0.2,
                        'messages' => [
                            ['role' => 'system', 'content' => $system],
                            ['role' => 'user', 'content' => $userText],
                        ],
                    ]);
            } catch (ConnectionException) {
                if ($attempt < 2) {
                    continue;
                }

                $this->record($user, $purpose, 'unavailable', false, 0, '0.000000');

                return ['ok' => false, 'text' => null, 'reason' => 'unavailable', 'tokens' => 0];
            }

            if ($response->status() === 429) {
                $this->record($user, $purpose, 'rate_limited', true, 0, '0.000000');

                return ['ok' => false, 'text' => null, 'reason' => 'rate_limited', 'tokens' => 0];
            }

            if (! $response->successful()) {
                Log::warning('ai.provider_error', ['purpose' => $purpose, 'status' => $response->status()]);
                $this->record($user, $purpose, 'provider_error', true, 0, '0.000000');

                return ['ok' => false, 'text' => null, 'reason' => 'provider_error', 'tokens' => 0];
            }

            $text = $response->json('choices.0.message.content');
            $tokens = (int) $response->json('usage.prompt_tokens') + (int) $response->json('usage.completion_tokens');
            $cost = $this->estimate(
                (int) $response->json('usage.prompt_tokens'),
                (int) $response->json('usage.completion_tokens'),
            );

            $this->record($user, $purpose, 'completed', true, $tokens, $cost);

            return [
                'ok' => is_string($text) && trim($text) !== '',
                'text' => is_string($text) ? trim($text) : null,
                'reason' => 'completed',
                'tokens' => $tokens,
            ];
        }

        return ['ok' => false, 'text' => null, 'reason' => 'unavailable', 'tokens' => 0];
    }

    public function monthCost(): string
    {
        $total = 0.0;

        AiAuditEvent::query()
            ->where('event', 'model_request')
            ->where('occurred_at', '>=', now()->startOfMonth())
            ->limit(500)
            ->get(['metadata'])
            ->each(function (AiAuditEvent $event) use (&$total): void {
                $total += (float) ($event->metadata['cost_gbp'] ?? 0);
            });

        return number_format($total, 4, '.', '');
    }

    public function monthTokens(): int
    {
        return (int) AiAuditEvent::query()
            ->where('event', 'model_request')
            ->where('occurred_at', '>=', now()->startOfMonth())
            ->limit(500)
            ->get(['metadata'])
            ->sum(fn (AiAuditEvent $event): int => (int) ($event->metadata['tokens'] ?? 0));
    }

    private function endpoint(): string
    {
        return rtrim((string) config('eolas_ai.base_url'), '/').'/chat/completions';
    }

    private function overDailyLimit(): bool
    {
        $brandId = Context::get('brand_id');

        $count = AiAuditEvent::query()
            ->where('event', 'model_request')
            ->where('outcome', 'completed')
            ->when(is_string($brandId) && $brandId !== '', fn ($query) => $query->where('brand_id', $brandId))
            ->whereDate('occurred_at', now()->toDateString())
            ->count();

        return $count >= (int) config('eolas_ai.daily_request_limit');
    }

    private function overMonthlyLimit(): bool
    {
        return (float) $this->monthCost() >= (float) config('eolas_ai.monthly_limit_gbp');
    }

    private function estimate(int $input, int $output): string
    {
        $usd = ($input / 1_000_000) * (float) config('eolas_ai.input_usd_per_million')
            + ($output / 1_000_000) * (float) config('eolas_ai.output_usd_per_million');

        return number_format($usd * (float) config('eolas_ai.usd_to_gbp'), 6, '.', '');
    }

    private function record(User $user, string $purpose, string $outcome, bool $sent, int $tokens, string $cost): void
    {
        $brandId = Context::get('brand_id');

        if (! is_string($brandId) || $brandId === '') {
            return;
        }

        AiAuditEvent::query()->create([
            'brand_id' => $brandId,
            'user_id' => $user->id,
            'event' => 'model_request',
            'outcome' => $outcome,
            'metadata' => [
                'purpose' => $purpose,
                'sent' => $sent,
                'model' => config('eolas_ai.model'),
                'tokens' => $tokens,
                'cost_gbp' => $cost,
                'personal_data' => false,
            ],
            'occurred_at' => now(),
        ]);
    }
}

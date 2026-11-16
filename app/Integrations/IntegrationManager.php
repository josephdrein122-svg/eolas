<?php

namespace App\Integrations;

use App\Integrations\Adapters\BroomsAdapter;
use App\Integrations\Adapters\CycleAdapter;
use App\Integrations\Adapters\GapAdapter;
use App\Integrations\Adapters\NvtAdapter;
use App\Integrations\Adapters\OpenQuoteAdapter;
use App\Integrations\Adapters\RentGuaranteeAdapter;
use App\Integrations\Adapters\WeddingAdapter;
use App\Models\IntegrationAuditEvent;
use App\Support\Redactor;
use Illuminate\Support\Facades\Context;
use InvalidArgumentException;

class IntegrationManager
{
    public function __construct(
        private NvtAdapter $nvt,
        private BroomsAdapter $brooms,
        private OpenQuoteAdapter $openQuote,
        private GapAdapter $gap,
        private WeddingAdapter $wedding,
        private CycleAdapter $cycle,
        private RentGuaranteeAdapter $rentGuarantee,
    ) {}

    /**
     * @return list<IntegrationAdapter>
     */
    public function all(): array
    {
        return [
            $this->nvt,
            $this->brooms,
            $this->openQuote,
            $this->gap,
            $this->wedding,
            $this->cycle,
            $this->rentGuarantee,
        ];
    }

    public function find(string $provider): IntegrationAdapter
    {
        foreach ($this->all() as $adapter) {
            if ($adapter->provider()->value === $provider) {
                return $adapter;
            }
        }

        throw new InvalidArgumentException('Unknown integration provider.');
    }

    /**
     * @return array{connected: bool, live_call_made: bool, provider: string, message: string, mock: array<string, mixed>}
     */
    public function demonstrate(string $provider): array
    {
        $adapter = $this->find($provider);
        $status = $adapter->mockStatus();

        IntegrationAuditEvent::query()->create([
            'provider' => $adapter->provider(),
            'operation' => 'mock_status',
            'status' => 'mock',
            'request_meta' => Redactor::scrub([
                'provider' => $provider,
                'live_call_made' => false,
            ]),
            'response_meta' => Redactor::scrub($status),
            'duration_ms' => 0,
            'occurred_at' => now(),
        ]);

        return $status;
    }

    public function currentEnvironment(): string
    {
        return (string) config('integrations.environment', config('app.env'));
    }

    public function brandId(): ?string
    {
        $brandId = Context::get('brand_id');

        return is_string($brandId) ? $brandId : null;
    }
}

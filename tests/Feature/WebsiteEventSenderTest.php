<?php

namespace Tests\Feature;

use App\Integrations\Website\WebsiteEventSender;
use App\Integrations\Website\WebsiteJourneyEvents;
use App\Models\IngestionEvent;
use App\Models\InsurancePolicy;
use App\Models\IntegrationAuditEvent;
use App\Models\Quotation;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebsiteEventSenderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
            InsuranceCatalogueSeeder::class,
        ]);

        config([
            'integrations.ingestion.sources.gap.secret' => 'test-gap-secret',
            'integrations.ingestion.sources.wedding.secret' => 'test-wedding-secret',
            'integrations.ingestion.sources.gap.brand_code' => 'RIV',
            'integrations.ingestion.sources.wedding.brand_code' => 'RIV',
            'integrations.providers.brooms.simulate' => null,
            'integrations.website_senders.enabled' => false,
            'integrations.website_senders.endpoint' => 'https://uat.example.test/integrations/events',
        ]);
    }

    public function test_a_disabled_sender_does_not_post_an_event(): void
    {
        $called = false;
        $sender = new WebsiteEventSender(function () use (&$called): array {
            $called = true;

            return ['status' => 200, 'body' => ''];
        });

        $result = $sender->send('gap', $this->quotation());

        $this->assertTrue($result->disabled);
        $this->assertFalse($result->sent);
        $this->assertFalse($called);
        $this->assertSame(0, Quotation::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_signed_gap_journey_is_accepted_by_the_local_receiver_without_a_second_brooms_request(): void
    {
        config(['integrations.website_senders.enabled' => true]);
        $sender = new WebsiteEventSender(function (string $url, array $headers, string $body): array {
            $response = $this->call('POST', (string) parse_url($url, PHP_URL_PATH), [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_EOLAS_TIMESTAMP' => $headers['X-Eolas-Timestamp'],
                'HTTP_X_EOLAS_SIGNATURE' => $headers['X-Eolas-Signature'],
            ], $body);

            return ['status' => $response->getStatusCode(), 'body' => $response->getContent()];
        });

        $this->assertTrue($sender->send('gap', $this->quotation())->sent);
        $sender->send('gap', WebsiteJourneyEvents::payment('gap-pay-1001', 'GAP-WEB-1001', 'confirmed'));
        $result = $sender->send('gap', WebsiteJourneyEvents::policy(
            'gap-pol-1001',
            'GAP-WEB-1001',
            'GAP-POL-1001',
            'BROOMS-POL-1001',
            'BROOMS-CUS-1001',
            'AGG-1001',
            ['insurer_code' => 'DEMO-S', 'scheme_code' => 'GAP-DEMO'],
        ));

        $this->assertTrue($result->sent);
        $this->assertSame(200, $result->status);
        $this->assertSame(1, Quotation::query()->count());
        $this->assertSame(1, InsurancePolicy::query()->count());
        $this->assertSame(0, IntegrationAuditEvent::query()->where('operation', 'create-brooms')->count());
        $this->assertSame('already_recorded', IngestionEvent::query()->where('external_event_id', 'gap-pol-1001')->value('brooms_status'));
    }

    public function test_a_receiver_error_is_retried_with_the_same_event_id(): void
    {
        config([
            'integrations.website_senders.enabled' => true,
            'integrations.website_senders.retry_times' => 1,
        ]);
        Http::fake([
            'https://uat.example.test/integrations/events/wedding' => Http::sequence()
                ->push(['message' => 'busy'], 503)
                ->push(['status' => 'processed'], 200),
        ]);

        $event = WebsiteJourneyEvents::quotation(
            'wed-qte-1001',
            'WED-WEB-1001',
            'https://onlinequote.example.test/wedding',
            ['first_name' => 'Helen', 'last_name' => 'Cartwright'],
            ['ceremony' => ['name' => 'The Grand Hotel', 'date' => '2027-06-12']],
            ['total' => '48.00'],
            ['inception_date' => '2026-11-06', 'payment_status' => 'not_requested'],
        );
        $result = (new WebsiteEventSender)->send('wedding', $event);

        $this->assertTrue($result->sent);
        $this->assertSame(2, $result->attempts);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request['event_id'] === 'wed-qte-1001'
            && $request->hasHeader('X-Eolas-Signature')
            && ! str_contains($request->body(), 'create-brooms'));
    }

    /**
     * @return array<string, mixed>
     */
    private function quotation(): array
    {
        return WebsiteJourneyEvents::quotation(
            'gap-qte-1001',
            'GAP-WEB-1001',
            'https://onlinequote.example.test/gap',
            [
                'title' => 'Ms',
                'first_name' => 'Helen',
                'last_name' => 'Cartwright',
                'email' => 'helen.gap@example.com',
                'phone' => '01273000000',
                'date_of_birth' => '1984-04-12',
                'address' => ['line_1' => '18 Kingsway', 'city' => 'Brighton', 'postcode' => 'BN1 4GH'],
            ],
            [
                'risk' => [
                    'registration' => 'AB12 CDE',
                    'make' => 'Ford',
                    'model' => 'Fiesta',
                    'year' => 2022,
                    'purchase_price' => '14500.00',
                    'purchase_date' => '2024-03-01',
                    'cover_type' => 'Return to invoice',
                    'term_years' => 3,
                    'fuel' => 'Petrol',
                ],
            ],
            [
                'net_premium' => '180.00',
                'ipt' => '21.60',
                'broker_fee' => '15.00',
                'commission' => '40.00',
                'fees' => '15.00',
                'total' => '216.60',
            ],
            [
                'inception_date' => '2026-11-20',
                'purchase_status' => 'quoted',
                'payment_status' => 'pending',
                'insurer_code' => 'DEMO-S',
                'scheme_code' => 'GAP-DEMO',
                'aggregator_reference' => 'AGG-1001',
            ],
        );
    }
}

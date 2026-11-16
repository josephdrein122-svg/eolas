<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Customer;
use App\Models\CustomerMatchCandidate;
use App\Models\IngestionEvent;
use App\Models\InsurancePolicy;
use App\Models\IntegrationAuditEvent;
use App\Models\Quotation;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class IngestionTest extends TestCase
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
            'integrations.providers.brooms.licence_key' => 'SUPERSECRET',
            'integrations.providers.brooms.policy_types.gap' => '',
        ]);
    }

    public function test_a_signed_gap_quotation_creates_a_customer_and_quote_without_a_policy(): void
    {
        $response = $this->postEvent('gap', $this->gapQuotation());

        $response->assertOk()->assertJsonPath('status', 'processed')->assertJsonPath('policy_id', null);

        $customer = Customer::query()->where('email', 'helen.gap@example.com')->firstOrFail();
        $quotation = Quotation::query()->where('customer_id', $customer->id)->firstOrFail();

        $this->assertSame(Brand::query()->where('code', 'RIV')->value('id'), $customer->brand_id);
        $this->assertSame('quoted', $quotation->purchase_status->value);
        $this->assertSame('pending', $quotation->payment_status->value);
        $this->assertSame('180.00', $quotation->latestVersion->net_premium);
        $this->assertSame('40.00', $quotation->latestVersion->commission);
        $this->assertSame('15.00', $quotation->latestVersion->broker_fee);
        $this->assertTrue(Vehicle::query()->where('customer_id', $customer->id)->where('registration', 'AB12 CDE')->exists());
        $this->assertSame(0, InsurancePolicy::query()->count());

        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $this->actingAs($sam)
            ->get(route('customers.show', ['customer' => $customer, 'tab' => 'risks']))
            ->assertOk()
            ->assertSee('AB12 CDE');
        $this->actingAs($sam)
            ->get(route('customers.show', ['customer' => $customer, 'tab' => 'quotes']))
            ->assertOk()
            ->assertSee('GAP website');
    }

    public function test_an_invalid_signature_returns_401_and_creates_no_customer(): void
    {
        $this->postEvent('gap', $this->gapQuotation(), 'wrong-secret')->assertUnauthorized();

        $this->assertSame(0, Customer::query()->where('email', 'helen.gap@example.com')->count());
        $this->assertTrue(IntegrationAuditEvent::query()->where('operation', 'ingest.rejected')->exists());
    }

    public function test_a_stale_signature_returns_401(): void
    {
        $this->postEvent('gap', $this->gapQuotation(), null, time() - 1000)->assertUnauthorized();
        $this->assertSame(0, IngestionEvent::query()->count());
    }

    public function test_a_duplicate_event_does_not_create_a_second_quotation(): void
    {
        $payload = $this->gapQuotation();
        $this->postEvent('gap', $payload)->assertOk();
        $this->postEvent('gap', $payload)->assertOk();

        $this->assertSame(1, Quotation::query()->count());
        $this->assertSame(1, Customer::query()->where('email', 'helen.gap@example.com')->count());
    }

    public function test_email_date_of_birth_and_postcode_match_an_existing_customer(): void
    {
        $existing = $this->customer('helen.gap@example.com', '1984-04-12', 'BN1 4GH');

        $this->postEvent('gap', $this->gapQuotation())->assertOk();

        $this->assertSame(1, Customer::query()->where('email', 'helen.gap@example.com')->count());
        $this->assertSame($existing->id, Quotation::query()->firstOrFail()->customer_id);
    }

    public function test_a_shared_email_creates_a_separate_customer_for_review(): void
    {
        $existing = $this->customer('helen.gap@example.com', '1970-01-01', 'ZZ1 1ZZ');

        $this->postEvent('gap', $this->gapQuotation())->assertOk()->assertJsonPath('reconciliation_status', 'review');

        $this->assertSame(2, Customer::query()->where('email', 'helen.gap@example.com')->count());
        $imported = Customer::query()->where('email', 'helen.gap@example.com')->whereKeyNot($existing->id)->firstOrFail();

        $this->assertNotSame($existing->id, $imported->id);
        $this->assertTrue(CustomerMatchCandidate::query()
            ->where('customer_id', $imported->id)
            ->where('matched_customer_id', $existing->id)
            ->where('status', 'open')
            ->exists());
    }

    public function test_a_supplied_brand_id_does_not_change_the_configured_brand(): void
    {
        $harbour = Brand::query()->where('code', 'HBR')->firstOrFail();
        $payload = $this->gapQuotation();
        $payload['brand_id'] = $harbour->id;

        $this->postEvent('gap', $payload)->assertOk();

        $this->assertSame(
            Brand::query()->where('code', 'RIV')->value('id'),
            Customer::query()->where('email', 'helen.gap@example.com')->value('brand_id'),
        );
    }

    public function test_harbour_staff_cannot_open_a_riviera_imported_customer(): void
    {
        $this->postEvent('gap', $this->gapQuotation())->assertOk();
        $customer = Customer::query()->where('email', 'helen.gap@example.com')->firstOrFail();
        $casey = User::query()->where('email', 'casey.brooks@eolas.test')->firstOrFail();

        $this->actingAs($casey)->get(route('customers.show', $customer))->assertNotFound();
    }

    public function test_a_confirmed_payment_does_not_create_insurance_cover(): void
    {
        $this->postEvent('gap', $this->gapQuotation())->assertOk();
        $this->postEvent('gap', $this->gapPayment('confirmed'))->assertOk()->assertJsonPath('policy_id', null);

        $quotation = Quotation::query()->firstOrFail();
        $this->assertSame('checkout_completed', $quotation->purchase_status->value);
        $this->assertSame('confirmed', $quotation->payment_status->value);
        $this->assertSame(0, InsurancePolicy::query()->count());
    }

    public function test_a_failed_payment_blocks_policy_creation(): void
    {
        $this->postEvent('gap', $this->gapQuotation())->assertOk();
        $this->postEvent('gap', $this->gapPayment('failed'))->assertOk();

        $this->postEvent('gap', $this->gapPolicy())->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('policy_id', null);
        $this->assertSame(0, InsurancePolicy::query()->count());
    }

    public function test_a_policy_event_links_cover_to_the_quotation_after_payment_is_confirmed(): void
    {
        $this->postEvent('gap', $this->gapQuotation())->assertOk();
        $this->postEvent('gap', $this->gapPayment('confirmed'))->assertOk();
        $this->postEvent('gap', $this->gapPolicy())->assertOk()->assertJsonPath('status', 'processed');

        $policy = InsurancePolicy::query()->with('quotation')->firstOrFail();
        $this->assertSame(Quotation::query()->value('id'), $policy->quotation_id);
        $this->assertSame('converted', $policy->quotation->status->value);
        $this->assertSame(1, InsurancePolicy::query()->count());

        $audit = IntegrationAuditEvent::query()->where('operation', 'create-brooms')->firstOrFail();
        $xml = $audit->request_meta['xml'];
        $this->assertSame('not_submitted', $audit->status);
        $this->assertFalse(config('integrations.providers.brooms.enabled'));
        $this->assertStringContainsString('<Ptype>GP</Ptype>', $xml);
        $this->assertStringContainsString('<Brand>Riviera</Brand>', $xml);
        $this->assertStringNotContainsString('<Brand>Riviera Insurance</Brand>', $xml);
        $this->assertStringContainsString('<Insco>Demonstration Insurer South</Insco>', $xml);
        $this->assertStringContainsString('<name>Helen Cartwright</name>', $xml);
        $this->assertStringContainsString('<Lastname>Cartwright</Lastname>', $xml);
        $this->assertStringContainsString('<Makemodel>Ford Fiesta</Makemodel>', $xml);
        $this->assertStringContainsString('<Reg>AB12 CDE</Reg>', $xml);
        $this->assertStringContainsString('<Covertype>Return to invoice</Covertype>', $xml);
        $this->assertStringContainsString('<Paid.amt>216.60</Paid.amt>', $xml);
        $this->assertStringContainsString('<Net>180.00</Net>', $xml);
        $this->assertStringContainsString('<Comm>40.00</Comm>', $xml);
        $this->assertStringContainsString('<IPT>21.60</IPT>', $xml);
        $this->assertStringContainsString('<Fee>15.00</Fee>', $xml);
        $this->assertStringContainsString('<Grandtotal>216.60</Grandtotal>', $xml);
        $this->assertStringContainsString('<Total></Total>', $xml);
        $this->assertStringContainsString('<Paymethod></Paymethod>', $xml);
        $this->assertStringContainsString('<Card.paid></Card.paid>', $xml);
        $this->assertStringContainsString('<Sms.consent></Sms.consent>', $xml);
        $this->assertStringContainsString('<Dpc.to1>Process All Data</Dpc.to1>', $xml);
        $this->assertStringContainsString('<Bank.addr1></Bank.addr1>', $xml);
        $this->assertStringNotContainsString('<WEDI', $xml);
        $this->assertStringNotContainsString('<notes', $xml);
        $this->assertStringNotContainsString('<GAPX', $xml);
        $this->assertStringNotContainsString('TBC', $xml);
        $this->assertFalse($audit->request_meta['live_call_made']);
        $this->assertStringNotContainsString('SUPERSECRET', json_encode($audit->request_meta));
    }

    public function test_a_wedding_policy_generates_its_own_create_brooms_frames(): void
    {
        $this->postEvent('wedding', $this->weddingQuotation(), 'test-wedding-secret')->assertOk();
        $this->postEvent('wedding', [
            'event_id' => 'wed-pay-confirmed',
            'event_type' => 'payment',
            'quote_reference' => 'WED-WEB-1001',
            'purchase_status' => 'checkout_completed',
            'payment_status' => 'confirmed',
        ], 'test-wedding-secret')->assertOk();
        $this->postEvent('wedding', [
            'event_id' => 'wed-pol-1001',
            'event_type' => 'policy',
            'quote_reference' => 'WED-WEB-1001',
            'external_policy_reference' => 'WED-POL-1001',
            'insurer_code' => 'DEMO-N',
            'scheme_code' => 'WEDDING-DEMO',
        ], 'test-wedding-secret')->assertOk();

        $audit = IntegrationAuditEvent::query()->where('operation', 'create-brooms')->firstOrFail();
        $xml = $audit->request_meta['xml'];
        $this->assertStringContainsString('<Ptype>WD</Ptype>', $xml);
        $this->assertStringContainsString('<Ceremonyname>The Grand Hotel</Ceremonyname>', $xml);
        $this->assertStringContainsString('<Part1surname>Cartwright</Part1surname>', $xml);
        $this->assertStringContainsString('<Part2firstname>Owen</Part2firstname>', $xml);
        $this->assertStringContainsString('<Part2surname>Blake</Part2surname>', $xml);
        $this->assertStringContainsString('<Guest2>80</Guest2>', $xml);
        $this->assertStringContainsString('<Banding>Band 2</Banding>', $xml);
        $this->assertStringContainsString('<Quoteref2>WED-WEB-1001</Quoteref2>', $xml);
        $this->assertStringContainsString('<Optselect1></Optselect1>', $xml);
        $this->assertStringContainsString('<Source></Source>', $xml);
        $this->assertStringContainsString('<Liabilitytype></Liabilitytype>', $xml);
        $this->assertStringContainsString('<UltIns01></UltIns01>', $xml);
        $this->assertStringNotContainsString('<GAPQ', $xml);
        $this->assertStringNotContainsString('<BFH', $xml);
        $this->assertFalse($audit->request_meta['live_call_made']);
    }

    public function test_an_imported_policy_with_a_brooms_reference_is_not_submitted_again(): void
    {
        $this->postEvent('gap', $this->gapQuotation())->assertOk();
        $this->postEvent('gap', $this->gapPayment('confirmed'))->assertOk();
        $this->postEvent('gap', array_merge($this->gapPolicy(), [
            'brooms_policy_reference' => 'BROOMS-POL-1001',
            'brooms_customer_reference' => 'BROOMS-CUS-1001',
            'insurer_policy_number' => 'INS-1001',
            'aggregator_reference' => 'AGG-1001',
            'account_number' => '12345678',
        ]))->assertOk();

        $quotation = Quotation::query()->firstOrFail();
        $policy = InsurancePolicy::query()->firstOrFail();

        $this->assertNotSame('GAP-WEB-1001', $quotation->reference);
        $this->assertSame(0, IntegrationAuditEvent::query()->where('operation', 'create-brooms')->count());
        $this->assertSame('already_recorded', IngestionEvent::query()->where('external_event_id', 'gap-pol-1001')->value('brooms_status'));
        $this->assertTrue($quotation->externalReferences()->where('system', 'gap')->where('external_type', 'quote')->where('external_id', 'GAP-WEB-1001')->exists());
        $this->assertTrue($quotation->externalReferences()->where('system', 'aggregator')->where('external_id', 'AGG-1001')->exists());
        $this->assertTrue($policy->externalReferences()->where('system', 'brooms')->where('external_type', 'policy')->where('external_id', 'BROOMS-POL-1001')->exists());
        $this->assertTrue($policy->externalReferences()->where('system', 'insurer')->where('external_id', 'INS-1001')->exists());
        $this->assertTrue($policy->externalReferences()->where('system', 'gap')->where('external_type', 'policy')->where('external_id', 'GAP-POL-1001')->exists());
        $this->assertStringNotContainsString('12345678', json_encode(IngestionEvent::query()->where('external_event_id', 'gap-pol-1001')->value('payload')));
    }

    public function test_a_policy_event_without_a_quotation_can_be_replayed_once_the_quotation_exists(): void
    {
        $this->postEvent('gap', $this->gapPolicy())->assertOk()->assertJsonPath('reconciliation_status', 'unmatched_reference');
        $this->postEvent('gap', $this->gapQuotation())->assertOk();
        $this->postEvent('gap', $this->gapPayment('confirmed'))->assertOk();

        $event = IngestionEvent::query()->where('external_event_id', 'gap-pol-1001')->firstOrFail();
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($alex)->post(route('integrations.events.replay', $event))->assertRedirect();

        $this->assertSame(1, InsurancePolicy::query()->count());
        $this->assertSame('processed', $event->fresh()->status->value);
    }

    public function test_a_brooms_timeout_keeps_the_policy_and_replay_does_not_create_another(): void
    {
        config(['integrations.providers.brooms.simulate' => 'timeout']);
        $this->postEvent('gap', $this->gapQuotation())->assertOk();
        $this->postEvent('gap', $this->gapPayment('confirmed'))->assertOk();
        $this->postEvent('gap', $this->gapPolicy())->assertOk();

        $event = IngestionEvent::query()->where('external_event_id', 'gap-pol-1001')->firstOrFail();
        $this->assertSame('timeout', $event->brooms_status);
        $this->assertSame(1, InsurancePolicy::query()->count());

        config(['integrations.providers.brooms.simulate' => null]);
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $this->actingAs($alex)->post(route('integrations.events.replay', $event))->assertRedirect();

        $this->assertSame(1, InsurancePolicy::query()->count());
        $this->assertSame('not_submitted', $event->fresh()->brooms_status);
    }

    public function test_a_wedding_event_stores_the_ceremony_and_does_not_call_brooms(): void
    {
        $this->postEvent('wedding', $this->weddingQuotation(), 'test-wedding-secret')
            ->assertOk()
            ->assertJsonPath('status', 'processed');

        $quotation = Quotation::query()->firstOrFail();
        $this->assertSame('2027-06-12', $quotation->latestVersion->proposal_data['ceremony']['date']);
        $this->assertSame('The Grand Hotel', $quotation->latestVersion->proposal_data['ceremony']['name']);
        $this->assertSame('not_required', IngestionEvent::query()->value('brooms_status'));
        $this->assertSame(0, IntegrationAuditEvent::query()->where('operation', 'create-brooms')->count());

        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $this->actingAs($sam)
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('The Grand Hotel')
            ->assertSee('A confirmed payment is not insurance cover');
    }

    public function test_a_read_only_user_cannot_replay_an_event(): void
    {
        $this->postEvent('gap', $this->gapPolicy())->assertOk();
        $event = IngestionEvent::query()->firstOrFail();
        $priya = User::query()->where('email', 'priya.nair@eolas.test')->firstOrFail();

        $this->actingAs($priya)->post(route('integrations.events.replay', $event))->assertForbidden();
    }

    public function test_an_agent_can_filter_failed_imports(): void
    {
        $this->postEvent('gap', $this->gapPolicy())->assertOk();
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($alex)
            ->get(route('integrations.events.index', ['status' => 'failed', 'reconciliation' => 'unmatched_reference']))
            ->assertOk()
            ->assertSee('gap-pol-1001')
            ->assertSee('Unmatched reference');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postEvent(string $provider, array $payload, ?string $secret = null, ?int $timestamp = null): TestResponse
    {
        $secret ??= 'test-gap-secret';
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp ??= time();
        $signature = hash_hmac('sha256', $timestamp."\n".$body, $secret);

        return $this->call('POST', '/integrations/events/'.$provider, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_EOLAS_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_EOLAS_SIGNATURE' => $signature,
        ], $body);
    }

    /**
     * @return array<string, mixed>
     */
    private function gapQuotation(): array
    {
        return [
            'event_id' => 'gap-qte-1001',
            'event_type' => 'quotation',
            'source_website' => 'https://onlinequote.example.test/gap',
            'sales_channel' => 'website',
            'quote_reference' => 'GAP-WEB-1001',
            'inception_date' => '2026-11-20',
            'purchase_status' => 'quoted',
            'payment_status' => 'pending',
            'insurer_code' => 'DEMO-S',
            'scheme_code' => 'GAP-DEMO',
            'customer' => [
                'title' => 'Ms',
                'first_name' => 'Helen',
                'last_name' => 'Cartwright',
                'email' => 'helen.gap@example.com',
                'phone' => '01273000000',
                'date_of_birth' => '1984-04-12',
                'address' => ['line_1' => '18 Kingsway', 'city' => 'Brighton', 'postcode' => 'BN1 4GH'],
            ],
            'risk' => [
                'registration' => 'AB12 CDE',
                'make' => 'Ford',
                'model' => 'Fiesta',
                'year' => 2022,
                'purchase_price' => '14500.00',
                'purchase_date' => '2024-03-01',
                'cover_type' => 'Return to invoice',
                'term_years' => 3,
                'indemnity_limit' => '14500.00',
                'fuel' => 'Petrol',
            ],
            'premium' => [
                'net_premium' => '180.00',
                'ipt' => '21.60',
                'broker_fee' => '15.00',
                'commission' => '40.00',
                'fees' => '15.00',
                'total' => '216.60',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function gapPayment(string $status): array
    {
        return [
            'event_id' => 'gap-pay-'.$status,
            'event_type' => 'payment',
            'quote_reference' => 'GAP-WEB-1001',
            'purchase_status' => 'checkout_completed',
            'payment_status' => $status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function gapPolicy(): array
    {
        return [
            'event_id' => 'gap-pol-1001',
            'event_type' => 'policy',
            'quote_reference' => 'GAP-WEB-1001',
            'external_policy_reference' => 'GAP-POL-1001',
            'payment_status' => 'confirmed',
            'insurer_code' => 'DEMO-S',
            'scheme_code' => 'GAP-DEMO',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function weddingQuotation(): array
    {
        return [
            'event_id' => 'wed-qte-1001',
            'event_type' => 'quotation',
            'source_website' => 'https://onlinequote.example.test/wedding',
            'sales_channel' => 'website',
            'quote_reference' => 'WED-WEB-1001',
            'inception_date' => '2026-11-06',
            'purchase_status' => 'quoted',
            'payment_status' => 'not_requested',
            'insurer_code' => 'DEMO-N',
            'scheme_code' => 'WEDDING-DEMO',
            'customer' => [
                'first_name' => 'Helen',
                'last_name' => 'Cartwright',
                'email' => 'helen.wedding@example.com',
                'phone' => '01273000001',
                'date_of_birth' => '1991-05-02',
                'address' => ['line_1' => '4 Western Road', 'city' => 'Brighton', 'postcode' => 'BN1 2AB'],
            ],
            'partner' => [
                'first_name' => 'Owen',
                'last_name' => 'Blake',
                'date_of_birth' => '1990-08-19',
                'email' => 'owen.blake@example.com',
            ],
            'ceremony' => [
                'type' => 'civil',
                'uk_based' => 'yes',
                'name' => 'The Grand Hotel',
                'date' => '12/06/2027',
                'line_1' => '1 Kings Road',
                'city' => 'Brighton',
                'postcode' => 'BN1 1AA',
                'guests' => 80,
            ],
            'reception' => ['held' => 'yes', 'name' => 'The Grand Hotel'],
            'cover' => ['level' => 'Band 2', 'band_value' => '2000.00', 'marquee' => 'no', 'liability' => 'no', 'ceremonial_swords' => 'no'],
            'premium' => ['total' => '48.00', 'ipt' => '5.14'],
        ];
    }

    private function customer(string $email, string $dob, string $postcode): Customer
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $customer = Customer::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-RIV-900001',
            'status' => 'active',
            'first_name' => 'Helen',
            'last_name' => 'Cartwright',
            'display_name' => 'Helen Cartwright',
            'email' => $email,
            'date_of_birth' => $dob,
        ]);
        $customer->addresses()->create([
            'type' => 'correspondence',
            'line_1' => '18 Kingsway',
            'city' => 'Brighton',
            'postcode' => $postcode,
            'country' => 'GB',
            'is_primary' => true,
        ]);

        return $customer;
    }
}

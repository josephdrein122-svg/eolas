<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\MotorQuoteAttempt;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Motor\MotorRiskXml;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuoteJourneyRefinementTest extends TestCase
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
    }

    public function test_an_agent_can_correct_the_customer_without_rewriting_a_rating_attempt(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Alex',
            'last_name' => 'Example',
            'email' => 'alex.example@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('source', 'agent')->firstOrFail();
        $customerId = $quotation->customer_id;
        $attempt = MotorQuoteAttempt::query()->create([
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion->id,
            'brand_id' => $allSport->id,
            'attempt_number' => 1,
            'status' => 'declined',
            'risk_xml' => '<Risk><Person><Surname>Example</Surname></Person></Risk>',
        ]);
        $proposal = $quotation->latestVersion->proposal_data;

        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'customer',
        ]))->assertOk()
            ->assertSee('name="first_name"', false)
            ->assertSee('name="last_name"', false)
            ->assertDontSee('quote-jumps');

        $this->actingAs($agent)->put(route('quotations.agent.customer', $quotation), [
            'journey' => 'guided',
            'title' => 'Mr',
            'first_name' => 'Alex',
            'last_name' => 'Amended',
            'email' => 'alex.amended@example.com',
            'phone' => '07000000000',
        ])->assertRedirect(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'vehicle',
        ]));

        $quotation->refresh();
        $customer = $quotation->customer;
        $this->assertSame($customerId, $quotation->customer_id);
        $this->assertSame('Amended', $customer?->last_name);
        $this->assertSame('alex.amended@example.com', $customer?->email);
        $this->assertSame('Example', (string) simplexml_load_string((string) $attempt->refresh()->risk_xml)?->Person?->Surname);
        $this->assertSame($proposal, $quotation->latestVersion?->proposal_data);
        $this->assertTrue(Activity::query()->where('event', 'quote.customer_updated')->where('subject_id', $quotation->id)->exists());
        $this->assertSame(1, $customer?->quotations()->count());
    }

    public function test_the_results_page_shows_only_the_latest_rating_attempt(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Alex',
            'last_name' => 'Example',
            'email' => 'alex.example@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('source', 'agent')->firstOrFail();
        $version = $quotation->latestVersion;
        $earlier = MotorQuoteAttempt::query()->create([
            'quotation_id' => $quotation->id,
            'quote_version_id' => $version->id,
            'brand_id' => $allSport->id,
            'attempt_number' => 1,
            'status' => 'quoted',
        ]);
        $latest = MotorQuoteAttempt::query()->create([
            'quotation_id' => $quotation->id,
            'quote_version_id' => $version->id,
            'brand_id' => $allSport->id,
            'attempt_number' => 2,
            'status' => 'quoted',
        ]);
        $version->options()->create([
            'status' => QuoteStatus::Draft,
            'outcome' => InsurerOutcome::Quoted,
            'total' => '250.00',
            'currency' => 'GBP',
            'response_data' => ['attempt_id' => $earlier->id, 'insurer_name' => 'Earlier Insurer', 'diagnostic' => true],
        ]);
        $version->options()->create([
            'status' => QuoteStatus::Draft,
            'outcome' => InsurerOutcome::Quoted,
            'total' => '1083.28',
            'currency' => 'GBP',
            'response_data' => ['attempt_id' => $latest->id, 'insurer_name' => 'ABC Insurance', 'scheme' => 'ABCI', 'scheme_id' => '243', 'diagnostic' => true],
        ]);

        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'results',
        ]))->assertOk()
            ->assertSee('ABC Insurance')
            ->assertSee('1,083.28')
            ->assertDontSee('Earlier Insurer')
            ->assertDontSee('Audit &amp; diagnostics', false);

        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'driver',
        ]))->assertOk()
            ->assertSee('Main driver')
            ->assertSee('data-show-when-fields="additional_driver_choice"', false)
            ->assertDontSee('No additional driver is included.');
    }

    public function test_an_anonymised_occupation_document_keeps_the_open_gi_elements(): void
    {
        $xsd = resource_path('schemas/open-gi/HostedQuoteRiskMotor.xsd');
        $built = app(MotorRiskXml::class)->build([
            'inception_date' => '2026-12-01',
            'voluntary_excess' => '100',
            'date_of_birth' => '1978-02-21',
            'address_line_1' => '1 Example Street',
            'postcode' => 'TQ4 6BU',
            'overnight_postcode' => 'TQ4 6HA',
            'private_mileage' => '10000',
            'business_mileage' => '0',
            'licence_date' => '1997-09-13',
            'licence_held' => '29',
            'residency_period' => '48',
        ], 'Alex', 'Example', [
            'employment_status' => ['abi_code' => 'E', 'provider_code' => true],
            'occupation' => ['abi_code' => '225', 'provider_code' => true],
            'employer_business_type' => ['abi_code' => '510', 'provider_code' => true],
            'occupation_full_time' => ['abi_code' => 'N', 'provider_code' => true],
            'licence_unit' => ['vt_code' => 'Y', 'provider_code' => true],
            'residency_unit' => ['vt_code' => 'Y', 'provider_code' => true],
            'gender' => ['abi_code' => 'M', 'provider_code' => true],
        ]);

        $this->assertStringContainsString('<BusType abiCode="510"/>', $built['xml']);
        $this->assertStringContainsString('<FullPart abiCode="N"/>', $built['xml']);
        $this->assertStringContainsString('<LicHeld>29</LicHeld>', $built['xml']);
        $this->assertStringContainsString('<LicUnit>Y</LicUnit>', $built['xml']);
        $this->assertStringContainsString('<OvernightPostCode>TQ4 6HA</OvernightPostCode>', $built['xml']);
        $this->assertStringContainsString('<BusinessMileage>0</BusinessMileage>', $built['xml']);
        $this->assertStringNotContainsString('AggregatorShortCode', $built['xml']);
        $this->assertStringNotContainsString('abiCode="432"', $built['xml']);

        if (is_file($xsd)) {
            config(['integrations.providers.hosted_quotes.motor_xsd' => $xsd]);
            $validated = app(MotorRiskXml::class)->build([
                'inception_date' => '2026-12-01',
                'address_line_1' => '1 Example Street',
                'postcode' => 'TQ4 6BU',
                'overnight_postcode' => 'TQ4 6HA',
            ], 'Alex', 'Example');
            $this->assertTrue($validated['schema_valid'], implode(' ', $validated['schema_errors']));
        }
    }

    private function staff(string $role, Brand $brand): User
    {
        $user = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach(
            Role::query()->where('slug', $role)->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );

        return $user;
    }
}

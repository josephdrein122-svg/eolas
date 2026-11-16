<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Insurer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Commercial\BrandProductChannels;
use App\Support\PaymentTerms;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class QuoteDeskTest extends TestCase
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

    public function test_a_manager_can_change_terms_and_record_a_simulated_payment(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $jordan = User::query()->where('email', 'jordan.lee@eolas.test')->firstOrFail();
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();

        $this->actingAs($alex)->post(route('customers.store'), [
            'type' => 'organisation',
            'organisation_name' => 'North Quay Taxis Ltd',
            'email' => 'desk@northquay.example',
        ])->assertRedirect();

        $customer = Customer::query()->where('email', 'desk@northquay.example')->firstOrFail();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();
        $insurer = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();

        $this->actingAs($alex)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
            'expiry_date' => now()->addYear()->toDateString(),
            'insurer_id' => $insurer->id,
            'gross_premium' => '1240.00',
            'ipt' => '148.80',
            'fees' => '35.00',
            'risk_summary' => 'Demonstration taxi proposal.',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('customer_id', $customer->id)->firstOrFail();

        $this->actingAs($sam)->put(route('quotations.payment-terms', $quotation), [
            'deposit_percent' => 30,
            'instalment_count' => 10,
            'fee_percent' => 5,
            'extra_fee' => 0,
            'sales_script' => 'Agent script.',
            'direct_debit_script' => 'Direct debit script.',
        ])->assertForbidden();

        $this->actingAs($jordan)->put(route('quotations.payment-terms', $quotation), [
            'deposit_percent' => 25,
            'instalment_count' => 10,
            'fee_percent' => 10,
            'extra_fee' => 12.50,
            'sales_script' => 'Read the price and say this is a simulation.',
            'direct_debit_script' => 'Read the deposit and the monthly payments.',
        ])->assertRedirect();

        $this->actingAs($jordan)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'payment']))
            ->assertOk()
            ->assertSee('Simulated Worldpay')
            ->assertSee('Read the price and say this is a simulation.')
            ->assertSee('Read the deposit and the monthly payments.');

        $this->actingAs($jordan)->post(route('quotations.simulated-payment', $quotation), [
            'premium_key' => 'stored',
            'frequency' => 'monthly',
            'script_confirmed' => '1',
            'cardholder' => 'Jordan Lee',
            'card_last4' => '4242',
        ])->assertRedirect();

        $quotation->refresh();
        $payment = $quotation->latestVersion->proposal_data['simulated_payment'];
        $terms = PaymentTerms::forBrand($quotation->brand_id);

        $this->assertSame('worldpay_simulation', $payment['provider']);
        $this->assertSame('simulated_accepted', $payment['status']);
        $this->assertSame('monthly', $payment['frequency']);
        $this->assertSame('not_sent', $payment['open_gi']);
        $this->assertSame($terms->monthly((string) $quotation->latestVersion->total)['total'], $payment['payable']);
        $this->assertNotSame('confirmed', $quotation->payment_status?->value);
        $this->assertSame(0, InsurancePolicy::query()->count());
    }

    public function test_the_agent_desk_opens_one_section_and_keeps_the_decline_reason(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($alex)->post(route('customers.store'), [
            'type' => 'organisation',
            'organisation_name' => 'Harbour Rank Taxis Ltd',
            'email' => 'desk@harbourrank.example',
        ])->assertRedirect();

        $customer = Customer::query()->where('email', 'desk@harbourrank.example')->firstOrFail();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();
        $insurer = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();

        $this->actingAs($alex)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
            'expiry_date' => now()->addYear()->toDateString(),
            'insurer_id' => $insurer->id,
            'gross_premium' => '2334.08',
            'ipt' => '0',
            'fees' => '0',
            'risk_summary' => 'Stored taxi panel.',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('customer_id', $customer->id)->firstOrFail();
        Quotation::withoutGlobalScopes()->whereKey($quotation->id)->update(['source' => 'quote_buy']);
        $version = $quotation->latestVersion;
        $proposal = $version->proposal_data;
        $proposal['insurer_results'] = [
            ['insurer' => 'Markerstudy Hire', 'status' => 'quoted', 'premium' => '4533.67', 'extra' => []],
            ['insurer' => 'Eridge', 'status' => 'quoted', 'premium' => '2462.63', 'extra' => []],
            ['insurer' => 'SaT', 'status' => 'quoted', 'premium' => '2334.08', 'scheme' => 'SATN', 'voluntary_excess' => '0.00', 'policy_excess' => '325.00', 'extra' => []],
            ['insurer' => 'Trident', 'status' => 'filter decline', 'premium' => '0', 'extra' => ['StatusMessage' => 'Taxi badge and licence must have been held for 2+ years']],
        ];
        $version->proposal_data = $proposal;
        $version->save();
        $version->options()->delete();

        $this->actingAs($alex)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'answers']))
            ->assertOk()
            ->assertSee('data-desk-panel="vehicle"', false)
            ->assertDontSee('data-desk-panel="vehicle" hidden', false)
            ->assertSee('data-desk-panel="cover" hidden', false)
            ->assertSee('£2,334.08')
            ->assertSee('Filter decline')
            ->assertSee('Taxi badge and licence must have been held for 2+ years')
            ->assertSee('Policy XS')
            ->assertSee('£325.00')
            ->assertSee('SATN')
            ->assertSee('data-quote-wait', false)
            ->assertSee('Searching the insurer panel', false)
            ->assertSee('brand/motion/taxi.gif', false)
            ->assertSee('brand/motion/shield.gif', false)
            ->assertSee('brand/motion/profile.gif', false)
            ->assertSee('brand/motion/card.gif', false)
            ->assertSee('brand/motion/insurance.gif', false)
            ->assertSee('data-desk-confirm="vehicle"', false)
            ->assertSee('All correct')
            ->assertSee('Save and Re-Quote')
            ->assertSee('data-desk-save hidden disabled', false)
            ->assertDontSee('Save and re-rate');

        $this->actingAs($alex)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'answers', 'part' => 'cover']))
            ->assertOk()
            ->assertDontSee('data-desk-panel="cover" hidden', false)
            ->assertSee('data-desk-panel="vehicle" hidden', false);

        $this->actingAs($alex)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'quotation']))
            ->assertOk()
            ->assertSee('Quote results')
            ->assertSee('£2,462.63')
            ->assertSee('Filter decline');
    }

    public function test_an_agent_re_quote_stores_the_new_panel_and_its_cover_detail(): void
    {
        $quotation = $this->taxiQuotation('requote@example.com');
        $this->enableNvt();
        Http::fake([
            'https://nvt.test/NewBusinessQuote' => Http::response([
                'Content' => [
                    'AddOns' => [
                        ['AddOn' => ['Name' => 'Breakdown Cover', 'Code' => 'BDC', 'Included' => 'N', 'Premium' => '95.20']],
                    ],
                    'Quotes' => [
                        ['Quote' => ['Insurer' => 'Harbour', 'Premium' => '1111.00', 'Status' => 'complete', 'SchemeName' => 'Scheme A', 'VoluntaryExcess' => '250.00', 'PolicyExcess' => '400.00', 'PremiumLessIPT' => '1000.00', 'IPT' => '111.00']],
                    ],
                ],
            ]),
        ]);

        $this->actingAs(User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail())
            ->put(route('quotations.answers.update', $quotation), $this->taxiAnswers())
            ->assertRedirect()
            ->assertSessionHas('status', 'Answers saved. Missing underwriting information. The quotation is saved and no price has been calculated. The previous results are still shown. No payment was taken and nothing was sent to Open GI.');

        $quotation->refresh();
        $proposal = $quotation->latestVersion->proposal_data;

        $this->assertSame('SaT', $proposal['insurer_results'][0]['insurer']);
        $this->assertSame('2334.08', $proposal['insurer_results'][0]['premium']);
        $this->assertStringContainsString('Missing underwriting information', (string) ($proposal['rating_notice'] ?? ''));
        Http::assertNothingSent();

        $this->actingAs(User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail())
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'answers']))
            ->assertOk()
            ->assertSee('£2,334.08')
            ->assertDontSee('£1,111.00');
    }

    public function test_a_failed_re_quote_keeps_the_prices_already_stored(): void
    {
        $quotation = $this->taxiQuotation('failed-requote@example.com');
        $this->enableNvt();
        Http::fake([
            'https://nvt.test/NewBusinessQuote' => Http::response(['Message' => 'No'], 503),
        ]);

        $this->actingAs(User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail())
            ->put(route('quotations.answers.update', $quotation), $this->taxiAnswers())
            ->assertRedirect()
            ->assertSessionHas('status', 'Answers saved. Missing underwriting information. The quotation is saved and no price has been calculated. The previous results are still shown. No payment was taken and nothing was sent to Open GI.');

        $quotation->refresh();
        $results = $quotation->latestVersion->proposal_data['insurer_results'];

        $this->assertSame('SaT', $results[0]['insurer']);
        $this->assertSame('2334.08', $results[0]['premium']);
        $this->assertStringContainsString('Missing underwriting information', (string) $quotation->latestVersion->proposal_data['rating_notice']);
        Http::assertNothingSent();
    }

    private function enableNvt(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.quote_authorised' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.intermediary' => 'riviera-test',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.endpoints.uat.quote' => 'https://nvt.test/NewBusinessQuote',
        ]);
        app(BrandProductChannels::class)->store(
            Brand::query()->where('code', 'RIV')->firstOrFail(),
            Product::query()->where('code', 'taxi')->firstOrFail(),
            [
                'public_quote' => true,
                'internal_agent' => true,
                'rating_enabled' => true,
                'provider' => 'NVT',
                'branch' => 'Brighton',
                'scheme' => 'Taxi',
                'product_code' => 'TX',
                'insurer_panel' => 'NVT panel',
                'intermediary' => 'riviera-test',
                'credentials_reference' => 'nvt-uat',
                'distribution_channel' => 'both',
                'environment' => 'uat',
                'effective_from' => now()->subDay()->toDateString(),
                'effective_until' => now()->addYear()->toDateString(),
                'instructions' => 'Confirmed Taxi product TX.',
            ],
        );
    }

    private function taxiQuotation(string $email): Quotation
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($alex)->post(route('customers.store'), [
            'type' => 'organisation',
            'organisation_name' => 'Rank Taxis Ltd',
            'email' => $email,
        ])->assertRedirect();

        $customer = Customer::query()->where('email', $email)->firstOrFail();
        $product = Product::query()->where('code', 'taxi')->firstOrFail();
        $insurer = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();

        $this->actingAs($alex)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
            'expiry_date' => now()->addYear()->toDateString(),
            'insurer_id' => $insurer->id,
            'gross_premium' => '2334.08',
            'ipt' => '0',
            'fees' => '0',
            'risk_summary' => 'Stored taxi panel.',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('customer_id', $customer->id)->firstOrFail();
        Quotation::withoutGlobalScopes()->whereKey($quotation->id)->update(['source' => 'quote_buy']);
        $version = $quotation->latestVersion;
        $proposal = $version->proposal_data ?? [];
        $proposal['answers'] = [
            'vehicle' => [],
            'cover' => [],
            'about' => [],
            'licence' => [],
            'history' => [],
        ];
        $proposal['insurer_results'] = [
            ['insurer' => 'SaT', 'status' => 'quoted', 'premium' => '2334.08', 'scheme' => 'SATN', 'voluntary_excess' => '0.00', 'policy_excess' => '325.00', 'extra' => []],
        ];
        $proposal['rating_request_hash'] = 'stale';
        $version->proposal_data = $proposal;
        $version->save();

        return $quotation->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function taxiAnswers(): array
    {
        return [
            'part' => 'vehicle',
            'answers' => [
                'registration' => 'TX12 ABC',
                'make' => 'Ford',
                'model' => 'Galaxy',
                'year' => 2021,
                'engine_size' => 1997,
                'fuel' => 'Diesel',
                'transmission' => 'Manual',
                'estimated_value' => '12000',
                'seats' => 6,
                'imported' => 'no',
                'right_hand_drive' => 'yes',
                'abi_code' => '12345678',
                'cover_required' => 'comprehensive',
                'voluntary_excess' => '250',
                'kept_day' => 'depot',
                'owner' => 'company',
                'usage' => 'PH',
                'ncb_years' => 3,
                'ncb_protected' => 'no',
                'ncb_earned_on' => 'PC',
                'keeper' => 'proposer',
                'licensing_authority' => 'Brighton',
                'annual_mileage' => 30000,
                'kept_overnight' => 'drive',
                'inception_date' => now()->addWeek()->toDateString(),
                'title' => 'Mr',
                'first_name' => 'Alex',
                'last_name' => 'Example',
                'gender' => 'Male',
                'phone' => '01273000000',
                'email' => 'driver@example.com',
                'date_of_birth' => '1985-04-02',
                'postcode' => 'BN1 4GH',
                'address_line_1' => '18 Kingsway',
                'city' => 'Brighton',
                'marital_status' => 'single',
                'occupation' => 'TD',
                'occupation_code' => 'TX1',
                'employment_code' => '999',
                'legal_type' => '008',
                'resident_date' => '1990-01-01',
                'licence_date' => '2010-01-01',
                'licence_type' => 'F',
                'licence_number' => 'PATEL123456AB1CD',
                'qualifications' => 'no',
                'accidents' => 'no',
                'convictions' => 'no',
                'claims' => 'no',
                'medical_conditions' => 'no',
                'insurance_refused' => 'no',
                'insurance_cancelled' => 'no',
            ],
        ];
    }
}

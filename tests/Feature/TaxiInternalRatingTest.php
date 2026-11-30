<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Enums\QuoteWorkflowState;
use App\Models\Brand;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Commercial\BrandProductChannels;
use App\Services\Quotes\PublicQuoteJourney;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TaxiInternalRatingTest extends TestCase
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

    public function test_missing_answers_and_an_unauthorised_switch_never_reach_nvt(): void
    {
        $agent = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail());
        $quotation = $this->taxiQuote($agent, 'unauthorised@example.com');

        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.quote_authorised' => false,
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.endpoints.uat.quote' => 'https://nvt.test/NewBusinessQuote',
        ]);
        Http::fake();

        $this->actingAs($agent)->post(route('quotations.agent.rate', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', 'The quotation is missing answers required before NVT can be asked. No request was sent.');

        $this->assertSame(0, InsurerQuoteOption::query()->count());
        Http::assertNothingSent();

        $this->complete($agent, $quotation);

        $this->actingAs($agent)->post(route('quotations.agent.rate', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', 'The quotation is missing answers required before NVT can be asked. No request was sent.');

        $this->assertSame(0, InsurerQuoteOption::query()->count());
        $this->assertSame(1, $quotation->fresh()->versions()->count());
        Http::assertNothingSent();

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('Missing underwriting information')
            ->assertSee('no confirmed NVT code')
            ->assertSee('Quotation submission is not authorised')
            ->assertDontSee('Get Insurer Quotes')
            ->assertDontSee('Load labelled test results');

        $this->actingAs($agent)->post(route('quotations.agent.fixtures', $quotation))->assertNotFound();
    }

    public function test_an_authorised_taxi_quote_stores_every_insurer_on_that_version_only(): void
    {
        $agent = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail());
        $quotation = $this->taxiQuote($agent, 'panel@example.com');
        $this->complete($agent, $quotation);
        $this->authorise();
        Http::fake([
            'https://nvt.test/NewBusinessQuote' => Http::response([
                'Content' => ['Quotes' => [
                    ['Quote' => ['Insurer' => 'Harbour', 'Premium' => '1111.00', 'Status' => 'complete', 'SchemeName' => 'Scheme A', 'VoluntaryExcess' => '250.00', 'PolicyExcess' => '400.00', 'IPT' => '111.00', 'Reference' => 'H-1', 'ExpiryDate' => '2026-12-01']],
                    ['Quote' => ['Insurer' => 'North', 'Status' => 'decline', 'DeclineReason' => 'Vehicle use', 'DeclineCode' => 'D1']],
                    ['Quote' => ['Insurer' => 'South', 'Status' => 'refer', 'ReferralReason' => 'Licence check', 'Instructions' => 'Send the licence.']],
                    ['Quote' => ['Insurer' => 'West', 'Status' => 'decline']],
                ]],
            ]),
        ]);

        $this->actingAs($agent)->post(route('quotations.agent.rate', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', 'The quotation is missing answers required before NVT can be asked. No request was sent.');

        $quotation->refresh();
        $this->assertCount(0, $quotation->latestVersion->options);
        $this->assertSame(QuoteStatus::Draft, $quotation->status);
        Http::assertNothingSent();

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('Where the vehicle is kept during the day has no confirmed NVT code')
            ->assertSee('Registered owner has no confirmed NVT code')
            ->assertDontSee('Get Insurer Quotes')
            ->assertDontSee('Harbour');
    }

    public function test_technical_failures_stay_separate_from_an_insurer_decline(): void
    {
        $agent = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail());
        $failure = 'timeout';
        $timeout = $this->prepared($agent, 'timeout@example.com');
        $this->authorise();
        Http::fake(function () use (&$failure) {
            if ($failure === 'validation') {
                return Http::response(['Message' => 'Missing'], 422);
            }

            throw new ConnectionException($failure === 'timeout' ? 'cURL error 28: Operation timed out' : 'Connection refused');
        });

        $this->actingAs($agent)->post(route('quotations.agent.rate', $timeout))
            ->assertRedirect()
            ->assertSessionHas('status', 'The quotation is missing answers required before NVT can be asked. No request was sent.');

        $this->assertCount(0, $timeout->fresh()->latestVersion->options);
        Http::assertNothingSent();
    }

    public function test_a_fixture_cannot_be_bought_and_is_left_out_of_insurer_performance(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $manager = $this->staff('sales-manager', $brand);
        $quotation = $this->taxiQuote($agent, 'fixture@example.com');
        $quotation->latestVersion->options()->create([
            'status' => QuoteStatus::Quoted,
            'outcome' => InsurerOutcome::Quoted,
            'provider' => 'fixture',
            'result_source' => 'fixture',
            'gross_premium' => '9999.00',
            'total' => '9999.00',
            'currency' => 'GBP',
            'response_data' => ['customer_visible' => false, 'insurer_name' => 'Fixture Harbour'],
        ]);
        $quotation->latestVersion->options()->create([
            'status' => QuoteStatus::Declined,
            'outcome' => InsurerOutcome::Declined,
            'provider' => 'nvt',
            'result_source' => 'uat',
            'reason_text' => 'Use outside appetite',
            'currency' => 'GBP',
            'response_data' => ['customer_visible' => false, 'insurer_name' => 'North'],
        ]);
        $quotation->latestVersion->options()->create([
            'status' => QuoteStatus::Declined,
            'outcome' => InsurerOutcome::Declined,
            'provider' => 'nvt',
            'result_source' => 'production',
            'currency' => 'GBP',
            'response_data' => ['customer_visible' => false, 'insurer_name' => 'South'],
        ]);

        $proposal = $quotation->latestVersion->proposal_data;
        $proposal['demonstration'] = false;
        $proposal['selection'] = ['insurer' => 'Eridge FC Taxi', 'result_source' => 'fixture', 'premium' => '9999.00'];
        $quotation->latestVersion->proposal_data = $proposal;
        $quotation->latestVersion->save();

        $this->assertFalse(app(PublicQuoteJourney::class)->canBuy($quotation->fresh()));

        $this->actingAs($manager)->get(route('intelligence.index', ['section' => 'insurers']))
            ->assertOk()
            ->assertSee('Use outside appetite')
            ->assertSee('1 decline had no reason supplied by the insurer.')
            ->assertDontSee('£9,999.00')
            ->assertDontSee('Fixture Harbour');
    }

    public function test_private_car_and_home_are_not_sent_to_the_taxi_adapter(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $this->authorise();
        Http::fake();

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Pat',
            'last_name' => 'Driver',
            'email' => 'pat.driver@example.com',
        ])->assertRedirect();

        $car = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'pat.driver@example.com'))->firstOrFail();
        $this->actingAs($agent)->post(route('quotations.agent.rate', $car))->assertNotFound();
        Http::assertNothingSent();

        $home = $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'home')->firstOrFail()->id,
            'first_name' => 'Holly',
            'last_name' => 'House',
            'email' => 'holly.rating@example.com',
        ]);
        $home->assertRedirect();

        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'holly.rating@example.com'))->firstOrFail();

        $this->actingAs($agent)->post(route('quotations.agent.rate', $quotation))->assertNotFound();
        Http::assertNothingSent();

        $other = $this->staff('sales-agent', Brand::query()->where('code', 'G2I')->firstOrFail());
        $taxi = $this->taxiQuote($agent, 'isolated@example.com');

        $this->actingAs($other)->post(route('quotations.agent.rate', $taxi))->assertNotFound();
        Http::assertNothingSent();
    }

    private function prepared(User $agent, string $email): Quotation
    {
        $quotation = $this->taxiQuote($agent, $email);
        $this->complete($agent, $quotation);

        return $quotation->fresh();
    }

    public function test_a_stored_taxi_quotation_stays_selected_on_the_results_page(): void
    {
        $agent = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail());
        $quotation = $this->taxiQuote($agent, 'selected.taxi@example.com');
        $option = $quotation->latestVersion->options()->create([
            'status' => QuoteStatus::Draft,
            'outcome' => InsurerOutcome::Quoted,
            'provider' => 'nvt',
            'result_source' => 'uat',
            'total' => '900.00',
            'excess' => '250.00',
            'currency' => 'GBP',
            'external_reference' => 'TX-900',
            'response_data' => [
                'insurer_name' => 'Harbour Taxi',
                'pre_ipt_premium' => '800.00',
            ],
        ]);

        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), [
            'option' => $option->id,
        ])->assertRedirect(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'results',
        ]));

        $this->assertSame(QuoteWorkflowState::QuoteSelected, $quotation->fresh()->workflow_state);
        $this->assertSame($option->id, InsurerQuoteSelection::query()->where('quotation_id', $quotation->id)->whereNull('superseded_at')->firstOrFail()->insurer_quote_option_id);

        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'results',
        ]))->assertOk()
            ->assertSee('Harbour Taxi is selected at')
            ->assertSee('class="info-tip"', false)
            ->assertSee('>Selected<', false);
    }

    public function test_occupation_and_employment_offer_the_taxi_shortcut_before_the_full_list(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.endpoints.uat.enumeration' => 'https://nvt.test/getEnumerationAPI',
        ]);
        Http::fake([
            'https://nvt.test/getEnumerationAPI' => function ($request) {
                $items = match ($request['Type'] ?? '') {
                    'Occupation' => [
                        ['DE_SHOW' => 'Y', 'DE_SEQ' => 1, 'DE_CODE' => 'D34', 'DE_DESC' => 'Taxi Driver'],
                        ['DE_SHOW' => 'Y', 'DE_SEQ' => 2, 'DE_CODE' => '001', 'DE_DESC' => 'Abattoir Worker'],
                    ],
                    'Employer' => [
                        ['DE_SHOW' => 'Y', 'DE_SEQ' => 1, 'DE_CODE' => '703', 'DE_DESC' => 'Taxi Service'],
                        ['DE_SHOW' => 'Y', 'DE_SEQ' => 2, 'DE_CODE' => '188', 'DE_DESC' => 'Abattoir'],
                    ],
                    default => [
                        ['DE_SHOW' => 'Y', 'DE_SEQ' => 1, 'DE_CODE' => 'X', 'DE_DESC' => 'Example'],
                    ],
                };

                return Http::response(['ok' => true, 'enumerations' => $items]);
            },
        ]);

        $agent = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail());
        $quotation = $this->taxiQuote($agent, 'shortcut.taxi@example.com');

        $page = $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'about',
        ]));

        $page->assertOk()
            ->assertSee('data-code-shortcut-value="D34"', false)
            ->assertSee('data-code-shortcut-value="703"', false)
            ->assertSee('Taxi Driver')
            ->assertSee('Taxi Service')
            ->assertSee('Abattoir Worker')
            ->assertSee('value="preset"', false)
            ->assertSee('>Other<', false);
    }

    private function authorise(): void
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
            $this->taxiConfiguration(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function taxiConfiguration(): array
    {
        return [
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
        ];
    }

    private function taxiQuote(User $agent, string $email): Quotation
    {
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
            'first_name' => 'Robin',
            'last_name' => strstr($email, '@', true) ?: 'Caller',
            'email' => $email,
            'phone' => '01273'.str_pad((string) abs(crc32($email) % 1000000), 6, '0', STR_PAD_LEFT),
            'confirm_not_duplicate' => '1',
        ])->assertRedirect();

        return Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', $email))->firstOrFail();
    }

    private function complete(User $agent, Quotation $quotation): void
    {
        $sections = [
            'vehicle' => [
                'registration' => 'TX12 ABC',
                'make' => 'Ford',
                'model' => 'Galaxy',
                'year' => '2021',
                'engine_size' => '1997',
                'fuel' => 'Diesel',
                'transmission' => 'Manual',
                'estimated_value' => '12000',
                'seats' => '6',
                'imported' => 'no',
                'right_hand_drive' => 'yes',
                'abi_code' => '12345678',
            ],
            'cover' => [
                'cover_required' => 'comprehensive',
                'voluntary_excess' => '250',
                'kept_day' => 'depot',
                'owner' => 'company',
                'usage' => 'PH',
                'ncb_years' => '3',
                'ncb_protected' => 'no',
                'ncb_earned_on' => 'PC',
                'keeper' => 'proposer',
                'licensing_authority' => 'Brighton',
                'annual_mileage' => '30000',
                'kept_overnight' => 'drive',
                'inception_date' => now()->addWeek()->toDateString(),
            ],
            'about' => [
                'title' => 'Ms',
                'first_name' => 'Robin',
                'last_name' => 'Caller',
                'gender' => 'Female',
                'phone' => '01273000000',
                'email' => 'robin.caller@example.com',
                'date_of_birth' => '1984-04-12',
                'resident_date' => '1990-01-01',
                'occupation_code' => 'TX1',
                'employment_code' => '999',
                'legal_type' => '008',
                'postcode' => 'BN1 4GH',
                'address_line_1' => '18 Kingsway',
                'city' => 'Brighton',
                'marital_status' => 'single',
                'occupation' => 'TD',
            ],
            'licence' => [
                'licence_date' => '2010-01-01',
                'licence_type' => 'F',
                'licence_number' => 'PATEL123456AB1CD',
                'qualifications' => 'no',
            ],
            'history' => [
                'accidents' => 'no',
                'convictions' => 'no',
                'claims' => 'no',
                'medical_conditions' => 'no',
                'insurance_refused' => 'no',
                'insurance_cancelled' => 'no',
            ],
        ];

        foreach ($sections as $section => $risk) {
            $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
                'section' => $section,
                'intent' => 'save',
                'risk' => $risk,
            ])->assertRedirect();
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

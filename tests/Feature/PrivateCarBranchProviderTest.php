<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Integrations\HostedQuotes\HostedQuotesTransport;
use App\Models\Brand;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Motor\MotorListOptions;
use App\Services\Motor\PrivateCarProvider;
use App\Services\Motor\PrivateCarPublicDefinition;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PrivateCarBranchProviderTest extends TestCase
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

        $this->app->instance(HostedQuotesTransport::class, new class implements HostedQuotesTransport
        {
            public function call(string $operation, array $parameters): string
            {
                throw new \RuntimeException('Open GI was called.');
            }
        });

        config([
            'integrations.private_car.brands.HBR.rating_provider' => 'open_gi',
            'integrations.private_car.brands.HBR.vehicle_provider' => 'open_gi',
            'integrations.private_car.brands.HBR.rating_enabled' => true,
            'integrations.private_car.brands.G2I.rating_provider' => 'nvt',
            'integrations.private_car.brands.G2I.vehicle_provider' => 'nvt',
            'integrations.private_car.brands.G2I.rating_enabled' => false,
        ]);

        Http::preventStrayRequests();
    }

    public function test_each_brand_keeps_its_own_private_car_provider(): void
    {
        $provider = app(PrivateCarProvider::class);
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $g2i = Brand::query()->where('code', 'G2I')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();

        $this->assertSame('open_gi', $provider->rating($allSport));
        $this->assertSame('open_gi', $provider->vehicle($allSport));
        $this->assertTrue($provider->ratingEnabled($allSport));
        $this->assertSame('nvt', $provider->rating($g2i));
        $this->assertSame('nvt', $provider->vehicle($g2i));
        $this->assertFalse($provider->ratingEnabled($g2i));
        $this->assertSame('unconfigured', $provider->rating($riviera));
        $this->assertFalse($provider->ratingEnabled($riviera));
    }

    public function test_g2i_get_quote_keeps_the_risk_and_does_not_contact_an_insurer(): void
    {
        $brand = Brand::query()->where('code', 'G2I')->firstOrFail();
        $agent = $this->staff($brand);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => 'g2i.driver@example.com',
        ])->assertRedirect();

        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'g2i.driver@example.com'))->firstOrFail();

        $this->actingAs($agent)->post(route('quotations.agent.motor-quote', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', 'NVT Private Car rating is not available for this branch. The saved quotation is kept. No insurer was contacted.');

        Http::assertNothingSent();
        $this->assertSame([], $quotation->fresh()->latestVersion?->options?->all() ?? []);

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('NVT rating is not available for this branch yet')
            ->assertDontSee('Get insurer quotes');
    }

    public function test_all_sport_review_uses_open_gi_and_does_not_send_a_quote(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff($brand);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => 'allsport.driver@example.com',
        ])->assertRedirect();

        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'allsport.driver@example.com'))->firstOrFail();

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'review']))
            ->assertOk()
            ->assertSee('Open GI')
            ->assertDontSee('NVT rating is not available for this branch yet');

        Http::assertNothingSent();
    }

    public function test_live_and_uat_private_car_panels_are_configured_separately(): void
    {
        $settings = app(HostedQuotesSettings::class);

        config([
            'integrations.providers.hosted_quotes.accounts.riviera_group.select_list' => '',
            'integrations.providers.hosted_quotes.accounts.riviera_group.select_lists.uat' => '',
            'integrations.providers.hosted_quotes.accounts.riviera_group.select_lists.live' => '1',
        ]);

        $this->assertSame('', $settings->privateCarSelectListFor('uat'));
        $this->assertSame('1', $settings->privateCarSelectListFor('live'));
    }

    public function test_the_historical_live_response_is_shown_without_the_placeholder_premium(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff($brand);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => 'historical.driver@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'historical.driver@example.com'))->firstOrFail();
        $version = $quotation->latestVersion;
        $this->assertNotNull($version);

        $version->options()->create([
            'status' => QuoteStatus::Quoted,
            'outcome' => InsurerOutcome::Quoted,
            'provider' => 'open_gi',
            'result_source' => 'historical',
            'gross_premium' => '1158.60',
            'ipt' => '124.14',
            'total' => '1158.60',
            'excess' => '450.00',
            'voluntary_excess' => '100.00',
            'currency' => 'GBP',
            'external_reference' => 'RIV-CBD33DJ30',
            'response_data' => ['insurer_name' => 'ABC Insurance', 'scheme' => 'ABCI', 'scheme_id' => '243', 'pre_ipt_premium' => '1034.46'],
        ]);
        $version->options()->create([
            'status' => QuoteStatus::Quoted,
            'outcome' => InsurerOutcome::Unavailable,
            'provider' => 'open_gi',
            'result_source' => 'historical',
            'reason_text' => 'The returned premium is a placeholder and is not offered as a quotation.',
            'currency' => 'GBP',
            'response_data' => ['insurer_name' => 'ERS Special Risk', 'scheme' => 'ERSS'],
        ]);

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']))
            ->assertOk()
            ->assertSee('£1,158.60')
            ->assertSee('£124.14')
            ->assertSee('£1,034.46')
            ->assertSee('£450.00')
            ->assertSee('ABCI / 243')
            ->assertSee('ABC Insurance')
            ->assertSee('The returned premium is a placeholder and is not offered as a quotation.')
            ->assertDontSee('£9,999.00');
    }

    public function test_g2i_public_questions_use_retrieved_nvt_values(): void
    {
        $g2i = Brand::query()->where('code', 'G2I')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $g2iLabels = $this->questionLabels($g2i);
        $allSportLabels = $this->questionLabels($allSport);

        $this->assertContains('Househusband/Housewife', $g2iLabels['options']);
        $this->assertContains('Chef', $g2iLabels['options']);
        $this->assertContains('Proposer/Policyholder', $g2iLabels['options']);
        $this->assertFalse(collect($g2iLabels['help'])->contains(fn (string $help): bool => str_contains($help, 'No Enums Found')));
        $this->assertContains('Licence held from', $g2iLabels['labels']);
        $this->assertNotContains('Licence held for', $g2iLabels['labels']);
        $this->assertContains('Have you lived in the UK since birth?', $g2iLabels['labels']);
        $this->assertContains('Gender', $g2iLabels['labels']);

        $this->assertContains('Licence held from', $allSportLabels['labels']);
        $this->assertNotContains('Licence held for', $allSportLabels['labels']);
        $this->assertContains('Have you lived in the UK since birth?', $allSportLabels['labels']);
        $this->assertNotContains('UK residency period', $allSportLabels['labels']);
        $this->assertContains('Overnight postcode', $allSportLabels['labels']);
        $this->assertContains('Vehicles in the household', $allSportLabels['labels']);
        $this->assertContains('Protect the no-claims bonus?', $allSportLabels['labels']);
        $this->assertContains('Gender', $allSportLabels['labels']);
        $this->assertContains('Licence country', $allSportLabels['labels']);
        $this->assertContains('No-claims bonus type', $allSportLabels['labels']);
        $this->assertContains('Who fitted the alarm?', $allSportLabels['labels']);
        $this->assertTrue(collect($allSportLabels['help'])->contains(fn (string $help): bool => str_contains($help, 'This choice is not available until the insurer list is configured.')));

        $this->get(route('quote.g2i.private-car'))
            ->assertOk()
            ->assertSee('Search the registration, then confirm the vehicle.')
            ->assertDontSee('retrieved NVT lists')
            ->assertSee('value="4"', false)
            ->assertSee('Driveway')
            ->assertSee('Proposer/Policyholder')
            ->assertDontSee('No Enums Found')
            ->assertSee('Overnight postcode')
            ->assertDontSee('value="CivP"', false);

        $allSportAgent = $this->staff($allSport);
        $this->actingAs($allSportAgent)->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('quote.all-sport.private-car'), false)
            ->assertDontSee(route('quote.riviera.private-car'), false);
        $this->actingAs($allSportAgent)->get(route('quote.g2i.private-car'))
            ->assertOk()
            ->assertDontSee('retrieved NVT lists')
            ->assertSee('/quote/got-2-insure/private-car/vehicle-lookup', false)
            ->assertSee('Search the registration, then confirm the vehicle.');
        $g2iAgent = $this->staff($g2i);
        $this->actingAs($g2iAgent)->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('quote.g2i.private-car'), false)
            ->assertDontSee(route('quote.all-sport.private-car'), false);
        $this->actingAs($g2iAgent)->get(route('quote.all-sport.private-car'))
            ->assertOk()
            ->assertSee('Search the registration, then confirm the vehicle.')
            ->assertSee('/quote/all-sport/private-car/vehicle-lookup', false)
            ->assertDontSee('retrieved NVT lists');

        $this->get(route('quote.all-sport.private-car'))
            ->assertOk()
            ->assertSee('Search the registration, then confirm the vehicle.')
            ->assertSee('Overnight postcode')
            ->assertSee('data-vehicle-card hidden', false)
            ->assertDontSee('retrieved NVT lists')
            ->assertDontSee('>Gender<', false);

        $agent = $this->staff($g2i);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => 'g2i.questions@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'g2i.questions@example.com'))->firstOrFail();

        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $allSportAgent = $this->staff($allSport);
        $this->actingAs($allSportAgent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Alex',
            'last_name' => 'Driver',
            'email' => 'allsport.licence@example.com',
        ])->assertRedirect();
        $allSportQuotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'allsport.licence@example.com'))->firstOrFail();
        $this->actingAs($allSportAgent)->get(route('quotations.show', ['quotation' => $allSportQuotation, 'section' => 'driver']))
            ->assertOk()
            ->assertSee('Licence held from')
            ->assertDontSee('Licence held for')
            ->assertDontSee('Licence duration unit');

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'driver']))
            ->assertOk()
            ->assertSee('Househusband/Housewife')
            ->assertSee('Chef')
            ->assertDontSee('No Enums Found')
            ->assertSee('Licence held for')
            ->assertSee('>Gender<', false)
            ->assertDontSee('Get insurer quotes');
    }

    /**
     * @return array{labels: list<string>, options: list<string>, help: list<string>}
     */
    private function questionLabels(Brand $brand): array
    {
        $definition = app(MotorListOptions::class)->definition(
            $brand,
            app(PrivateCarPublicDefinition::class)->definition($brand),
        );
        $labels = [];
        $options = [];
        $help = [];

        foreach ($definition['steps'] as $step) {
            foreach ($step['fields'] ?? [] as $field) {
                if (is_string($field['label'] ?? null)) {
                    $labels[] = $field['label'];
                }

                foreach ($field['options'] ?? [] as $option) {
                    if (is_string($option)) {
                        $options[] = $option;
                    }
                }

                if (is_string($field['help'] ?? null) && $field['help'] !== '') {
                    $help[] = $field['help'];
                }
            }
        }

        return ['labels' => $labels, 'options' => $options, 'help' => $help];
    }

    private function staff(Brand $brand): User
    {
        $user = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach(
            Role::query()->where('slug', 'sales-agent')->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );

        return $user;
    }
}

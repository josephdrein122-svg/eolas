<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Models\Brand;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Quotes\AggregatorTaxiQuestions;
use App\Support\BrokerReference;
use App\Support\NavigationVisibility;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AggregatorIntakeTest extends TestCase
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

    public function test_an_aggregator_quote_can_be_found_and_compared_without_calling_an_insurer(): void
    {
        Http::fake();
        $agent = $this->staff('sales-agent', Brand::query()->where('code', 'HBR')->firstOrFail());
        $questions = app(AggregatorTaxiQuestions::class);
        $answers = $questions->defaults();

        $this->assertMatchesRegularExpression('/^CTM-[A-F0-9]{6}$/', $answers['aggregator_reference']);
        $this->assertNotSame($answers['aggregator_reference'], $questions->reference());

        $this->actingAs($agent)->get(route('quotations.aggregator'))
            ->assertOk()
            ->assertSee('Joe')
            ->assertSee('TQ4 6HA')
            ->assertSee('1989-05-09')
            ->assertSee('CTM-')
            ->assertDontSee('Taxi is not switched on');

        $this->actingAs($agent)->post(route('quotations.aggregator.store'), ['answers' => $answers])
            ->assertRedirect();

        $quotation = Quotation::query()->where('source_website', 'Compare the Market')->firstOrFail();
        $aggregator = $quotation->latestVersion?->proposal_data['aggregator'] ?? [];

        $this->assertSame('agent', $quotation->source);
        $this->assertSame('aggregator', $quotation->sales_channel);
        $this->assertSame($answers['aggregator_reference'], $aggregator['reference'] ?? null);
        $this->assertTrue($aggregator['simulated'] ?? false);
        $this->assertSame('Joe', $quotation->latestVersion?->proposal_data['answers']['about']['first_name'] ?? null);
        Http::assertNothingSent();

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Aggregator prices')
            ->assertSee('settings-kv is-three', false)
            ->assertSee('Best online price')
            ->assertSee('More about these prices')
            ->assertSee('£1,160.00')
            ->assertSee('Eridge')
            ->assertSee('No insurer was contacted');

        $quotation->latestVersion->options()->create([
            'status' => 'quoted',
            'outcome' => InsurerOutcome::Quoted,
            'provider' => 'panel',
            'result_source' => 'uat',
            'gross_premium' => '900.00',
            'total' => '900.00',
            'currency' => 'GBP',
            'response_data' => ['insurer_name' => 'Eridge'],
        ]);
        $quotation->latestVersion->options()->create([
            'status' => 'quoted',
            'outcome' => InsurerOutcome::Quoted,
            'provider' => 'panel',
            'result_source' => 'uat',
            'gross_premium' => '1300.00',
            'total' => '1300.00',
            'currency' => 'GBP',
            'response_data' => ['insurer_name' => 'Highway'],
        ]);

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('premium-delta is-lower', false)
            ->assertSee('£260.00 lower')
            ->assertSee('premium-delta is-higher', false)
            ->assertSee('£140.00 higher');

        $this->actingAs($agent)->get(route('quotations.index', ['q' => 'Joe Drein']))->assertOk()->assertSee($quotation->reference);
        $this->actingAs($agent)->get(route('quotations.index', ['q' => 'TQ46HA']))->assertOk()->assertSee($quotation->reference);
        $this->actingAs($agent)->get(route('quotations.index', ['q' => $answers['aggregator_reference']]))->assertOk()->assertSee($quotation->reference);
        $this->actingAs($agent)->get(route('quotations.index', ['quoted_on' => now()->toDateString()]))->assertOk()->assertSee($quotation->reference);

        $quotation->provider_broker_reference = 'DRJX001TX01';
        $quotation->save();

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('data-copy="DRJX001"', false);

        $this->assertSame('DRJX001', BrokerReference::stem('DRJX001TX01'));

        $quotation->forceFill(['created_at' => now()->subDay()])->save();
        $later = $quotation->replicate();
        $later->reference = 'QTE-HBR-LATER';
        $later->created_at = now();
        $later->save();

        $dashboard = $this->actingAs($agent)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Received')
            ->assertSee('Recent policies')
            ->assertSee('Recent quotations')
            ->assertSee('Upcoming renewals')
            ->assertDontSee('Callbacks')
            ->assertDontSee('No outstanding referrals');
        $html = $dashboard->getContent();
        $this->assertLessThan(strpos((string) $html, $later->reference), strpos((string) $html, $quotation->reference));
    }

    public function test_policies_stay_hidden_until_a_super_administrator_shows_them(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($alex)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('title="Policies"', false);

        $this->actingAs($alex)->get(route('settings.index'))
            ->assertOk()
            ->assertSee('Visible sections')
            ->assertDontSee('value="policies.index" checked', false);

        $shown = array_column(app(NavigationVisibility::class)->choices(), 'route');

        $this->actingAs($alex)->put(route('settings.navigation'), ['shown' => $shown])
            ->assertRedirect(route('settings.index'));

        $this->actingAs($alex)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('title="Policies"', false);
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

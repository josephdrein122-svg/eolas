<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Models\Brand;
use App\Models\BrandSetting;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\MotorQuoteAttempt;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Quotes\BrokerCallScript;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrokerCallScriptTest extends TestCase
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

    public function test_a_brokerage_can_replace_the_customer_script_and_an_agent_cannot(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $brand);
        $agent = $this->staff('sales-agent', $brand);
        $quotation = $this->quotation($agent, 'taxi');

        $this->actingAs($agent)->put(route('settings.call-scripts'), [
            'scripts' => ['customer' => 'An agent must not change this.'],
        ])->assertForbidden();

        $this->actingAs($manager)->put(route('settings.call-scripts'), [
            'scripts' => ['customer' => 'Read this line before the customer details.'],
        ])->assertRedirect(route('settings.index'));

        $stored = BrandSetting::query()->where('brand_id', $brand->id)->where('key', BrokerCallScript::SETTING)->first();
        $this->assertSame('Read this line before the customer details.', $stored?->value['customer'] ?? null);

        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'customer',
        ]))->assertOk()
            ->assertSee('Read this line before the customer details.')
            ->assertDontSee('Before we proceed to purchase, we are required by your insurers')
            ->assertSee('Have you completed the DPA check?')
            ->assertSee('Joe Drein')
            ->assertSee('value="script"', false)
            ->assertSee('authorised and regulated by the Financial Conduct Authority');

        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'history',
        ]))->assertOk()
            ->assertSee('Thinking back over the last 5 years, have you had any car accidents');

        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'cover',
        ]))->assertOk()
            ->assertSee('Do you have any no claims bonus?');
    }

    public function test_selecting_an_insurer_opens_the_premium_script_with_the_quotation_values(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $brand);
        $agent = $this->staff('sales-agent', $brand);
        [$quotation, $option] = $this->quoted($agent, $brand);
        $option->update(['exclusions' => ['No cover while the vehicle is hired out.']]);
        InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'taxi',
            'name' => 'Eridge',
            'insurer_label' => 'Eridge',
            'scheme_label' => 'EFCN',
            'benefits' => 'Windscreen cover is included.',
            'details' => [
                'appetite' => [
                    ['label' => 'Exclusions / extra information', 'value' => 'This appetite note is not the quoted exclusion.'],
                ],
            ],
            'source_key' => 'test:eridge:efcn',
            'status' => 'active',
        ]);

        $this->actingAs($manager)->put(route('settings.call-scripts'), [
            'scripts' => [
                'premium' => 'Policy excess is {{excess}}. Leave {{unknown_token}} visible.',
                'consent' => 'Read the data consent before the price.',
                'credit' => 'This search is a soft search.',
            ],
        ])->assertRedirect();

        $this->actingAs($agent)->followingRedirects()
            ->post(route('quotations.select-quote', $quotation), ['option' => $option->id])
            ->assertOk()
            ->assertSee('Delivered Premium')
            ->assertSee('Send to Broker')
            ->assertSee('Policy excess is £400.00. Leave {{unknown_token}} visible.')
            ->assertSee('Here is the price')
            ->assertSee('No cover while the vehicle is hired out.')
            ->assertSee('Windscreen cover is included.')
            ->assertDontSee('This appetite note is not the quoted exclusion.')
            ->assertDontSee('install the Wedge device')
            ->assertSee('data-open', false);

        $this->assertSame(1, InsurerQuoteSelection::query()->where('quotation_id', $quotation->id)->whereNull('superseded_at')->count());

        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'review',
        ]))->assertOk()
            ->assertSee('Read the data consent before the price.')
            ->assertSee('This search is a soft search.');
    }

    private function quotation(User $agent, string $product): Quotation
    {
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', $product)->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => 'joe.drein@example.com',
        ])->assertRedirect();

        return Quotation::query()->where('source', 'agent')->latest('created_at')->firstOrFail();
    }

    /**
     * @return array{0: Quotation, 1: InsurerQuoteOption}
     */
    private function quoted(User $agent, Brand $brand): array
    {
        $quotation = $this->quotation($agent, 'taxi');
        $attempt = MotorQuoteAttempt::query()->create([
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion->id,
            'brand_id' => $brand->id,
            'attempt_number' => 1,
            'status' => 'quoted',
            'risk_xml' => '<Risk><Person><Surname>Drein</Surname></Person></Risk>',
        ]);
        $option = $quotation->latestVersion->options()->create([
            'status' => QuoteStatus::Draft,
            'outcome' => InsurerOutcome::Quoted,
            'total' => '1136.16',
            'ipt' => '121.73',
            'excess' => '400.00',
            'currency' => 'GBP',
            'response_data' => [
                'attempt_id' => $attempt->id,
                'insurer_name' => 'Eridge',
                'scheme' => 'EFCN',
            ],
        ]);

        return [$quotation, $option];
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

<?php

namespace Tests\Feature;

use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Models\Brand;
use App\Models\BrokerSchemeAudit;
use App\Models\Customer;
use App\Models\HostedQuoteScheme;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteOption;
use App\Models\Product;
use App\Models\ProviderScheme;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PricingStudioCatalogueTest extends TestCase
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

    public function test_riviera_taxi_schemes_come_from_stored_nvt_responses_and_stay_on_that_brand(): void
    {
        Http::fake();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $got2 = Brand::query()->where('code', 'G2I')->firstOrFail();
        $manager = $this->staff('product-manager', $riviera, 'Priya Price');
        $agent = $this->staff('sales-agent', $riviera);
        $option = $this->option($riviera, 'taxi', 'nvt', '900.00', [
            'insurer_name' => 'Eridge',
            'scheme' => 'EFCN',
        ]);
        $this->option($riviera, 'taxi', 'nvt', null, [
            'insurer_name' => 'Eridge',
            'scheme' => 'EFCN',
        ]);
        $this->option($riviera, 'taxi', 'nvt', null, ['insurer_name' => 'NVT']);
        $this->option($got2, 'private_car', 'nvt', '400.00', [
            'insurer_name' => 'Markerstudy',
            'scheme' => 'MHRN',
        ]);

        $this->actingAs($agent)->get(route('pricing.index'))->assertForbidden();
        $this->actingAs($agent)->post(route('pricing.sync'))->assertForbidden();

        $this->actingAs($manager)->post(route('pricing.sync'))
            ->assertRedirect(route('pricing.index', ['section' => 'schemes']));

        Http::assertNothingSent();
        $scheme = ProviderScheme::query()->where('brand_id', $riviera->id)->where('scheme_code', 'EFCN')->firstOrFail();
        $this->assertSame('nvt', $scheme->provider);
        $this->assertSame('taxi', $scheme->product_code);
        $this->assertSame('Eridge', $scheme->insurer_name);
        $this->assertSame('discovered', $scheme->discovery_status);
        $this->assertFalse($scheme->exhaustive);
        $this->assertSame(2, $scheme->seen_count);
        $this->assertSame('900.00', $option->fresh()->total);
        $this->assertSame(0, ProviderScheme::withoutGlobalScopes()->where('brand_id', $riviera->id)->where('scheme_code', 'MHRN')->count());
        $this->assertSame(0, ProviderScheme::withoutGlobalScopes()->where('insurer_name', 'NVT')->count());

        $option->delete();
        $this->actingAs($manager)->post(route('pricing.sync'))->assertRedirect();

        $this->assertNotNull(ProviderScheme::query()->whereKey($scheme->id)->first());
        $this->actingAs($agent)->get(route('pricing.schemes.form', $scheme))->assertForbidden();
        $this->actingAs($manager)->get(route('pricing.index'))
            ->assertOk()
            ->assertSee('No insurer or scheme directory operation is configured')
            ->assertSee('Active adjustments')
            ->assertSee('EFCN')
            ->assertSee('Sync insurers')
            ->assertDontSee('The largest amount this adjustment may change the customer price.')
            ->assertDontSee('MHRN');
        $this->actingAs($manager)->get(route('pricing.schemes.form', $scheme))
            ->assertOk()
            ->assertSee('Maximum adjustment')
            ->assertSee('The largest amount this adjustment may change the customer price.');
    }

    public function test_all_sport_keeps_open_gi_schemes_and_direct_underwriters_separate_from_other_brands(): void
    {
        Http::fake();
        $harbour = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $got2 = Brand::query()->where('code', 'G2I')->firstOrFail();
        $manager = $this->staff('product-manager', $harbour);
        config(['integrations.private_car.brands.HBR.rating_provider' => 'open_gi']);
        $settings = app(HostedQuotesSettings::class);
        HostedQuoteScheme::query()->create([
            'brand_id' => $settings->storageBrand($harbour)->id,
            'environment' => 'uat',
            'ogi_product' => 'Motor',
            'country' => 'UK',
            'requestor_fingerprint' => $settings->fingerprint($harbour),
            'scheme_reference' => 'ABCI243',
            'description' => 'ABC Insurance scheme',
            'status' => 'active',
            'last_verified_at' => now(),
        ]);
        InsurerMatrixEntry::query()->create([
            'brand_id' => $harbour->id,
            'product_code' => 'private_car',
            'name' => 'ERS direct',
            'insurer_label' => 'ERS',
            'scheme_label' => 'IHP',
            'email_code' => 'ERS',
            'source_key' => 'hbr:private_car:ers',
            'status' => 'active',
        ]);

        $this->actingAs($manager)->post(route('pricing.sync'))->assertRedirect();
        $this->actingAs($this->staff('product-manager', $riviera))->post(route('pricing.sync'))->assertRedirect();
        $this->actingAs($this->staff('product-manager', $got2))->post(route('pricing.sync'))->assertRedirect();

        Http::assertNothingSent();
        $openGi = ProviderScheme::withoutGlobalScopes()->where('brand_id', $harbour->id)->where('scheme_code', 'ABCI243')->firstOrFail();
        $this->assertSame('open_gi', $openGi->provider);
        $this->assertSame('verified', $openGi->discovery_status);
        $this->assertSame('Stored Open GI scheme list', $openGi->source_label);
        $direct = ProviderScheme::withoutGlobalScopes()->where('brand_id', $harbour->id)->where('provider', 'direct')->where('metadata->source_key', 'hbr:private_car:ers')->firstOrFail();
        $this->assertSame('Direct underwriter matrix', $direct->source_label);
        $this->assertSame(0, ProviderScheme::withoutGlobalScopes()->where('brand_id', $riviera->id)->where('scheme_code', 'ABCI243')->count());
        $this->assertSame(0, ProviderScheme::withoutGlobalScopes()->where('brand_id', $got2->id)->where('provider', 'direct')->count());
    }

    public function test_a_manager_records_a_percentage_discount_or_a_fixed_increase_without_changing_the_premium(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('product-manager', $riviera, 'Priya Price');
        $agent = $this->staff('sales-agent', $riviera);
        $option = $this->option($riviera, 'taxi', 'nvt', '900.00', [
            'insurer_name' => 'Eridge',
            'scheme' => 'EFCN',
        ]);
        $this->actingAs($manager)->post(route('pricing.sync'))->assertRedirect();
        $scheme = ProviderScheme::query()->where('scheme_code', 'EFCN')->firstOrFail();

        $this->actingAs($agent)->put(route('pricing.schemes.update', $scheme), $this->control('discount', 'percent', '10'))->assertForbidden();
        $this->actingAs($manager)->from(route('pricing.index'))
            ->put(route('pricing.schemes.update', $scheme), $this->control('discount', 'percent', '150'))
            ->assertSessionHasErrors('adjustment_value');

        $this->actingAs($manager)->put(route('pricing.schemes.update', $scheme), $this->control('discount', 'percent', '10.00'))
            ->assertRedirect(route('pricing.index', ['section' => 'schemes']));
        $this->actingAs($manager)->put(route('pricing.schemes.update', $scheme), $this->control('increase', 'amount', '25.50'))
            ->assertRedirect();

        $control = $scheme->control()->firstOrFail();
        $this->assertSame('increase', $control->adjustment_direction);
        $this->assertSame('amount', $control->adjustment_basis);
        $this->assertSame('25.50', $control->adjustment_value);
        $this->assertSame('900.00', $option->fresh()->total);
        $audits = BrokerSchemeAudit::query()->where('provider_scheme_id', $scheme->id)->where('action', 'updated')->get();
        $this->assertCount(2, $audits);
        $this->assertTrue($audits->every(fn (BrokerSchemeAudit $audit): bool => $audit->user_id === $manager->id));
        $audits = $audits->sortBy('created_at')->values();
        $this->assertSame('none', $audits->first()->before['adjustment_direction']);
        $this->assertSame('discount', $audits->first()->after['adjustment_direction']);
        $this->assertSame('increase', $audits->last()->after['adjustment_direction']);
        $this->assertSame('25.50', $audits->last()->after['adjustment_value']);

        $this->actingAs($this->staff('product-manager', Brand::query()->where('code', 'G2I')->firstOrFail()))
            ->put(route('pricing.schemes.update', $scheme), $this->control('discount', 'amount', '5'))
            ->assertNotFound();
        $this->assertSame('25.50', $control->fresh()->adjustment_value);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function option(Brand $brand, string $product, string $provider, ?string $total, array $response): InsurerQuoteOption
    {
        $suffix = strtoupper(substr(sha1($brand->code.$product.uniqid('', true)), 0, 8));
        $customer = Customer::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-CAT-'.$suffix,
            'status' => 'active',
            'display_name' => 'Catalogue Customer',
        ]);
        $quotation = Quotation::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'customer_id' => $customer->id,
            'product_id' => Product::query()->where('code', $product)->firstOrFail()->id,
            'reference' => 'QTE-CAT-'.$suffix,
            'status' => 'draft',
            'source' => 'agent',
            'inception_date' => '2026-12-01',
            'currency' => 'GBP',
        ]);
        $version = $quotation->versions()->create([
            'version_number' => 1,
            'status' => 'draft',
            'proposal_data' => [],
        ]);

        return $version->options()->create([
            'status' => 'quoted',
            'outcome' => 'quoted',
            'provider' => $provider,
            'result_source' => 'uat',
            'total' => $total,
            'currency' => 'GBP',
            'response_data' => $response,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function control(string $direction, string $basis, string $value): array
    {
        return [
            'active' => '1',
            'new_business' => '1',
            'renewals' => '1',
            'agent_available' => '1',
            'customer_available' => '1',
            'referral_only' => '0',
            'discovery_status' => 'discovered',
            'adjustment_direction' => $direction,
            'adjustment_basis' => $basis,
            'adjustment_value' => $value,
            'notes' => 'Authorised brokerage adjustment',
        ];
    }

    private function staff(string $role, Brand $brand, string $name = 'Test Manager'): User
    {
        $user = User::factory()->create([
            'name' => $name,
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

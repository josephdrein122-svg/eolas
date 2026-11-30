<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\BrandSetting;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrandDeskTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
        ]);
    }

    public function test_brands_and_settings_use_the_directory_layout_and_a_brand_can_be_saved(): void
    {
        $admin = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();

        $this->actingAs($admin)->get(route('brands.index'))
            ->assertOk()
            ->assertSee('Brands and the legal entity they belong to.')
            ->assertSee('Riviera Insurance')
            ->assertSee('Save brand changes');

        $this->actingAs($admin)->put(route('brands.update', $brand), [
            'name' => 'Riviera Insurance',
            'legal_entity' => $brand->legalEntity->name,
            'code' => 'RIV',
            'fca_number' => '812450',
            'phone' => '01803 550 900',
            'email' => 'enquiries@rivierainsurance.test',
            'address' => 'Riviera House, Torquay',
            'logo_path' => $brand->logo_path,
            'sidebar_colour_enabled' => '1',
            'sidebar_colour' => '#112244',
            'quote_button_colour_enabled' => '1',
            'quote_button_colour' => '#AA3344',
            'prefix' => 'RIV',
            'private_car_market_journey' => '1',
            'document_footer' => 'Riviera Insurance Group Ltd is authorised and regulated by the Financial Conduct Authority.',
            'product_ids' => $brand->products()->pluck('products.id')->all(),
        ])->assertRedirect(route('brands.index'));

        $brand->refresh();
        $admin->forceFill(['current_brand_id' => $brand->id])->save();
        $this->assertSame('#112244', $brand->sidebar_colour);
        $this->assertSame('#aa3344', $brand->quote_button_colour);
        $this->assertSame('812450', $brand->legalEntity()->firstOrFail()->fca_number);

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('--sidebar-colour: #112244', false);

        $this->get(route('quote.home'))
            ->assertOk()
            ->assertSee('--quote-button: #aa3344', false);
        $this->assertSame('RIV', BrandSetting::query()->where('brand_id', $brand->id)->where('key', 'quotation_reference_prefix')->firstOrFail()->value['prefix']);

        $this->actingAs($admin)->get(route('settings.index'))
            ->assertOk()
            ->assertSee('Installation overview')
            ->assertSee('Save payment terms')
            ->assertSee('Prefix for future quotations');
    }
}

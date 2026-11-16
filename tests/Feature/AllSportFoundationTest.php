<?php

namespace Tests\Feature;

use App\Integrations\Nvt\NvtQuoteMapper;
use App\Models\Brand;
use App\Models\BrandSetting;
use App\Models\LegalEntity;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\UnderwriterOrganisation;
use App\Models\User;
use App\Services\Motor\MotorRiskCatalogue;
use App\Services\Organisation\BrokerIdentityCorrection;
use App\Services\Rating\RatingManager;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Tests\TestCase;

class AllSportFoundationTest extends TestCase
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

    public function test_a_super_administrator_without_a_current_brand_returns_to_riviera(): void
    {
        $admin = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $admin->forceFill(['current_brand_id' => null])->save();

        $this->assertSame('RIV', $admin->fresh()->defaultBrand()?->code);
    }

    public function test_only_the_harbour_placeholder_becomes_all_sport_insurance(): void
    {
        $placeholder = LegalEntity::query()->where('company_number', '99999902')->firstOrFail();
        $placeholder->update(['name' => 'Harbour Cover Limited']);
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $brandId = $brand->id;
        $brand->update(['name' => 'Harbour Cover', 'slug' => 'harbour-cover']);
        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $brand->id, 'key' => 'document_footer'],
            ['value' => ['text' => 'Harbour Cover is a separate legal entity and does not share Riviera customers.']],
        );

        $other = LegalEntity::query()->create([
            'name' => 'Harbour Cover Limited',
            'company_number' => '12345678',
            'fca_number' => 'FCA-OTHER',
            'country' => 'GB',
            'status' => 'active',
        ]);
        $otherBrand = Brand::query()->create([
            'legal_entity_id' => $other->id,
            'name' => 'Harbour Cover',
            'slug' => 'another-harbour',
            'code' => 'OTH',
            'country' => 'GB',
            'status' => 'active',
        ]);
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();

        app(BrokerIdentityCorrection::class)->apply();

        $brand->refresh();
        $placeholder->refresh();
        $other->refresh();
        $otherBrand->refresh();
        $riviera->refresh();
        $footer = BrandSetting::query()->where('brand_id', $brand->id)->where('key', 'document_footer')->firstOrFail();

        $this->assertSame($brandId, $brand->id);
        $this->assertSame('HBR', $brand->code);
        $this->assertSame('All Sport Insurance', $brand->name);
        $this->assertSame('all-sport-insurance', $brand->slug);
        $this->assertSame('hello@harbour.example', $brand->email);
        $this->assertSame('All Sport Insurance', $placeholder->name);
        $this->assertSame('FCA-DEMO-200', $placeholder->fca_number);
        $this->assertSame('Harbour Cover Limited', $other->name);
        $this->assertSame('Harbour Cover', $otherBrand->name);
        $this->assertSame('OTH', $otherBrand->code);
        $this->assertSame('Riviera Insurance', $riviera->name);
        $this->assertSame('1 Harbour Parade', $riviera->address_line_1);
        $this->assertStringContainsString('All Sport Insurance', $footer->value['text']);
    }

    public function test_private_car_is_prepared_for_all_sport_without_calling_an_insurer(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $product = Product::query()->where('code', 'private_car')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();

        $this->assertTrue($allSport->products()->whereKey($product->id)->wherePivot('is_active', true)->exists());
        $this->assertTrue($riviera->products()->whereKey($product->id)->wherePivot('is_active', true)->exists());
        $this->assertNull(app(MotorRiskCatalogue::class)->nvtProduct('private_car'));
        $this->assertSame('TX', app(MotorRiskCatalogue::class)->nvtProduct('taxi'));

        $mapped = app(NvtQuoteMapper::class)->map(['registration' => 'AB12CDE'], 'QTE-1', 'FQT');
        $this->assertSame('TX', $mapped['request']['Product']);
        $this->assertSame('TX', $mapped['request']['Vehicles'][0]['VehicleType']);

        try {
            app(RatingManager::class)->for('private_car');
            $this->fail('Private Car used a rating adapter.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Taxi', $exception->getMessage());
        }

        $this->actingAs($sam)
            ->get(route('quotations.create'))
            ->assertOk()
            ->assertSee('Private Car');

        $this->actingAs($agent)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Jordan',
            'last_name' => 'Ellis',
            'email' => 'jordan.ellis@example.com',
        ])->assertRedirect();

        $this->actingAs($agent)->post(route('quotations.store'), [
            'customer_id' => $allSport->customers()->where('email', 'jordan.ellis@example.com')->firstOrFail()->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        $quotation = Quotation::query()->where('product_id', $product->id)->firstOrFail();
        $this->assertNull($quotation->latestVersion?->total);
        $this->assertFalse($quotation->latestVersion?->proposal_data['commercial_configuration']['insurer_premium_changed']);

        $this->actingAs($sam)->get(route('quotations.show', $quotation))->assertNotFound();

        $this->actingAs($sam)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Sam',
            'last_name' => 'Customer',
            'email' => 'sam.customer@example.com',
        ])->assertRedirect();

        $this->actingAs($sam)->post(route('quotations.store'), [
            'customer_id' => $riviera->customers()->where('email', 'sam.customer@example.com')->firstOrFail()->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        $rivieraQuote = Quotation::query()->where('brand_id', $riviera->id)->where('product_id', $product->id)->firstOrFail();
        $this->assertSame('RIV', $rivieraQuote->brand->code);
        $this->assertNull($rivieraQuote->latestVersion?->total);

        $this->actingAs($agent)->put(route('quotations.private-car.update', $quotation), [
            'risk' => [
                'registration' => 'AB12 CDE',
                'make' => 'Audi',
                'model' => 'A4',
                'sporting_profession' => 'Professional cyclist',
                'cover_type' => 'comprehensive',
                'year' => '1890',
            ],
        ])->assertSessionHasErrors('risk.year');

        $this->actingAs($agent)->put(route('quotations.private-car.update', $quotation), [
            'risk' => [
                'registration' => 'AB12 CDE',
                'make' => 'Audi',
                'model' => 'A4',
                'sporting_profession' => 'Professional cyclist',
                'cover_type' => 'comprehensive',
            ],
            'drivers' => [
                ['name' => 'Alex Rider', 'date_of_birth' => '1990-04-01'],
                ['name' => '', 'date_of_birth' => ''],
            ],
        ])->assertRedirect();

        $quotation->refresh();
        $risk = $quotation->latestVersion?->proposal_data['motor_risk'];
        $this->assertSame('private_car', $risk['product']);
        $this->assertNull($risk['nvt_product']);
        $this->assertSame('Professional cyclist', $risk['values']['sporting_profession']);
        $this->assertCount(1, $risk['additional_drivers']);
        $this->assertNull($quotation->latestVersion?->total);
        $this->assertArrayHasKey('commercial_configuration', $quotation->latestVersion?->proposal_data ?? []);

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'overview']))
            ->assertOk()
            ->assertSee('Professional cyclist')
            ->assertSee('Retrieve API prices')
            ->assertSee('No insurer, comparison website, or mailbox has been contacted');

        $this->actingAs($agent)
            ->post(route('quotations.private-car.enquire', $quotation))
            ->assertRedirect()
            ->assertSessionHas('status', 'This price enquiry does not send a rating request. All Sport Private Car Get Quote uses the configured provider, and Taxi product TX is not used.');

        $quotation->refresh();
        $this->assertFalse($quotation->latestVersion?->proposal_data['private_car_price_enquiry']['called']);
        $this->assertNull($quotation->latestVersion?->total);
        Http::assertNothingSent();
    }

    public function test_the_underwriter_directory_stays_inside_the_broker_and_sends_nothing(): void
    {
        Mail::fake();

        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->staff('product-manager', $allSport);
        $agent = $this->staff('sales-agent', $allSport);
        $nia = User::query()->where('email', 'nia.cole@eolas.test')->firstOrFail();
        $privateCar = Product::query()->where('code', 'private_car')->firstOrFail();
        $wedding = Product::query()->where('code', 'wedding')->firstOrFail();

        $this->actingAs($manager)->post(route('underwriters.store'), [
            'name' => 'North Specialist',
            'kind' => 'mga',
            'product_ids' => [$privateCar->id, $wedding->id],
            'occupations' => 'Professional sportspeople',
            'information_source' => 'Written appetite note dated 1 March 2026',
            'information_confirmed_on' => '2026-03-01',
            'status' => 'active',
        ])->assertRedirect();

        $organisation = UnderwriterOrganisation::query()->where('name', 'North Specialist')->firstOrFail();
        $this->assertSame($allSport->id, $organisation->brand_id);
        $this->assertCount(2, $organisation->products);

        $this->actingAs($manager)->post(route('underwriters.contacts.store', $organisation), [
            'name' => 'Pat Quinn',
            'email' => 'pat.quinn@example.com',
            'telephone' => '023 0000 3000',
            'information_source' => 'Confirmed by the MGA on 2 March 2026',
            'information_confirmed_on' => '2026-03-02',
            'status' => 'active',
        ])->assertRedirect();

        $this->assertSame('Pat Quinn', $organisation->contacts()->firstOrFail()->name);

        $this->actingAs($manager)->post(route('underwriters.store'), [
            'name' => 'Missing source',
            'kind' => 'insurer',
            'product_ids' => [$privateCar->id],
            'status' => 'active',
        ])->assertSessionHasErrors('information_source');

        $this->actingAs($agent)->post(route('underwriters.store'), [
            'name' => 'Agent attempt',
            'kind' => 'insurer',
            'product_ids' => [$privateCar->id],
            'information_source' => 'Agent memory',
            'status' => 'active',
        ])->assertForbidden();

        $this->actingAs($agent)
            ->get(route('underwriters.index'))
            ->assertOk()
            ->assertSee('North Specialist')
            ->assertDontSee('Save organisation');

        $this->actingAs($nia)
            ->get(route('underwriters.index'))
            ->assertOk()
            ->assertDontSee('North Specialist');

        $this->actingAs($nia)->post(route('underwriters.contacts.store', $organisation), [
            'name' => 'Other brand',
            'email' => 'other@example.com',
            'information_source' => 'Should not be visible',
            'status' => 'active',
        ])->assertNotFound();

        Mail::assertNothingSent();
        Http::assertNothingSent();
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

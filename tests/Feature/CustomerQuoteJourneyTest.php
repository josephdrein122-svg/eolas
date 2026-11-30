<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\UnderwriterOrganisation;
use App\Models\User;
use App\Services\Motor\MotorRiskXml;
use App\Services\Underwriting\UnderwriterEmailDraft;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerQuoteJourneyTest extends TestCase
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
        Http::fake();
    }

    public function test_the_g2i_customer_form_hides_irrelevant_questions_and_saves_pleasure_mileage(): void
    {
        $vehicle = $this->get(route('quote.g2i.private-car'));
        $vehicle->assertOk()
            ->assertSee('data-show-when-fields="vehicle_modified"', false)
            ->assertSee('data-mileage="annual_mileage"', false)
            ->assertSee('data-field-tick', false)
            ->assertDontSee('MainOccupation')
            ->assertDontSee('name="sporting_profession"', false)
            ->assertDontSee('>Choose<', false);

        $start = $this->post(route('quote.g2i.private-car.store'), [
            'registration' => 'LO70MHN',
            'make' => 'Mercedes-benz',
            'model' => 'A 250',
            'usage' => 'SDP',
            'annual_mileage' => '20000',
            'vehicle_modified' => 'no',
            'modification_details' => 'Spoiler',
            'vehicle_entry' => 'lookup',
            'vehicle_details_source' => 'lookup',
            'vehicle_lookup_snapshot' => json_encode([
                'registration' => 'LO70MHN',
                'make' => 'Mercedes-benz',
                'model' => 'A 250 Amg Line E Auto',
                'year' => '2020',
                'engine_size' => '1332',
                'nvt_abi_code' => '32133641',
            ]),
        ]);
        $start->assertRedirect();
        $token = basename((string) $start->headers->get('Location'));
        $quotation = Quotation::withoutGlobalScopes()->where('reference', 'like', 'QTE-G2I-%')->firstOrFail();
        $values = $quotation->latestVersion?->proposal_data['motor_risk']['values'] ?? [];

        $this->assertSame('20000', (string) ($values['private_mileage'] ?? ''));
        $this->assertSame('0', (string) ($values['business_mileage'] ?? ''));
        $this->assertNull($values['modification_details'] ?? null);
        $this->assertSame('32133641', $quotation->latestVersion?->proposal_data['nvt_vehicle']['abi_code'] ?? null);
        $this->assertSame('nvt', $quotation->latestVersion?->proposal_data['nvt_vehicle']['source'] ?? null);

        $about = $this->get(route('quote.resume', $token));
        $about->assertOk()
            ->assertSee('Personal information')
            ->assertSee('Residential address')
            ->assertSee('Have you lived in the UK since birth?')
            ->assertSee('What is your current job?')
            ->assertSee('What type of business does your employer operate?')
            ->assertDontSee('MainEmployment')
            ->assertDontSee('Values come from the retrieved NVT list')
            ->assertDontSee('Sporting profession');
        $html = (string) $about->getContent();
        $this->assertLessThan(strpos($html, 'name="occupation"'), strpos($html, 'name="employment_status"'));
        $this->assertLessThan(strpos($html, 'name="address_line_1"'), strpos($html, 'name="house_number"'));

        $this->post(route('quote.g2i.private-car.store'), [
            'registration' => 'AB12CDE',
            'make' => 'Ford',
            'model' => 'Focus',
            'usage' => 'BUS1',
            'annual_mileage' => '20000',
            'private_mileage' => '15000',
            'business_mileage' => '8000',
        ])->assertSessionHasErrors('business_mileage');

        Http::assertNothingSent();
    }

    public function test_a_saved_g2i_request_uses_customer_wording_on_the_final_page(): void
    {
        $start = $this->post(route('quote.g2i.private-car.store'), [
            'registration' => 'AB12CDE',
            'make' => 'Ford',
            'model' => 'Focus',
        ]);
        $token = basename((string) $start->headers->get('Location'));
        $this->post(route('quote.resume.update', $token), [
            'first_name' => 'Casey',
            'last_name' => 'Example',
            'email' => 'casey.journey@example.com',
            'date_of_birth' => '1990-04-12',
            'postcode' => 'BN1 1AA',
            'address_line_1' => '1 Test Street',
            'city' => 'Brighton',
        ])->assertRedirect();
        $driving = $this->get(route('quote.resume', $token));
        $driving->assertOk()
            ->assertSee('Driving licence')
            ->assertSee('No claims bonus')
            ->assertSee('data-show-when-fields="claims"', false)
            ->assertSee('data-show-when-fields="convictions"', false)
            ->assertSee('data-show-when-fields="medical_condition"', false)
            ->assertSee('data-show-when-fields="additional_driver_choice"', false)
            ->assertDontSee('Licence held for')
            ->assertDontSee('UK residency period');
        $this->post(route('quote.resume.update', $token), [
            'licence_type' => 'F',
            'convictions' => 'no',
            'claims' => 'no',
            'medical_condition' => 'no',
            'additional_driver_choice' => 'no',
        ])->assertRedirect();
        $this->post(route('quote.resume.update', $token), [
            'cover_type' => '1',
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('Your quotation request has been received.')
            ->assertSee('saved your details and will review your insurance options')
            ->assertDontSee('NVT ABI code')
            ->assertDontSee('No request was sent');
        Http::assertNothingSent();
    }

    public function test_sporting_profession_stays_on_all_sport_and_leaves_the_other_brands(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $got2 = Brand::query()->where('code', 'G2I')->firstOrFail();

        $this->actingAs($this->staff($allSport))
            ->get($this->driverPage($allSport))
            ->assertOk()
            ->assertSee('name="risk[sporting_profession]"', false)
            ->assertSee('Rugby Player')
            ->assertSee('name="risk[sporting_profession_other]"', false)
            ->assertSee('data-show-when-fields="sporting_profession"', false)
            ->assertSee('name="risk[team_club]"', false);
        $this->actingAs($this->staff($riviera))
            ->get($this->driverPage($riviera))
            ->assertOk()
            ->assertDontSee('name="risk[sporting_profession]"', false)
            ->assertDontSee('name="risk[team_club]"', false);
        $this->actingAs($this->staff($got2))
            ->get($this->driverPage($got2))
            ->assertOk()
            ->assertDontSee('name="risk[sporting_profession]"', false)
            ->assertDontSee('name="risk[team_club]"', false);

        $this->get(route('quote.riviera.private-car'))
            ->assertOk()
            ->assertDontSee('Sporting profession');
    }

    public function test_all_sport_saves_sporting_profession_and_team_for_the_summary_and_email_only(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff($allSport);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Adrian',
            'last_name' => 'Testbridge',
            'email' => 'adrian.sport@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('brand_id', $allSport->id)->where('source', 'agent')->firstOrFail();

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'driver',
            'intent' => 'save',
            'risk' => [
                'sporting_profession' => 'Rugby Player',
                'team_club' => 'Wasps',
            ],
        ])->assertRedirect();

        $stored = $quotation->fresh()->latestVersion?->proposal_data['motor_risk']['values'] ?? [];
        $this->assertSame('Rugby Player', $stored['sporting_profession'] ?? null);
        $this->assertSame('Wasps', $stored['team_club'] ?? null);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Sporting profession')
            ->assertSee('Rugby Player')
            ->assertSee('Team / club')
            ->assertSee('Wasps');

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'driver',
            'intent' => 'save',
            'risk' => [
                'sporting_profession' => 'other',
                'sporting_profession_other' => 'Diver',
                'team_club' => 'England Rugby',
            ],
        ])->assertRedirect();

        $stored = $quotation->fresh()->latestVersion?->proposal_data['motor_risk']['values'] ?? [];
        $this->assertSame('other', $stored['sporting_profession'] ?? null);
        $this->assertSame('Diver', $stored['sporting_profession_other'] ?? null);
        $this->assertSame('England Rugby', $stored['team_club'] ?? null);
        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Diver')
            ->assertSee('England Rugby');

        $organisation = UnderwriterOrganisation::query()->create([
            'brand_id' => $allSport->id,
            'name' => 'Eridge',
            'kind' => 'mga',
            'status' => 'active',
            'information_source' => 'Stage 1 test',
        ]);
        $draft = app(UnderwriterEmailDraft::class)->compose($quotation->fresh(), $organisation);
        $this->assertStringContainsString('Sporting profession: Diver', $draft['body']);
        $this->assertStringContainsString('Team / club: England Rugby', $draft['body']);

        $rating = app(MotorRiskXml::class)->build($stored);
        $this->assertStringNotContainsString('Diver', $rating['xml']);
        $this->assertStringNotContainsString('England Rugby', $rating['xml']);
        $this->assertStringNotContainsString('team_club', $rating['xml']);
    }

    public function test_taxi_mileage_must_add_up_when_both_parts_are_entered(): void
    {
        $this->post(route('quote.product.store', 'taxi'), [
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
        ])->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();
        $token = substr(hash('sha256', $quotation->id), 0, 40);
        $quotation->resume_token_hash = hash('sha256', $token);
        $quotation->save();

        $cover = $this->get(route('quote.resume', $token));
        $cover->assertOk()
            ->assertSee('Total annual mileage')
            ->assertSee('Private mileage')
            ->assertSee('Business mileage')
            ->assertSee('Miles for taxi work.')
            ->assertDontSee('sent to NVT');

        $this->post(route('quote.resume.update', $token), [
            'direction' => 'next',
            'cover_required' => 'Comprehensive',
            'usage' => 'Public hire',
            'ncb_years' => 3,
            'ncb_protected' => 'no',
            'ncb_earned_on' => 'Taxi',
            'keeper' => 'Proposer',
            'licensing_authority' => 'Brighton',
            'annual_mileage' => 20000,
            'private_mileage' => 15000,
            'business_mileage' => 8000,
            'kept_overnight' => 'Driveway',
            'inception_date' => '2026-12-01',
        ])->assertSessionHasErrors('business_mileage');
        Http::assertNothingSent();
    }

    private function driverPage(Brand $brand): string
    {
        $this->actingAs($this->staff($brand))->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Alexis',
            'last_name' => 'Sport',
            'email' => strtolower($brand->code).'.sport@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('brand_id', $brand->id)->where('source', 'agent')->firstOrFail();

        return route('quotations.show', ['quotation' => $quotation, 'section' => 'driver']);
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

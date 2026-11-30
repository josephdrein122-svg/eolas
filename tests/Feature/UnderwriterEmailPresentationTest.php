<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\HostedQuoteList;
use App\Models\HostedQuoteValue;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\UnderwriterDocument;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Underwriting\UnderwriterEmailDraft;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class UnderwriterEmailPresentationTest extends TestCase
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

    public function test_provider_codes_are_not_emailed_until_a_stored_description_exists(): void
    {
        [$agent, $quotation] = $this->quotation();
        $quotation->latestVersion?->update([
            'proposal_data' => [
                'motor_risk' => [
                    'values' => [
                        'registration' => 'AB12 CDE',
                        'make' => 'Audi',
                        'model' => 'A4',
                        'fuel' => '002',
                        'occupation' => '225',
                        'cover_type' => '01',
                        'licence_type' => 'F',
                        'overnight_parking' => '1',
                        'claims' => 'N',
                        'convictions' => 'no',
                        'postcode' => 'PO1 1AA',
                        'inception_date' => '2026-12-01',
                        'annual_mileage' => '8000',
                        'vehicle_value' => '15000',
                        'voluntary_excess' => '250',
                        'sporting_profession' => 'Professional cyclist',
                    ],
                ],
            ],
        ]);
        $quotation->unsetRelation('latestVersion');
        $organisation = UnderwriterOrganisation::query()->create([
            'brand_id' => $quotation->brand_id,
            'name' => 'Eridge',
            'kind' => 'mga',
            'status' => 'active',
            'information_source' => 'Stored test appetite',
        ]);

        $draft = app(UnderwriterEmailDraft::class)->compose($quotation->fresh(), $organisation);
        $this->assertStringContainsString("\nCustomer\n", $draft['body']);
        $this->assertStringContainsString("\nVehicle\n", $draft['body']);
        $this->assertStringContainsString("\nDriver\n", $draft['body']);
        $this->assertStringContainsString("\nUsage and mileage\n", $draft['body']);
        $this->assertStringContainsString("\nClaims and convictions\n", $draft['body']);
        $this->assertStringContainsString("\nCover required\n", $draft['body']);
        $this->assertStringContainsString("\nAdditional underwriting information\n", $draft['body']);
        $this->assertStringContainsString('Sporting profession: Professional cyclist', $draft['body']);
        $this->assertStringContainsString('01/12/2026', $draft['body']);
        $this->assertStringContainsString('8,000 miles', $draft['body']);
        $this->assertStringContainsString('£15,000.00', $draft['body']);
        $this->assertStringContainsString('Fuel: Needs review', $draft['body']);
        $this->assertStringNotContainsString('Fuel: 002', $draft['body']);
        $this->assertStringNotContainsString('Occupation: 225', $draft['body']);
        $this->assertStringNotContainsString('Cover: 01', $draft['body']);
        $this->assertStringNotContainsString('Driving licence: F', $draft['body']);
        $this->assertStringNotContainsString('Overnight parking: 1', $draft['body']);
        $this->assertStringNotContainsString("Claims: N\n", $draft['body']);
        $this->assertContains('Fuel needs a stored description', $draft['missing']);

        $list = HostedQuoteList::query()->create([
            'brand_id' => $quotation->brand_id,
            'environment' => 'test',
            'ogi_product' => 'Motor',
            'country' => 'GB',
            'requestor_fingerprint' => 'test',
            'list_name' => 'UQR32',
            'field_path' => '',
            'fetch_status' => 'stored',
            'source' => 'test',
        ]);
        HostedQuoteValue::query()->create([
            'hosted_quote_list_id' => $list->id,
            'abi_code' => '',
            'vt' => '1',
            'vt_code' => '002',
            'vt_description' => 'Petrol',
            'status' => 'active',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $resolved = app(UnderwriterEmailDraft::class)->compose($quotation->fresh(), $organisation);
        $this->assertStringContainsString('Fuel: Petrol', $resolved['body']);
        $this->assertStringNotContainsString('Fuel: 002', $resolved['body']);
        $this->assertNotContains('Fuel needs a stored description', $resolved['missing']);
        $this->assertNotNull($agent->id);
    }

    public function test_the_enquiry_card_is_compact_and_follow_up_stays_with_its_enquiry(): void
    {
        [$agent, $quotation] = $this->quotation();
        $this->actingAs($agent)->put(route('quotations.private-car.update', $quotation), [
            'risk' => [
                'registration' => 'AB12 CDE',
                'make' => 'Audi',
                'model' => 'A4',
                'occupation' => 'Athlete',
                'sporting_profession' => 'Professional cyclist',
                'convictions' => 'no',
                'claims' => 'no',
                'postcode' => 'PO1 1AA',
                'cover_type' => 'comprehensive',
                'inception_date' => now()->addWeek()->toDateString(),
            ],
        ])->assertRedirect();
        $eridge = $this->contact($agent, 'Eridge');
        $aviva = $this->contact($agent, 'Aviva');
        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$eridge],
        ])->assertRedirect();
        $sent = UnderwriterSubmission::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->actingAs($agent)->post(route('quotations.submissions.sent', [$quotation, $sent]), [
            'submitted_on' => now('Europe/London')->toDateString(),
        ])->assertRedirect();
        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$aviva],
        ])->assertRedirect();

        $response = $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))->assertOk();
        $html = $response->getContent();
        $draft = UnderwriterSubmission::query()->where('quotation_id', $quotation->id)->whereNull('submitted_on')->firstOrFail();
        $draftAt = strpos($html, 'id="enquiry-'.$draft->id.'"');
        $sentAt = strpos($html, 'id="enquiry-'.$sent->id.'"');
        $this->assertNotFalse($draftAt);
        $this->assertNotFalse($sentAt);
        $draftCard = $this->card($html, (string) $draftAt);
        $sentCard = $this->card($html, (string) $sentAt);
        $this->assertStringNotContainsString('Follow-up due', $draftCard);
        $this->assertStringContainsString('Follow-up due tomorrow', $sentCard);
        $this->assertStringContainsString('Open task', $sentCard);
        $response
            ->assertSee('Open email draft')
            ->assertSee('enquiry-toolbar', false)
            ->assertSee('width="16"', false)
            ->assertSee('Choose file')
            ->assertSee('PDF, email, image, or text document')
            ->assertSee('Follow-up due tomorrow')
            ->assertSee('Open task')
            ->assertDontSee('Follow-up:');

        $this->actingAs($agent)->post(route('quotations.submissions.documents.store', [$quotation, $draft]), [
            'document' => UploadedFile::fake()->create('payload.php', 1, 'text/x-php'),
        ])->assertSessionHasErrors('document');
        $this->assertSame(0, UnderwriterDocument::query()->count());
    }

    /**
     * @return array{0: User, 1: Quotation}
     */
    private function quotation(): array
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $agent->brands()->attach($brand->id, ['is_default' => true]);
        $agent->roles()->attach(
            Role::query()->where('slug', 'sales-agent')->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Example',
            'email' => 'joe.email@example.com',
        ])->assertRedirect();

        return [$agent, Quotation::query()->where('source', 'agent')->latest('created_at')->firstOrFail()];
    }

    private function contact(User $agent, string $organisation): string
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $manager->brands()->attach($brand->id, ['is_default' => true]);
        $manager->roles()->attach(
            Role::query()->where('slug', 'product-manager')->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );
        $privateCar = Product::query()->where('code', 'private_car')->firstOrFail();
        $this->actingAs($manager)->post(route('underwriters.store'), [
            'name' => $organisation,
            'kind' => 'mga',
            'product_ids' => [$privateCar->id],
            'occupations' => 'Professional sportspeople',
            'risk_appetite' => 'Sports private cars',
            'information_source' => 'Written appetite note dated 1 March 2026',
            'information_confirmed_on' => '2026-03-01',
            'status' => 'active',
        ])->assertRedirect();
        $record = UnderwriterOrganisation::query()->where('name', $organisation)->firstOrFail();
        $this->actingAs($manager)->post(route('underwriters.contacts.store', $record), [
            'name' => $organisation.' contact',
            'email' => str($organisation)->slug().'@example.com',
            'information_source' => 'Confirmed by the MGA on 2 March 2026',
            'information_confirmed_on' => '2026-03-02',
            'status' => 'active',
        ])->assertRedirect();

        return (string) $record->contacts()->firstOrFail()->id;
    }

    private function card(string $html, string $start): string
    {
        $next = strpos($html, 'class="enquiry-row"', (int) $start + 10);

        return substr($html, (int) $start, ($next === false ? strlen($html) : $next) - (int) $start);
    }
}

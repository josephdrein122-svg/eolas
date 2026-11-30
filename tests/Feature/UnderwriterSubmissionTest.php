<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\InsurerQuoteSelection;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\UnderwriterAppetite;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterResponse;
use App\Models\User;
use App\Services\Organisation\DemonstrationRecord;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class UnderwriterSubmissionTest extends TestCase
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

    public function test_new_quotation_numbers_can_use_a_prefix_without_changing_history_or_the_brand_code(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $manager = $this->staff('branch-manager', $allSport);
        $product = Product::query()->where('code', 'private_car')->firstOrFail();

        $this->assertSame('ASI', $allSport->settings()->where('key', 'quotation_reference_prefix')->firstOrFail()->value['prefix']);

        $this->actingAs($agent)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Historical',
            'last_name' => 'Customer',
            'email' => 'historical.customer@example.com',
        ])->assertRedirect();

        $customer = $allSport->customers()->where('email', 'historical.customer@example.com')->firstOrFail();
        $this->assertMatchesRegularExpression('/^CUS-HBR-\d{6}$/', $customer->reference);

        $this->actingAs($agent)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        $historical = Quotation::query()->where('customer_id', $customer->id)->firstOrFail();
        $historical->update(['reference' => 'QTE-HBR-000099']);

        $this->actingAs($manager)->put(route('settings.quotation-prefix'), [
            'prefix' => 'asi',
        ])->assertRedirect();

        $this->actingAs($agent)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeeks(2)->toDateString(),
        ])->assertRedirect();

        $historical->refresh();
        $latest = Quotation::query()->where('customer_id', $customer->id)->where('id', '!=', $historical->id)->firstOrFail();

        $this->assertSame('HBR', $allSport->fresh()->code);
        $this->assertSame('QTE-HBR-000099', $historical->reference);
        $this->assertMatchesRegularExpression('/^QTE-ASI-\d{6}$/', $latest->reference);
    }

    public function test_a_workspace_check_quotation_is_separated_and_cannot_be_sent(): void
    {
        Mail::fake();
        [$agent, $quotation] = $this->quotation('Owen', 'Blake', 'owen.blake@example.com');
        $quotation->update(['reference' => DemonstrationRecord::REFERENCE]);
        $this->completeRisk($agent, $quotation);
        (new DemonstrationRecord)->markWorkspaceCheck();

        $other = $this->quotation('Rita', 'Stone', 'rita.stone@example.com')[1];
        $other->update(['reference' => 'QTE-HBR-000050']);
        (new DemonstrationRecord)->markWorkspaceCheck();

        $quotation->refresh();
        $other->refresh();
        $this->assertTrue($quotation->latestVersion?->proposal_data['sample_record']);
        $this->assertArrayNotHasKey('sample_record', $other->latestVersion?->proposal_data ?? []);

        $contact = $this->contact($agent, 'Harbour Lane Underwriting');
        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$contact],
        ])->assertRedirect();

        $submission = $quotation->underwriterSubmissions()->firstOrFail();

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'submissions']))
            ->assertOk()
            ->assertSee('Do not send this quotation to an underwriter.');

        $this->actingAs($agent)->post(route('quotations.submissions.sent', [$quotation, $submission]), [
            'submitted_on' => now()->toDateString(),
        ])->assertSessionHasErrors('submitted_on');

        $this->assertNull($submission->fresh()->submitted_on);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_drafts_name_missing_details_and_omit_unconfirmed_contact_details(): void
    {
        Mail::fake();
        [$agent, $quotation] = $this->quotation('Casey', 'Brooks', 'casey.customer@example.com');
        $contact = $this->contact($agent, 'North Specialist');

        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$contact],
        ])->assertRedirect();

        $submission = $quotation->underwriterSubmissions()->firstOrFail();
        $export = $this->actingAs($agent)->get(route('quotations.submissions.export', [$quotation, $submission]));

        $export->assertOk();
        $export->assertSee('Claims: Not recorded');
        $export->assertSee('Occupation or sporting profession');
        $export->assertDontSee('hello@harbour.example');
        $export->assertDontSee('023 0000 2000');
        $export->assertDontSee('14 Queen Street');
        $export->assertDontSee('FCA-DEMO-200');
        $this->assertStringContainsString('All Sport Insurance', $export->getContent());

        $this->actingAs($agent)->post(route('quotations.submissions.sent', [$quotation, $submission]), [
            'submitted_on' => now()->toDateString(),
        ])->assertSessionHasErrors('submitted_on');

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_responses_stay_separate_and_are_not_ranked_by_price(): void
    {
        Mail::fake();
        [$agent, $quotation] = $this->quotation('Alex', 'Rider', 'alex.rider@example.com');
        $manager = $this->staff('product-manager', Brand::query()->where('code', 'HBR')->firstOrFail());
        $this->completeRisk($agent, $quotation);

        $first = $this->contact($agent, 'North Specialist');
        $second = $this->contact($agent, 'South Coastal');

        $this->actingAs($manager)->post(route('underwriters.appetites.store', UnderwriterOrganisation::query()->where('name', 'North Specialist')->firstOrFail()), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'risk_appetite' => 'Private car sports risks',
            'sporting_occupations' => 'Cyclists only',
            'vehicle_categories' => 'Cars',
            'geographical_rules' => 'Mainland Britain',
            'special_instructions' => 'INTERNAL-APPETITE-NOTE',
            'preferred_submission_method' => 'email',
            'last_verified_on' => '2026-03-01',
        ])->assertRedirect();

        $wedding = UnderwriterAppetite::query()
            ->where('underwriter_organisation_id', UnderwriterOrganisation::query()->where('name', 'North Specialist')->firstOrFail()->id)
            ->where('product_id', Product::query()->where('code', 'wedding')->firstOrFail()->id)
            ->firstOrFail();
        $this->assertNotSame('Cyclists only', $wedding->sporting_occupations);

        $this->actingAs($manager)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$first],
        ])->assertForbidden();

        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$first, $second],
        ])->assertRedirect();

        $this->assertCount(2, $quotation->underwriterSubmissions()->get());
        $north = $quotation->underwriterSubmissions()->where('underwriter_contact_id', $first)->firstOrFail();

        $this->actingAs($agent)->post(route('quotations.submissions.sent', [$quotation, $north]), [
            'submitted_on' => now()->subDays(3)->toDateString(),
        ])->assertRedirect();

        $this->actingAs($agent)->post(route('quotations.submissions.responses', [$quotation, $north]), [
            'status' => 'quoted',
            'insurer_name' => 'North Insurer',
            'underwriter_name' => 'Pat Quinn',
            'premium' => '1000',
            'ipt' => '120',
            'insurer_fee' => '30',
            'broker_fee' => '50',
            'compulsory_excess' => '250',
            'voluntary_excess' => '150',
            'cover_type' => 'Comprehensive',
            'conditions' => 'Tracker required',
            'exclusions' => 'Racing on a closed circuit',
            'valid_until' => now()->addDays(14)->toDateString(),
            'underwriter_reference' => 'NS-100',
        ])->assertRedirect();

        $this->actingAs($agent)->post(route('quotations.submissions.responses', [$quotation, $north]), [
            'status' => 'quoted',
            'insurer_name' => 'North Insurer',
            'underwriter_name' => 'Pat Quinn',
            'premium' => '900',
            'ipt' => '108',
            'broker_fee' => '50',
            'cover_type' => 'Third party only',
            'conditions' => 'Revised after a referral',
            'exclusions' => 'Racing on a closed circuit',
            'valid_until' => now()->addDays(7)->toDateString(),
            'underwriter_reference' => 'NS-101',
        ])->assertRedirect();

        $original = UnderwriterResponse::withoutGlobalScopes()->where('underwriter_submission_id', $north->id)->where('sequence', 1)->firstOrFail();
        $revision = UnderwriterResponse::withoutGlobalScopes()->where('underwriter_submission_id', $north->id)->where('sequence', 2)->firstOrFail();

        $this->assertSame('1000.00', $original->premium);
        $this->assertSame('50.00', $original->broker_fee);
        $this->assertSame('1150.00', $original->insurerTotal());
        $this->assertSame('1200.00', $original->totalPayable());
        $this->assertSame('900.00', $revision->premium);
        $this->assertSame('quoted', $north->fresh()->status->value);

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'responses']))
            ->assertOk()
            ->assertSee('The lowest price is not selected')
            ->assertSee('£1,000.00')
            ->assertSee('£900.00')
            ->assertSee('Cover differs from the recorded requirement')
            ->assertSee('Original')
            ->assertDontSee('Cheapest')
            ->assertDontSee('hello@harbour.example');

        $export = $this->actingAs($agent)->get(route('quotations.submissions.export', [$quotation, $north]));
        $export->assertDontSee('INTERNAL-APPETITE-NOTE');

        $this->actingAs($agent)->post(route('quotations.summaries.store', $quotation), [
            'underwriter_response_id' => $original->id,
            'explanation' => 'Too short',
        ])->assertSessionHasErrors('explanation');

        $this->actingAs($agent)->post(route('quotations.summaries.store', $quotation), [
            'underwriter_response_id' => $original->id,
            'explanation' => 'These terms keep the comprehensive cover the customer asked for, including the recorded excess.',
        ])->assertRedirect();

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'recommendation']))
            ->assertOk()
            ->assertSee('Racing on a closed circuit')
            ->assertSee('The lowest price is not selected');

        $this->assertDatabaseHas('activities', [
            'subject_id' => $quotation->id,
            'event' => 'submission.prepared',
        ]);

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_follow_ups_show_on_the_dashboard_and_overdue_items_show_for_a_manager(): void
    {
        Mail::fake();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        [$agent, $quotation] = $this->quotation('Jordan', 'Lee', 'jordan.customer@example.com');
        $manager = $this->staff('product-manager', $allSport);
        $this->completeRisk($agent, $quotation);
        $contact = $this->contact($agent, 'North Specialist');

        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$contact],
        ])->assertRedirect();

        $submission = $quotation->underwriterSubmissions()->firstOrFail();

        $this->actingAs($agent)->post(route('quotations.submissions.sent', [$quotation, $submission]), [
            'submitted_on' => now()->subDays(4)->toDateString(),
        ])->assertRedirect();

        $this->actingAs($agent)->post(route('quotations.submissions.follow-up', [$quotation, $submission]), [
            'follow_up_on' => now()->subDay()->toDateString(),
        ])->assertRedirect();

        $this->actingAs($agent)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee($quotation->reference)
            ->assertSee('Awaiting response');

        $this->actingAs($manager)
            ->get(route('command-centre.index'))
            ->assertOk()
            ->assertSee($quotation->reference)
            ->assertSee('No overlapping published rules were found.')
            ->assertSee('These figures count stored responses');

        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $nia = User::query()->where('email', 'nia.cole@eolas.test')->firstOrFail();

        $this->actingAs($sam)->get(route('dashboard'))->assertOk()->assertDontSee($quotation->reference);
        $this->actingAs($nia)->get(route('command-centre.index'))->assertOk()->assertDontSee($quotation->reference);
        $this->actingAs($sam)->get(route('quotations.submissions.export', [$quotation, $submission]))->assertNotFound();

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_a_recorded_direct_quote_can_be_selected_and_corrected(): void
    {
        Mail::fake();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Direct',
            'email' => 'joe.direct@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('source', 'agent')->latest('created_at')->firstOrFail();
        $this->completeRisk($agent, $quotation);
        $contact = $this->contact($agent, 'ERS Direct');

        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$contact],
        ])->assertRedirect();

        $submission = $quotation->underwriterSubmissions()->firstOrFail();

        $this->actingAs($agent)
            ->post(route('quotations.submissions.select', [$quotation, $submission]))
            ->assertSessionHasErrors('submission');

        $this->actingAs($agent)->post(route('quotations.submissions.sent', [$quotation, $submission]), [
            'submitted_on' => now()->toDateString(),
        ])->assertRedirect();

        $this->actingAs($agent)->post(route('quotations.submissions.responses', [$quotation, $submission]), [
            'status' => 'quoted',
            'insurer_name' => 'ERS',
            'premium' => '600',
            'compulsory_excess' => '250',
            'voluntary_excess' => '0',
        ])->assertRedirect();

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Use this quote');
        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('Edit recorded price');

        $manager = $this->staff('product-manager', Brand::query()->where('code', 'HBR')->firstOrFail());
        $this->actingAs($manager)
            ->post(route('quotations.submissions.select', [$quotation, $submission]))
            ->assertForbidden();

        $riviera = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail());
        $this->actingAs($riviera)
            ->post(route('quotations.submissions.select', [$quotation, $submission]))
            ->assertNotFound();

        $this->actingAs($agent)
            ->post(route('quotations.submissions.select', [$quotation, $submission]))
            ->assertRedirect(route('quotations.show', $quotation));

        $selection = InsurerQuoteSelection::query()->where('quotation_id', $quotation->id)->whereNull('superseded_at')->firstOrFail();
        $this->assertSame('ERS', $selection->insurer_name);
        $this->assertSame('600.00', $selection->annual_premium);
        $this->assertNull($selection->insurer_quote_option_id);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertSee('href="#insurer-quotations"', false)
            ->assertSee('Recorded by the agent')
            ->assertSee('Selected');

        $response = UnderwriterResponse::query()->where('underwriter_submission_id', $submission->id)->firstOrFail();
        $this->actingAs($agent)->put(route('quotations.submissions.responses.update', [$quotation, $submission, $response]), [
            'premium' => '700',
            'compulsory_excess' => '200',
            'voluntary_excess' => '50',
            'total_excess' => '250',
            'editing' => $response->id,
        ])->assertRedirect();

        $this->assertSame('700.00', $response->fresh()->premium);
        $this->assertSame('250.00', $response->fresh()->total_excess);
        $this->assertSame('700.00', $selection->fresh()->annual_premium);
        $this->assertSame('250.00', $selection->fresh()->excess);

        $this->actingAs($agent)->put(route('quotations.submissions.responses.update', [$quotation, $submission, $response]), [
            'premium' => '',
        ])->assertSessionHasErrors('premium');

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertSee('£700.00')
            ->assertSee('£250.00');
    }

    /**
     * @return array{0: User, 1: Quotation}
     */
    private function quotation(string $first, string $last, string $email): array
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $product = Product::query()->where('code', 'private_car')->firstOrFail();

        $this->actingAs($agent)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
        ])->assertRedirect();

        $customer = $allSport->customers()->where('email', $email)->firstOrFail();

        $this->actingAs($agent)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        return [$agent, Quotation::query()->where('customer_id', $customer->id)->firstOrFail()];
    }

    private function completeRisk(User $agent, Quotation $quotation): void
    {
        $this->actingAs($agent)->put(route('quotations.private-car.update', $quotation), [
            'risk' => [
                'registration' => 'AB12 CDE',
                'make' => 'Audi',
                'model' => 'A4',
                'occupation' => 'Athlete',
                'sporting_profession' => 'Professional cyclist',
                'convictions' => 'no',
                'claims' => 'yes',
                'claim_details' => 'Windscreen claim in 2024',
                'postcode' => 'PO1 1AA',
                'cover_type' => 'comprehensive',
                'inception_date' => now()->addWeek()->toDateString(),
            ],
        ])->assertRedirect();
    }

    private function contact(User $agent, string $organisation): string
    {
        $manager = $this->staff('product-manager', Brand::query()->where('code', 'HBR')->firstOrFail());
        $privateCar = Product::query()->where('code', 'private_car')->firstOrFail();
        $wedding = Product::query()->where('code', 'wedding')->firstOrFail();

        $this->actingAs($manager)->post(route('underwriters.store'), [
            'name' => $organisation,
            'kind' => 'mga',
            'product_ids' => [$privateCar->id, $wedding->id],
            'occupations' => 'Professional sportspeople',
            'risk_appetite' => 'Sports private cars',
            'information_source' => 'Written appetite note dated 1 March 2026',
            'information_confirmed_on' => '2026-03-01',
            'status' => 'active',
        ])->assertRedirect();

        $record = UnderwriterOrganisation::query()->where('name', $organisation)->firstOrFail();

        $this->actingAs($agent)->post(route('underwriters.store'), [
            'name' => 'Agent attempt',
            'kind' => 'insurer',
            'product_ids' => [$privateCar->id],
            'information_source' => 'Agent memory',
            'status' => 'active',
        ])->assertForbidden();

        $this->actingAs($manager)->post(route('underwriters.contacts.store', $record), [
            'name' => 'Pat Quinn',
            'email' => str($organisation)->slug().'@example.com',
            'information_source' => 'Confirmed by the MGA on 2 March 2026',
            'information_confirmed_on' => '2026-03-02',
            'status' => 'active',
        ])->assertRedirect();

        return (string) $record->contacts()->firstOrFail()->id;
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

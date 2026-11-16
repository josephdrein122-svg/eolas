<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Enums\TaskStatus;
use App\Models\Brand;
use App\Models\Insurer;
use App\Models\InsurerQuoteOption;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Task;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Intelligence\UnderwriterMarketBrief;
use App\Services\Tasks\TaskService;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class QuotationSourcingTest extends TestCase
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

    public function test_an_agent_can_record_three_manual_market_quotations_and_a_draft_is_not_sent(): void
    {
        Mail::fake();
        Http::preventStrayRequests();
        [$agent, $quotation] = $this->quotation('HBR', 'Alex', 'Agent', 'alex.sourcing@example.com');
        $this->completeRisk($agent, $quotation);

        foreach ([
            [1, 'Insurer A', '980.00'],
            [2, 'Insurer B', '1010.00'],
            [3, 'Insurer C', '1100.00'],
        ] as [$slot, $name, $premium]) {
            $this->actingAs($agent)->post(route('quotations.external-quotes.store', $quotation), [
                'slot' => $slot,
                'insurer_name' => $name,
                'annual_premium' => $premium,
                'compulsory_excess' => '250',
                'voluntary_excess' => '200',
                'total_excess' => '450',
                'cover_type' => 'comprehensive',
                'quoted_on' => now()->toDateString(),
            ])->assertRedirect();
        }

        $this->actingAs($agent)->post(route('quotations.external-quotes.store', $quotation), [
            'slot' => 1,
            'insurer_name' => 'Insurer A',
            'annual_premium' => '990.00',
        ])->assertRedirect();

        $this->assertSame(3, $quotation->externalMarketQuotes()->count());
        $this->assertSame('990.00', (string) $quotation->externalMarketQuotes()->where('slot', 1)->firstOrFail()->annual_premium);
        $this->assertDatabaseHas('activities', [
            'subject_id' => $quotation->id,
            'event' => 'external_quote.replaced',
        ]);

        $contact = $this->contact($agent, 'Aviva');
        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$contact],
        ])->assertRedirect();

        $submission = $quotation->underwriterSubmissions()->firstOrFail();
        $this->assertSame('draft', $submission->status->value);
        $this->assertNull($submission->submitted_on);
        $this->assertSame(0, Task::query()->where('quotation_id', $quotation->id)->count());
        $this->assertStringContainsString('AB12 CDE', $submission->body);
        $this->assertStringContainsString($quotation->reference, $submission->body);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Insurer A')
            ->assertSee('Compare the Market — manually recorded')
            ->assertSee('not API-verified')
            ->assertSee('Open email draft')
            ->assertSee('too few to estimate a price');

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_confirming_a_sent_enquiry_creates_one_follow_up_and_a_response_closes_it(): void
    {
        Mail::fake();
        Http::preventStrayRequests();
        [$agent, $quotation] = $this->quotation('HBR', 'Alex', 'Agent', 'alex.followup@example.com');
        $colleague = $this->staff('sales-agent', Brand::query()->where('code', 'HBR')->firstOrFail());
        $outsider = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail());
        $this->completeRisk($agent, $quotation);
        $contact = $this->contact($agent, 'Aviva');

        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$contact],
        ])->assertRedirect();
        $submission = $quotation->underwriterSubmissions()->firstOrFail();

        $this->actingAs($agent)->post(route('quotations.submissions.sent', [$quotation, $submission]), [
            'submitted_on' => now()->toDateString(),
        ])->assertRedirect();
        $this->actingAs($agent)->post(route('quotations.submissions.sent', [$quotation, $submission]), [
            'submitted_on' => now()->toDateString(),
        ])->assertRedirect();

        $zone = (string) config('eolas.display_timezone');
        $task = Task::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame(1, Task::query()->where('quotation_id', $quotation->id)->count());
        $this->assertSame($agent->id, $task->assigned_user_id);
        $this->assertSame(now($zone)->addDay()->toDateString(), $task->due_at?->timezone($zone)->toDateString());
        $this->assertStringContainsString($quotation->reference, $task->title);
        $submission->refresh();
        $this->assertSame('awaiting_response', $submission->status->value);

        $this->actingAs($agent)->post(route('quotations.submissions.responses', [$quotation, $submission]), [
            'status' => 'quoted',
            'insurer_name' => 'Aviva',
            'premium' => '920.00',
            'premium_before_ipt' => '820.00',
            'ipt' => '100.00',
            'compulsory_excess' => '250',
            'voluntary_excess' => '250',
            'total_excess' => '500',
            'cover_type' => 'comprehensive',
            'exclusions' => 'Racing on a closed circuit',
            'underwriter_reference' => 'AV-100',
        ])->assertRedirect();

        $task->refresh();
        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertSame('920.00', (string) $submission->responses()->firstOrFail()->premium);
        $this->assertSame('quoted', $submission->refresh()->status->value);

        $second = $this->contact($agent, 'ERS');
        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$second],
        ])->assertRedirect();
        $open = UnderwriterSubmission::query()->where('quotation_id', $quotation->id)->where('status', 'draft')->firstOrFail();
        $this->actingAs($agent)->post(route('quotations.submissions.sent', [$quotation, $open]), [
            'submitted_on' => now()->toDateString(),
        ])->assertRedirect();
        $manual = Task::query()->where('quotation_id', $quotation->id)->where('status', TaskStatus::Open)->firstOrFail();
        app(TaskService::class)->updateStatus($manual, TaskStatus::Completed);
        $open->refresh();
        $this->assertSame('awaiting_response', $open->status->value);
        $this->assertSame(0, $open->responses()->count());

        $this->actingAs($agent)->post(route('quotations.submissions.documents.store', [$quotation, $open]), [
            'document' => UploadedFile::fake()->create('underwriter-reply.eml', 12, 'message/rfc822'),
        ])->assertRedirect();

        $document = $open->documents()->firstOrFail();
        $this->actingAs($colleague)->get(route('quotations.submissions.documents.show', [$quotation, $open, $document]))->assertOk();
        $this->actingAs($outsider)->get(route('quotations.submissions.documents.show', [$quotation, $open, $document]))->assertNotFound();
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_ask_eolas_uses_stored_prices_and_says_when_the_sample_is_too_small(): void
    {
        Http::preventStrayRequests();
        [$agent, $quotation] = $this->quotation('HBR', 'Alex', 'Agent', 'alex.history@example.com');
        $version = $quotation->latestVersion;
        $proposal = $version->proposal_data ?? [];
        $proposal['motor_risk']['values']['cover_type'] = 'comprehensive';
        $proposal['motor_risk']['values']['ncb_years'] = '5';
        $proposal['motor_risk']['values']['claims'] = 'no';
        $proposal['motor_risk']['values']['convictions'] = 'no';
        $version->proposal_data = $proposal;
        $version->save();

        $sparse = app(UnderwriterMarketBrief::class)->forQuotation($quotation->refresh(), $agent);
        $this->assertFalse($sparse['sufficient']);
        $this->assertStringContainsString('not enough', strtolower($sparse['message']));

        $insurer = Insurer::query()->create(['name' => 'Aviva', 'code' => 'AVIVA', 'status' => 'active']);
        foreach ([500, 700, 900, 1100, 1300] as $premium) {
            $this->option($version->id, $insurer->id, $premium, 'comprehensive', 'GBP');
        }
        $this->option($version->id, $insurer->id, 9999, 'comprehensive', 'GBP');
        $this->option($version->id, $insurer->id, 10, 'comprehensive', 'EUR');
        $this->option($version->id, $insurer->id, 50, 'third_party', 'GBP');

        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $hidden = $quotation->replicate();
        $hidden->brand_id = $riviera->id;
        $hidden->reference = 'QTE-RIV-SECRET';
        $hidden->save();
        $hiddenVersion = $hidden->versions()->create([
            'version_number' => 1,
            'status' => QuoteStatus::Draft,
            'proposal_data' => $proposal,
        ]);
        $this->option($hiddenVersion->id, $insurer->id, 80, 'comprehensive', 'GBP');

        $brief = app(UnderwriterMarketBrief::class)->forQuotation($quotation->refresh(), $agent);
        $row = $brief['rows'][0];
        $this->assertSame('Aviva', $row['insurer']);
        $this->assertSame(5, $row['count']);
        $this->assertSame(500.0, $row['lowest']);
        $this->assertSame(1300.0, $row['highest']);
        $this->assertSame(900.0, $row['median']);
        $this->assertTrue($row['sufficient']);
        $references = array_column($row['references'], 'reference');
        $this->assertContains($quotation->reference, $references);
        $this->assertNotContains('QTE-RIV-SECRET', $references);
        $this->assertSame('', $row['references'][0]['agent']);
        $this->assertStringNotContainsString('alex.history@example.com', json_encode($brief));

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Aviva')
            ->assertSee($quotation->reference)
            ->assertSee('£900.00')
            ->assertDontSee('QTE-RIV-SECRET');
    }

    private function option(string $versionId, string $insurerId, float|int $premium, string $cover, string $currency): void
    {
        InsurerQuoteOption::query()->create([
            'quote_version_id' => $versionId,
            'insurer_id' => $insurerId,
            'status' => QuoteStatus::Quoted,
            'outcome' => $currency === 'GBP' ? InsurerOutcome::Quoted : InsurerOutcome::Quoted,
            'provider' => 'open_gi',
            'cover_type' => $cover,
            'total' => number_format((float) $premium, 2, '.', ''),
            'currency' => $currency,
            'quoted_at' => now(),
        ]);
    }

    /**
     * @return array{0: User, 1: Quotation}
     */
    private function quotation(string $brandCode, string $first, string $last, string $email): array
    {
        $brand = Brand::query()->where('code', $brandCode)->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
        ])->assertRedirect();

        return [$agent, Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', $email))->firstOrFail()];
    }

    private function completeRisk(User $agent, Quotation $quotation): void
    {
        $this->actingAs($agent)->put(route('quotations.private-car.update', $quotation), [
            'risk' => [
                'registration' => 'AB12 CDE',
                'make' => 'Audi',
                'model' => 'A4',
                'occupation' => 'Office manager',
                'convictions' => 'no',
                'claims' => 'no',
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

        $this->actingAs($manager)->post(route('underwriters.store'), [
            'name' => $organisation,
            'kind' => 'insurer',
            'product_ids' => [$privateCar->id],
            'information_source' => 'Directory note dated 1 March 2026',
            'information_confirmed_on' => '2026-03-01',
            'status' => 'active',
        ])->assertRedirect();

        $record = UnderwriterOrganisation::query()->where('name', $organisation)->firstOrFail();
        $this->actingAs($manager)->post(route('underwriters.contacts.store', $record), [
            'name' => $organisation.' desk',
            'email' => str($organisation)->slug().'@example.com',
            'information_source' => 'Confirmed by the insurer on 2 March 2026',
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

<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Enums\TaskStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\ExternalMarketQuote;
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
            [1, 'Admiral', '980.00'],
            [2, 'Aviva', '1010.00'],
            [3, 'AXA', '1100.00'],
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
            'insurer_name' => 'Admiral',
            'annual_premium' => '990.00',
            'quoted_on' => now()->toDateString(),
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
            ->assertSee('Admiral')
            ->assertSee('Aggregator — manually recorded')
            ->assertSee('Agg')
            ->assertSee('not API-verified')
            ->assertSee('too few to estimate a price');

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('Open email draft')
            ->assertDontSee('Open all emails');

        $this->assertSame('450.00', (string) $quotation->externalMarketQuotes()->where('slot', 2)->firstOrFail()->total_excess);
        $this->assertSame('aggregator', $quotation->externalMarketQuotes()->where('slot', 2)->firstOrFail()->source);

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_an_aggregator_quotation_calculates_excess_and_keeps_a_legacy_source_readable(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'Alex', 'Agent', 'alex.aggregator@example.com');
        $this->completeRisk($agent, $quotation);
        $today = now('Europe/London')->format('d/m/Y');

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Add Aggregator Quote')
            ->assertSee('value="'.now('Europe/London')->toDateString().'"', false)
            ->assertSee('data-search="hastings direct hastings"', false)
            ->assertSee('data-search="hastings essential hastings"', false)
            ->assertSee('data-search="hastings premier hastings"', false)
            ->assertSee('Not Listed');

        $this->actingAs($agent)->post(route('quotations.external-quotes.store', $quotation), [
            'slot' => 1,
            'insurer_name' => 'Hastings Direct',
            'annual_premium' => '640.00',
            'compulsory_excess' => '50',
            'voluntary_excess' => '100',
            'total_excess' => '999.00',
            'quoted_on' => $today,
            'cover_type' => 'comprehensive',
        ])->assertRedirect();

        $quote = $quotation->externalMarketQuotes()->firstOrFail();
        $this->assertSame('150.00', (string) $quote->total_excess);
        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('£150.00')
            ->assertSee('Agent recorded')
            ->assertSee('Agg');

        $this->actingAs($agent)->put(route('quotations.external-quotes.update', [$quotation, $quote]), [
            'form_key' => $quote->id,
            'insurer_name' => 'Hastings Direct',
            'annual_premium' => '640.00',
            'compulsory_excess' => '50',
            'voluntary_excess' => '200',
            'quoted_on' => '01/03/2024',
        ])->assertRedirect();
        $this->assertSame('250.00', (string) $quote->refresh()->total_excess);
        $this->assertSame('2024-03-01', $quote->quoted_on?->toDateString());

        $this->actingAs($agent)->put(route('quotations.external-quotes.update', [$quotation, $quote]), [
            'form_key' => $quote->id,
            'insurer_name' => 'Hastings Direct',
            'annual_premium' => '640.00',
            'compulsory_excess' => '350',
            'voluntary_excess' => '',
            'quoted_on' => '01/03/2024',
        ])->assertRedirect();
        $quote->refresh();
        $this->assertSame('350.00', (string) $quote->total_excess);
        $this->assertNull($quote->voluntary_excess);
        $this->assertSame('2024-03-01', $quote->quoted_on?->toDateString());

        $this->actingAs($agent)->from(route('quotations.show', $quotation))->put(route('quotations.external-quotes.update', [$quotation, $quote]), [
            'form_key' => $quote->id,
            'insurer_name' => 'Hastings Direct',
            'annual_premium' => 'not-a-price',
            'quoted_on' => '01/03/2024',
        ])->assertRedirect()
            ->assertSessionHasErrors('annual_premium');
        $this->assertSame('2024-03-01', $quote->refresh()->quoted_on?->toDateString());

        $this->actingAs($agent)->post(route('quotations.external-quotes.store', $quotation), [
            'slot' => 2,
            'insurer_name' => 'Not Listed',
            'annual_premium' => '700.00',
            'quoted_on' => $today,
            'notes' => 'Please call the customer.',
        ])->assertSessionHasErrors('notes');

        $this->actingAs($agent)->post(route('quotations.external-quotes.store', $quotation), [
            'slot' => 2,
            'insurer_name' => 'Not Listed',
            'annual_premium' => '700.00',
            'compulsory_excess' => '250',
            'voluntary_excess' => '0',
            'quoted_on' => $today,
            'notes' => 'Insurer: Example Motor Insurance. Quoted through aggregator website.',
        ])->assertRedirect();

        $custom = $quotation->externalMarketQuotes()->where('slot', 2)->firstOrFail();
        $this->assertSame('Not Listed', $custom->insurer_name);
        $this->assertSame('Example Motor Insurance', $custom->custom_insurer_name);
        $this->assertSame('250.00', (string) $custom->total_excess);
        $this->assertStringContainsString('Insurer: Example Motor Insurance', (string) $custom->notes);

        ExternalMarketQuote::query()->whereKey($quote->id)->update([
            'source' => 'compare_the_market',
            'valid_until' => '2026-12-01',
        ]);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Example Motor Insurance')
            ->assertSee('Agg')
            ->assertSee('Aggregator — manually recorded')
            ->assertSee('01/12/2026')
            ->assertDontSee('Compare the Market — manually recorded');

        $activity = Activity::query()->where('subject_id', $quotation->id)->where('event', 'external_quote.replaced')->firstOrFail();
        $this->assertSame('aggregator', $activity->properties['source'] ?? null);
        $this->assertSame($quotation->reference, $activity->properties['quotation_reference'] ?? null);
        $this->assertArrayHasKey('previous', $activity->properties);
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
        $this->assertSame('Follow up with Aviva', $task->title);
        $this->assertStringContainsString($quotation->reference, (string) $task->description);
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

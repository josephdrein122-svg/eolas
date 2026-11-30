<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Models\Brand;
use App\Models\InsurerMatrixEntry;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Task;
use App\Models\UnderwriterContact;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Underwriting\MailDraftOpener;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class UnderwriterFollowUpTest extends TestCase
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
        Mail::fake();
    }

    public function test_each_sent_underwriter_gets_its_own_follow_up(): void
    {
        [$agent, $quotation] = $this->quotation();
        $this->completeRisk($agent, $quotation);
        $aviva = $this->contact($agent, 'Aviva');
        $axa = $this->contact($agent, 'AXA');
        $ageas = $this->contact($agent, 'Ageas');
        $this->contact($agent, 'Workflow check MGA');

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('Send to Underwriter')
            ->assertDontSee('No authorised recipient stored')
            ->assertSee('Aviva')
            ->assertSee('AXA')
            ->assertDontSee('Workflow check MGA');

        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$aviva, $axa, $ageas],
        ])->assertRedirect();
        $this->assertSame(3, $quotation->underwriterSubmissions()->count());
        $this->assertSame(0, Task::query()->count());

        $submissions = UnderwriterSubmission::query()->with('organisation')->get()->keyBy(fn ($submission) => $submission->organisation?->name);
        $today = now('Europe/London')->toDateString();

        foreach (['Aviva', 'AXA'] as $name) {
            $this->actingAs($agent)->post(route('quotations.submissions.sent', [$quotation, $submissions[$name]]), [
                'submitted_on' => $today,
                'confirm_sent' => '1',
            ])->assertRedirect();
        }

        $this->assertSame(2, Task::query()->count());
        $this->assertNull($submissions['Ageas']->fresh()->submitted_on);
        $avivaTask = Task::query()->where('title', 'Follow up with Aviva')->firstOrFail();
        $axaTask = Task::query()->where('title', 'Follow up with AXA')->firstOrFail();
        $this->assertSame($agent->id, $avivaTask->assigned_user_id);
        $this->assertSame($quotation->id, $avivaTask->quotation_id);
        $this->assertSame(now('Europe/London')->addDay()->toDateString(), $avivaTask->due_at->timezone('Europe/London')->toDateString());
        $this->assertNotSame($avivaTask->id, $axaTask->id);

        $this->actingAs($agent)->post(route('quotations.submissions.responses', [$quotation, $submissions['Aviva']]), [
            'status' => 'quoted',
            'premium' => '640.00',
            'insurer_name' => 'Aviva',
            'compulsory_excess' => '100',
            'voluntary_excess' => '50',
        ])->assertRedirect();

        $this->assertSame(TaskStatus::Completed, $avivaTask->fresh()->status);
        $this->assertSame(TaskStatus::Open, $axaTask->fresh()->status);
        $this->assertSame('awaiting_response', $submissions['AXA']->fresh()->status->value);
        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('640.00');

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('Direct underwriter');

        $this->actingAs($agent)->patch(route('tasks.reschedule', $axaTask), [
            'due_on' => now('Europe/London')->addDays(3)->toDateString(),
        ])->assertRedirect();
        $this->assertSame(now('Europe/London')->addDays(3)->toDateString(), $axaTask->fresh()->due_at->timezone('Europe/London')->toDateString());
        $this->actingAs($agent)->post(route('tasks.note', $axaTask), [
            'body' => 'Left a message with the underwriter.',
        ])->assertRedirect();
        $this->actingAs($agent)->patch(route('tasks.status', $axaTask), [
            'status' => 'completed',
        ])->assertRedirect();
        $this->assertSame('awaiting_response', $submissions['AXA']->fresh()->status->value);

        $this->actingAs($agent)->get(route('tasks.index'))
            ->assertOk()
            ->assertSee('My Tasks')
            ->assertDontSee('Follow up with AXA');
        $this->actingAs($agent)->get(route('tasks.index', ['status' => 'completed']))
            ->assertOk()
            ->assertSee('Follow up with Aviva')
            ->assertSee('Follow up with AXA');

        $outsider = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail());
        $this->actingAs($outsider)->get(route('tasks.show', $axaTask))->assertNotFound();

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_an_agent_can_prepare_separate_drafts_for_typed_addresses(): void
    {
        [$agent, $quotation] = $this->quotation();
        $this->completeRisk($agent, $quotation);
        $contacts = UnderwriterContact::query()->count();

        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'markets' => ['Aviva', 'ABC'],
            'recipients' => [
                'Aviva' => 'aviva.desk@example.com',
                'ABC' => 'abc.desk@example.com',
            ],
        ])->assertRedirect();

        $this->assertSame($contacts, UnderwriterContact::query()->count());
        $this->assertSame(0, Task::query()->count());
        $drafts = UnderwriterSubmission::query()->with('organisation')->get();
        $this->assertCount(2, $drafts);
        $this->assertSame(['abc.desk@example.com', 'aviva.desk@example.com'], $drafts->pluck('recipient_email')->sort()->values()->all());
        $this->assertTrue($drafts->every(fn (UnderwriterSubmission $submission): bool => $submission->submitted_on === null));
        $this->assertTrue($drafts->every(fn (UnderwriterSubmission $submission): bool => str_contains($submission->body, $quotation->reference)));
        $this->assertTrue($drafts->contains(fn (UnderwriterSubmission $submission): bool => str_contains($submission->body, 'Professional cyclist')));

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('Open all emails')
            ->assertSee('data-open-all-drafts', false)
            ->assertSee('data-recipient="aviva.desk@example.com"', false)
            ->assertSee('data-recipient="abc.desk@example.com"', false);

        $aviva = $drafts->first(fn (UnderwriterSubmission $submission): bool => $submission->organisation?->name === 'Aviva');
        $this->actingAs($agent)->post(route('quotations.submissions.sent', [$quotation, $aviva]), [
            'submitted_on' => now('Europe/London')->toDateString(),
        ])->assertRedirect();

        $this->assertSame(1, Task::query()->count());
        $this->assertSame('Follow up with Aviva', Task::query()->firstOrFail()->title);
        $this->assertNull($drafts->first(fn (UnderwriterSubmission $submission): bool => $submission->organisation?->name === 'ABC')->fresh()->submitted_on);

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('aviva.desk@example.com')
            ->assertSee('Awaiting response')
            ->assertDontSee('Open all emails')
            ->assertDontSee('@if', false)
            ->assertDontSee('if ($quoteHandoff', false);

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_open_all_passes_every_draft_to_the_mail_app(): void
    {
        [$agent, $quotation] = $this->quotation();
        $this->completeRisk($agent, $quotation);
        $opener = new class extends MailDraftOpener
        {
            /** @var list<string> */
            public array $urls = [];

            public function open(array $urls): int
            {
                $this->urls = array_values($urls);

                return count($this->urls);
            }
        };
        $this->app->instance(MailDraftOpener::class, $opener);

        $this->actingAs($agent)->postJson(route('quotations.submissions.open-drafts', $quotation), [
            'urls' => [
                'mailto:axa@example.com?subject=AXA&body=Amended%20AXA',
                'mailto:ers@example.com?subject=ERS&body=Saved%20ERS',
            ],
        ])->assertOk()->assertJson(['opened' => 2]);

        $this->assertSame([
            'mailto:axa@example.com?subject=AXA&body=Amended%20AXA',
            'mailto:ers@example.com?subject=ERS&body=Saved%20ERS',
        ], $opener->urls);

        $this->actingAs($agent)->postJson(route('quotations.submissions.open-drafts', $quotation), [
            'urls' => ['https://example.com'],
        ])->assertUnprocessable();
        $this->assertCount(2, $opener->urls);
        Mail::assertNothingSent();
    }

    public function test_selecting_an_underwriter_fills_the_saved_quote_email(): void
    {
        [$agent, $quotation] = $this->quotation();
        $this->completeRisk($agent, $quotation);
        $entry = InsurerMatrixEntry::query()->create([
            'brand_id' => $quotation->brand_id,
            'product_code' => 'private_car',
            'name' => 'Markerstudy',
            'insurer_label' => 'Markerstudy',
            'source_key' => 'test:markerstudy:quote-email',
            'contact_emails' => 'desk@markerstudy.example',
            'review_status' => 'approved',
            'status' => 'inactive',
        ]);
        $entry->quoteRecipients()->create([
            'brand_id' => $quotation->brand_id,
            'name' => 'Quotes',
            'email' => 'quotes@markerstudy.com',
            'status' => 'active',
        ]);

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('data-market-address="quotes@markerstudy.com"', false)
            ->assertSee('quotes@markerstudy.com');
    }

    /**
     * @return array{0: User, 1: Quotation}
     */
    private function quotation(): array
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => 'joe.followup@example.com',
        ])->assertRedirect();

        return [$agent, Quotation::query()->where('source', 'agent')->latest('created_at')->firstOrFail()];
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

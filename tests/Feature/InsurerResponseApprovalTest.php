<?php

namespace Tests\Feature;

use App\Enums\InsurerExtractionStatus;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\InsurancePolicy;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteConfirmation;
use App\Models\InsurerQuoteSelection;
use App\Models\InsurerResponseExtraction;
use App\Models\MailboxMessage;
use App\Models\MicrosoftMailboxConnection;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Task;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterResponse;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Quotes\QuotationSourcing;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InsurerResponseApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-18 12:00:00');
        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
            InsuranceCatalogueSeeder::class,
        ]);
        Mail::fake();
        Http::preventStrayRequests();
    }

    public function test_an_approved_quoted_response_updates_the_enquiry_and_preserves_the_selected_quote(): void
    {
        [$brand, $manager, $quotation, $submission, $message] = $this->ready();
        $task = $this->task($brand, $quotation, $manager, 'Somerset Bridge response received — QTE-ASI-000046');
        $unrelated = $this->task($brand, $quotation, $manager, 'Unrelated diary task');
        $message->update(['task_id' => $task->id]);
        $version = $quotation->latestVersion;
        $this->assertNotNull($version);
        $selection = InsurerQuoteSelection::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $version->id,
            'insurer_name' => 'ERS',
            'annual_premium' => '480.00',
            'excess' => '250.00',
            'snapshot' => ['source' => 'direct', 'insurer_name' => 'ERS', 'response_id' => 'ers-response', 'total' => '480.00'],
            'selected_by' => $manager->id,
            'selected_at' => now(),
        ]);
        $this->pending($message, $quotation, $submission, [$this->option()]);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('Somerset Bridge')
            ->assertSee('SMB')
            ->assertSee('QTE-ASI-000046')
            ->assertSee('Approve & Save Response')
            ->assertSee('Save draft')
            ->assertSee('Dismiss reading')
            ->assertSee('600.00')
            ->assertDontSee('Sender not recognised');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $this->payload('quoted', [$this->option()], ['firmness' => 'indicative']))
            ->assertSessionHasErrors('firmness');
        $this->assertSame(0, UnderwriterResponse::query()->count());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $this->payload('quoted', [$this->option()]))
            ->assertRedirect(route('integrations.microsoft.message', $message))
            ->assertSessionHas('status', 'The insurer response was approved. The selected insurer was not changed and cover was not bound.');

        $response = UnderwriterResponse::query()->firstOrFail();
        $submission->refresh();
        $task->refresh();
        $selection->refresh();
        $this->assertSame('quoted', $submission->status->value);
        $this->assertNull($submission->submitted_on);
        $this->assertSame('Somerset Bridge', $response->insurer_name);
        $this->assertSame('600.00', $response->premium);
        $this->assertSame('535.20', $response->premium_before_ipt);
        $this->assertSame('64.80', $response->ipt);
        $this->assertTrue($response->ipt_included);
        $this->assertSame('25.00', $response->insurer_fee);
        $this->assertSame('625.00', $response->insurerTotal());
        $this->assertSame('350.00', $response->total_excess);
        $this->assertSame('comprehensive', $response->cover_type);
        $this->assertSame('SMB-4481', $response->underwriter_reference);
        $this->assertSame($message->id, $response->mailbox_message_id);
        $this->assertSame($manager->id, $response->recorded_by);
        $this->assertSame('mailbox', $response->verification);
        $extraction = $message->responseExtraction()->firstOrFail();
        $this->assertSame(InsurerExtractionStatus::Approved, $extraction->status);
        $this->assertSame('quoted', $extraction->decision);
        $this->assertSame($manager->id, $extraction->decided_by);
        $this->assertNotNull($extraction->decided_at);
        $this->assertSame('600.00', $extraction->original_options[0]['insurer_premium']);
        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertSame($manager->id, $task->completed_by);
        $this->assertSame(TaskStatus::Open, $unrelated->fresh()->status);
        $this->assertSame('480.00', $selection->annual_premium);
        $this->assertNull($selection->superseded_at);
        $this->assertSame(0, InsurerQuoteConfirmation::query()->count());
        $this->assertSame(0, InsurancePolicy::query()->count());
        $this->assertSame(1, Activity::query()->where('event', 'mailbox.response_approved')->count());

        $direct = collect(app(QuotationSourcing::class)->present($quotation->fresh(), $manager)['comparison'])
            ->where('source', 'Direct')
            ->first();
        $this->assertSame('Somerset Bridge', $direct['insurer']);
        $this->assertSame(600.0, $direct['premium']);
        $this->assertSame('Quoted', $direct['status']);
        $this->assertStringContainsString('Customer-facing £625.00', (string) $direct['price_note']);
        $this->assertSame('ERS', $quotation->selections()->whereNull('superseded_at')->firstOrFail()->insurer_name);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Direct')
            ->assertSee('Somerset Bridge')
            ->assertSee('£600.00')
            ->assertSee('Customer-facing £625.00');
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('Approved')
            ->assertSee('Quoted');

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    #[DataProvider('nonQuotedDecisions')]
    public function test_a_non_quoted_decision_does_not_manufacture_a_premium(string $decision, string $status): void
    {
        [$brand, $manager, $quotation, $submission, $message] = $this->ready();
        $task = $this->task($brand, $quotation, $manager, 'Somerset Bridge response received — QTE-ASI-000046');
        $message->update(['task_id' => $task->id]);
        $this->pending($message, $quotation, $submission, [$this->option()], $decision);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $this->payload($decision, [$this->option(['insurer_premium' => '500.00'])]))
            ->assertRedirect();

        $response = UnderwriterResponse::query()->firstOrFail();
        $this->assertSame($status, $response->status->value);
        $this->assertNull($response->premium);
        $this->assertNull($response->ipt);
        $this->assertNull($response->insurer_fee);
        $this->assertSame($status, $submission->fresh()->status->value);
        $this->assertSame($decision === 'information_requested' ? TaskStatus::Open : TaskStatus::Completed, $task->fresh()->status);
        $this->assertSame(0, InsurerQuoteConfirmation::query()->count());
        $this->assertSame(0, InsurancePolicy::query()->count());
        $direct = collect(app(QuotationSourcing::class)->present($quotation->fresh(), $manager)['comparison'])
            ->where('source', 'Direct')
            ->first();
        $this->assertNull($direct['premium']);
        $this->assertNull($direct['select']);
        Mail::assertNothingSent();
    }

    public function test_separate_quote_options_remain_separate(): void
    {
        [$brand, $manager, $quotation, $submission, $message] = $this->ready();
        $first = $this->option(['insurer_reference' => 'SMB-1', 'label' => 'Comprehensive']);
        $second = $this->option([
            'label' => 'Third party',
            'insurer_premium' => '540.00',
            'ipt_treatment' => 'excluded',
            'ipt_amount' => '64.80',
            'insurer_fee' => '0.00',
            'annual_total' => '604.80',
            'cover_type' => 'third party',
            'insurer_reference' => 'SMB-2',
        ]);
        $this->pending($message, $quotation, $submission, [$first, $second]);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $this->payload('quoted', [$first, $second]))
            ->assertRedirect();

        $responses = UnderwriterResponse::query()->orderBy('option_key')->get();
        $this->assertCount(2, $responses);
        $this->assertSame('600.00', $responses[0]->premium);
        $this->assertSame('625.00', $responses[0]->insurerTotal());
        $this->assertSame('540.00', $responses[1]->premium);
        $this->assertSame('604.80', $responses[1]->insurerTotal());
        $this->assertFalse($responses[1]->ipt_included);
        $rows = collect(app(QuotationSourcing::class)->present($quotation->fresh(), $manager)['comparison'])
            ->where('source', 'Direct')
            ->values();
        $this->assertCount(2, $rows);
        $this->assertSame([600.0, 540.0], $rows->pluck('premium')->all());
        $this->assertSame(0, InsurerQuoteSelection::query()->count());
    }

    public function test_an_agent_can_replace_an_incorrect_ai_premium_without_changing_the_selected_quote(): void
    {
        [$brand, $manager, $quotation, $submission, $message] = $this->ready();
        $version = $quotation->latestVersion;
        $this->assertNotNull($version);
        InsurerQuoteSelection::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $version->id,
            'insurer_name' => 'ERS',
            'annual_premium' => '480.00',
            'snapshot' => ['source' => 'option', 'insurer_name' => 'ERS', 'total' => '480.00'],
            'selected_by' => $manager->id,
            'selected_at' => now(),
        ]);
        $this->pending($message, $quotation, $submission, [$this->option()]);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $this->payload('quoted', [$this->option(['insurer_premium' => '610.00', 'ipt_amount' => '64.80', 'insurer_fee' => '25.00'])]))
            ->assertRedirect();

        $response = UnderwriterResponse::query()->firstOrFail();
        $extraction = $message->responseExtraction()->firstOrFail();
        $this->assertSame('600.00', $extraction->original_options[0]['insurer_premium']);
        $this->assertSame('610.00', $response->premium);
        $this->assertSame('545.20', $response->premium_before_ipt);

        $corrected = $this->option(['insurer_premium' => '640.00', 'ipt_amount' => '64.80', 'insurer_fee' => '25.00']);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.correct', $message), $this->payload('quoted', [$corrected]))
            ->assertRedirect();
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.correct', $message), $this->payload('quoted', [$corrected]))
            ->assertRedirect();

        $this->assertSame(1, UnderwriterResponse::query()->count());
        $this->assertSame('640.00', $response->fresh()->premium);
        $this->assertSame('480.00', InsurerQuoteSelection::query()->firstOrFail()->annual_premium);
        $this->assertSame(1, Activity::query()->where('event', 'mailbox.response_corrected')->count());
        $this->assertSame('600.00', $extraction->fresh()->original_options[0]['insurer_premium']);
    }

    public function test_an_unverified_sender_is_not_treated_as_an_authenticated_offer(): void
    {
        [$brand, $manager, $quotation, $submission, $message] = $this->ready('manual');
        $task = $this->task($brand, $quotation, $manager, 'Unverified sender — Review required — Somerset Bridge — QTE-ASI-000046');
        $message->update(['task_id' => $task->id, 'from_address' => 'joe.drein@bespokehub.co.uk']);
        $this->pending($message, $quotation, $submission, [$this->option()]);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.extraction', $message), $this->payload('quoted', [$this->option(['insurer_premium' => '610.00'])]))
            ->assertRedirect()
            ->assertSessionHas('status', 'The pending review was saved. The insurer quotation was not changed.');
        $this->assertSame(0, UnderwriterResponse::query()->count());
        $this->assertSame(InsurerExtractionStatus::PendingReview, $message->responseExtraction()->firstOrFail()->status);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $this->payload('quoted', [$this->option()]))
            ->assertSessionHasErrors('verification_evidence');
        $this->assertSame(0, UnderwriterResponse::query()->count());
        $this->assertSame(TaskStatus::Open, $task->fresh()->status);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $this->payload('quoted', [$this->option()], [
                'insurer_verified' => '1',
                'verification_evidence' => 'Spoke to David Gay at Somerset Bridge on 18 November.',
            ]))
            ->assertRedirect();

        $response = UnderwriterResponse::query()->firstOrFail();
        $this->assertSame('agent_verified', $response->verification);
        $this->assertStringContainsString('Spoke to David Gay', (string) $response->notes);
        $this->assertTrue($message->responseExtraction()->firstOrFail()->unverified_sender);
        $this->assertSame(0, InsurerQuoteConfirmation::query()->count());
        $row = collect(app(QuotationSourcing::class)->present($quotation->fresh(), $manager)['comparison'])
            ->firstWhere('source', 'Direct');
        $this->assertSame('Quoted', $row['status']);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('Approved')
            ->assertSee('Spoke to David Gay');
    }

    public function test_approval_stays_on_the_linked_enquiry_and_brand(): void
    {
        [$brand, $manager, $quotation, $submission, $message] = $this->ready();
        $viewer = $this->viewer($brand);
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $extraction = $this->pending($message, $quotation, $submission, [$this->option()]);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'email' => 'jane.match@example.com',
        ])->assertRedirect();
        $other = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'jane.match@example.com'))->firstOrFail();
        $extraction->update(['quotation_id' => $other->id]);

        $this->actingAs($viewer)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $this->payload('quoted', [$this->option()]))
            ->assertForbidden();
        $this->actingAs($manager)->withSession(['brand_id' => $riviera->id])
            ->post(route('integrations.microsoft.approve', $message), $this->payload('quoted', [$this->option()]))
            ->assertNotFound();
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $this->payload('quoted', [$this->option()]))
            ->assertNotFound();

        $this->assertSame(0, UnderwriterResponse::query()->count());
        $this->assertSame(UnderwriterSubmissionStatus::Draft, $submission->fresh()->status);
    }

    public function test_the_same_email_cannot_create_a_second_quotation_row(): void
    {
        [$brand, $manager, $quotation, $submission, $message] = $this->ready();
        $this->pending($message, $quotation, $submission, [$this->option()]);
        $payload = $this->payload('quoted', [$this->option()]);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $payload)
            ->assertRedirect();
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $payload)
            ->assertSessionHasErrors('decision');

        $this->assertSame(1, UnderwriterResponse::query()->count());
        $this->assertSame(1, Activity::query()->where('event', 'mailbox.response_approved')->count());
    }

    public function test_a_revised_insurer_email_is_a_separate_response(): void
    {
        [$brand, $manager, $quotation, $submission, $message] = $this->ready();
        $this->pending($message, $quotation, $submission, [$this->option()]);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $this->payload('quoted', [$this->option()]))
            ->assertRedirect();

        $revision = $this->message($brand, $quotation, $submission, 'linked');
        $revised = $this->option(['insurer_premium' => '700.00', 'ipt_amount' => '75.00', 'insurer_fee' => '25.00', 'insurer_reference' => 'SMB-4490']);
        $this->pending($revision, $quotation, $submission, [$revised]);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $revision), $this->payload('quoted', [$revised]))
            ->assertRedirect();

        $responses = UnderwriterResponse::query()->orderBy('sequence')->get();
        $this->assertCount(2, $responses);
        $this->assertSame('600.00', $responses[0]->premium);
        $this->assertSame($message->id, $responses[0]->mailbox_message_id);
        $this->assertSame('700.00', $responses[1]->premium);
        $this->assertSame($revision->id, $responses[1]->mailbox_message_id);
        $this->assertSame('600.00', $message->responseExtraction()->firstOrFail()->original_options[0]['insurer_premium']);
        $this->assertSame(2, Activity::query()->where('event', 'mailbox.response_approved')->count());
    }

    public function test_rejecting_an_extraction_completes_only_the_response_task(): void
    {
        [$brand, $manager, $quotation, $submission, $message] = $this->ready();
        $task = $this->task($brand, $quotation, $manager, 'Somerset Bridge response received — QTE-ASI-000046');
        $unrelated = $this->task($brand, $quotation, $manager, 'Unrelated diary task');
        $message->update(['task_id' => $task->id]);
        $this->pending($message, $quotation, $submission, [$this->option()]);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.reject', $message), ['reason' => 'The attachment is not a quotation.'])
            ->assertRedirect()
            ->assertSessionHas('status', 'The extraction was dismissed. No insurer quotation was created.');

        $this->assertSame(0, UnderwriterResponse::query()->count());
        $this->assertSame(InsurerExtractionStatus::Rejected, $message->responseExtraction()->firstOrFail()->status);
        $this->assertSame(TaskStatus::Completed, $task->fresh()->status);
        $this->assertSame($manager->id, $task->fresh()->completed_by);
        $this->assertSame(TaskStatus::Open, $unrelated->fresh()->status);
        $this->assertSame(UnderwriterSubmissionStatus::Draft, $submission->fresh()->status);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('Rejected')
            ->assertSee('The attachment is not a quotation.');
    }

    public function test_manual_record_response_still_requires_the_enquiry_to_have_been_sent(): void
    {
        [$brand, $manager, $quotation, $submission] = $this->quote();
        $payload = [
            'status' => 'quoted',
            'insurer_name' => 'Somerset Bridge',
            'premium' => '600',
            'ipt' => '64.80',
            'cover_type' => 'comprehensive',
        ];

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('quotations.submissions.responses', [$quotation, $submission]), $payload)
            ->assertSessionHasErrors('status');
        $this->assertSame(0, UnderwriterResponse::query()->count());

        $submission->update([
            'submitted_on' => now()->toDateString(),
            'status' => UnderwriterSubmissionStatus::AwaitingResponse,
        ]);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('quotations.submissions.responses', [$quotation, $submission]), $payload)
            ->assertRedirect();

        $response = UnderwriterResponse::query()->firstOrFail();
        $this->assertSame('600.00', $response->premium);
        $this->assertNull($response->mailbox_message_id);
        $this->assertSame('quoted', $submission->fresh()->status->value);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function nonQuotedDecisions(): array
    {
        return [
            'declined' => ['declined', 'declined'],
            'referred' => ['referred', 'referred'],
            'more information' => ['information_requested', 'information_requested'],
        ];
    }

    /**
     * @param  list<array<string, ?string>>  $options
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payload(string $decision, array $options, array $extra = []): array
    {
        return array_merge([
            'decision' => $decision,
            'firmness' => 'firm',
            'terms_checked' => '1',
            'review_notes' => 'Checked against the reply.',
            'options' => $options,
        ], $extra);
    }

    /**
     * @param  array<string, ?string>  $overrides
     * @return array<string, ?string>
     */
    private function option(array $overrides = []): array
    {
        return array_merge([
            'label' => 'Comprehensive',
            'insurer_premium' => '600.00',
            'ipt_treatment' => 'included',
            'ipt_amount' => '64.80',
            'ipt_basis' => 'stated',
            'insurer_fee' => '25.00',
            'annual_total' => '625.00',
            'compulsory_excess' => '250.00',
            'voluntary_excess' => '100.00',
            'total_excess' => '350.00',
            'cover_type' => 'comprehensive',
            'insurer_reference' => 'SMB-4481',
            'conditions' => 'Protected no claims bonus applies.',
            'exclusions' => 'Excludes business use.',
            'valid_until' => '2026-12-18',
            'requirements' => 'Driving licence',
        ], $overrides);
    }

    /**
     * @param  list<array<string, ?string>>  $options
     */
    private function pending(MailboxMessage $message, Quotation $quotation, UnderwriterSubmission $submission, array $options, string $type = 'quoted'): InsurerResponseExtraction
    {
        return InsurerResponseExtraction::query()->create([
            'brand_id' => $message->brand_id,
            'mailbox_message_id' => $message->id,
            'quotation_id' => $quotation->id,
            'underwriter_submission_id' => $submission->id,
            'status' => InsurerExtractionStatus::PendingReview,
            'unverified_sender' => $message->match_status === 'manual',
            'response_type' => $type,
            'firmness' => $type === 'quoted' ? 'firm' : null,
            'options' => $options,
            'original_options' => $options,
            'warnings' => $message->match_status === 'manual'
                ? ['Unverified sender — Review required. This extraction cannot confirm insurer terms.']
                : [],
        ]);
    }

    private function task(Brand $brand, Quotation $quotation, User $manager, string $title): Task
    {
        return Task::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'assigned_user_id' => $manager->id,
            'title' => $title,
            'priority' => TaskPriority::Normal,
            'status' => TaskStatus::Open,
        ]);
    }

    /**
     * @return array{Brand, User, Quotation, UnderwriterSubmission, MailboxMessage}
     */
    private function ready(string $match = 'linked'): array
    {
        [$brand, $manager, $quotation, $submission] = $this->quote();
        $entry = InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => 'Somerset Bridge',
            'insurer_label' => 'Somerset Bridge',
            'email_code' => 'SMB',
            'contact_emails' => 'david.gay@sbgl.co.uk',
            'source_key' => 'hbr:private_car:smb-approval',
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
        $message = $this->message($brand, $quotation, $submission, $match);
        $message->update(['insurer_matrix_entry_id' => $entry->id]);

        return [$brand, $manager, $quotation, $submission, $message->fresh()];
    }

    private function message(Brand $brand, Quotation $quotation, UnderwriterSubmission $submission, string $status): MailboxMessage
    {
        $connection = MicrosoftMailboxConnection::withoutGlobalScopes()->where('brand_id', $brand->id)->first();

        if (! $connection instanceof MicrosoftMailboxConnection) {
            $connection = MicrosoftMailboxConnection::withoutGlobalScopes()->create([
                'brand_id' => $brand->id,
                'mailbox' => 'joe.drein@allsportinsurance.co.uk',
                'tenant_id' => 'contoso-tenant',
                'microsoft_user_id' => 'mailbox-user',
                'access_token' => 'stored-access',
                'refresh_token' => 'stored-refresh',
                'access_token_expires_at' => now()->addHour(),
                'status' => 'connected',
                'connected_by' => $quotation->created_by,
            ]);
        }

        return MailboxMessage::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'microsoft_mailbox_connection_id' => $connection->id,
            'graph_message_id' => 'graph-'.uniqid('', true),
            'from_name' => 'David Gay',
            'from_address' => 'david.gay@sbgl.co.uk',
            'subject' => 'RE: Private Car Quotation Request - SMB — '.$quotation->reference,
            'body_text' => 'Comprehensive cover. Insurer premium £600.00. IPT of £64.80 is included. Insurer fee £25.00.',
            'received_at' => now(),
            'match_status' => $status,
            'quotation_id' => $quotation->id,
            'underwriter_submission_id' => $submission->id,
        ]);
    }

    /**
     * @return array{Brand, User, Quotation, UnderwriterSubmission}
     */
    private function quote(): array
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->manager($brand);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => 'joe.approval@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'joe.approval@example.com'))->firstOrFail();
        $quotation->forceFill(['reference' => 'QTE-ASI-000046'])->save();
        $organisation = UnderwriterOrganisation::query()->create([
            'brand_id' => $brand->id,
            'name' => 'Somerset Bridge',
            'kind' => 'insurer',
            'information_source' => 'test',
            'status' => 'active',
        ]);
        $submission = UnderwriterSubmission::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'underwriter_organisation_id' => $organisation->id,
            'assigned_user_id' => $manager->id,
            'created_by' => $manager->id,
            'recipient_email' => 'david.gay@sbgl.co.uk',
            'status' => UnderwriterSubmissionStatus::Draft,
            'subject' => 'Private Car Quotation Request',
            'body' => 'Draft',
            'presentation' => [],
            'missing' => [],
        ]);
        Context::add('brand_id', $brand->id);

        return [$brand, $manager, $quotation, $submission];
    }

    private function manager(Brand $brand): User
    {
        $role = Role::query()->where('slug', 'super-administrator')->firstOrFail();
        $user = User::factory()->create([
            'name' => 'Alex Morgan',
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach($role->id, ['brand_scope' => $brand->id]);

        return $user;
    }

    private function viewer(Brand $brand): User
    {
        $role = Role::query()->create([
            'name' => 'Integration viewer',
            'slug' => 'integration-viewer',
            'is_system' => false,
        ]);
        $role->permissions()->attach(Permission::query()->where('slug', 'integrations.view')->firstOrFail());
        $user = User::factory()->create([
            'name' => 'View Only',
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach($role->id, ['brand_scope' => $brand->id]);

        return $user;
    }
}

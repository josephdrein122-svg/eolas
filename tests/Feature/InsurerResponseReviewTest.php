<?php

namespace Tests\Feature;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\InsurancePolicy;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteSelection;
use App\Models\InsurerResponseExtraction;
use App\Models\MailboxMessage;
use App\Models\MicrosoftMailboxConnection;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Task;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterResponse;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Microsoft\MailboxReplyFiler;
use App\Services\Microsoft\Microsoft365MailboxService;
use App\Services\Quotes\QuotationSourcing;
use App\Services\Underwriting\InsurerResponseExtractor;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InsurerResponseReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-18 12:30:00');
        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
            InsuranceCatalogueSeeder::class,
        ]);
        Http::preventStrayRequests();
    }

    public function test_a_new_offer_is_read_automatically_and_acceptance_keeps_the_selected_quote(): void
    {
        [$brand, $manager, $quotation, $submission, $connection, $entry] = $this->workspace();
        $version = $quotation->latestVersion;
        $this->assertNotNull($version);
        InsurerQuoteSelection::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $version->id,
            'insurer_name' => 'ERS',
            'annual_premium' => '600.00',
            'excess' => '250.00',
            'snapshot' => ['source' => 'direct', 'insurer_name' => 'ERS', 'total' => '600.00'],
            'selected_by' => $manager->id,
            'selected_at' => now(),
        ]);
        $this->approveAi();
        $this->fakeModel($this->offer());

        $message = $this->arrive($connection, $quotation, $entry, 'david.gay@sbgl.co.uk', 'We can offer comprehensive cover for £500 including IPT, with a £350 total excess. Our reference is SMB12345.');

        $extraction = $message->responseExtraction;
        $this->assertInstanceOf(InsurerResponseExtraction::class, $extraction);
        $this->assertSame('quoted', $extraction->response_type);
        $this->assertSame('firm', $extraction->firmness);
        $this->assertSame('500.00', $extraction->options[0]['insurer_premium']);
        $this->assertSame('350.00', $extraction->options[0]['total_excess']);
        $this->assertSame('comprehensive', $extraction->options[0]['cover_type']);
        $this->assertSame('SMB12345', $extraction->options[0]['insurer_reference']);
        $this->assertSame(0, UnderwriterResponse::query()->count());
        $this->assertSame(0, InsurancePolicy::query()->count());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('Approve & Save Response')
            ->assertSee('Save draft')
            ->assertSee('£500.00')
            ->assertSee('£350.00')
            ->assertSee('SMB12345')
            ->assertSee('value="500.00"', false);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), ['decision' => 'quoted', 'firmness' => 'firm', 'options' => $extraction->options])
            ->assertSessionHasErrors('terms_checked');
        $this->assertSame(0, UnderwriterResponse::query()->count());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), [
                'decision' => 'quoted',
                'firmness' => 'firm',
                'terms_checked' => '1',
                'options' => $extraction->options,
            ])
            ->assertRedirect();
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), [
                'decision' => 'quoted',
                'firmness' => 'firm',
                'terms_checked' => '1',
                'options' => $extraction->options,
            ])
            ->assertSessionHasErrors('decision');

        $response = UnderwriterResponse::query()->firstOrFail();
        $this->assertSame(1, UnderwriterResponse::query()->count());
        $this->assertSame('500.00', $response->premium);
        $this->assertSame('350.00', $response->total_excess);
        $this->assertSame('comprehensive', $response->cover_type);
        $this->assertSame('SMB12345', $response->underwriter_reference);
        $this->assertSame($message->id, $response->mailbox_message_id);
        $this->assertSame($manager->id, $response->recorded_by);
        $this->assertSame('mailbox', $response->verification);
        $this->assertSame('quoted', $submission->fresh()->status->value);
        $this->assertSame($manager->id, $extraction->fresh()->decided_by);
        $this->assertSame(TaskStatus::Completed, Task::query()->findOrFail($message->task_id)->status);
        $this->assertSame('ERS', InsurerQuoteSelection::query()->whereNull('superseded_at')->firstOrFail()->insurer_name);
        $this->assertSame('600.00', InsurerQuoteSelection::query()->firstOrFail()->annual_premium);
        $this->assertSame(0, InsurancePolicy::query()->count());
        $row = collect(app(QuotationSourcing::class)->present($quotation->fresh(), $manager)['comparison'])
            ->first(fn (array $item): bool => $item['source'] === 'Direct' && $item['insurer'] === 'Somerset Bridge' && $item['premium'] === 500.0);
        $this->assertNotNull($row);
        $this->assertSame(350.0, (float) $row['excess']);
        $this->assertSame('Quoted', $row['status']);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Use this quote');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('Quoted — £500.00 — Excess £350.00')
            ->assertSee('Review response');
    }

    public function test_a_missing_ai_category_leaves_the_email_without_a_price(): void
    {
        [$brand, $manager, $quotation, , $connection, $entry] = $this->workspace();

        $message = $this->arrive($connection, $quotation, $entry, 'david.gay@sbgl.co.uk', 'We can offer comprehensive cover for £500 including IPT, with a £350 total excess. Our reference is SMB12345.');

        $this->assertNull($message->responseExtraction);
        $this->assertSame(0, UnderwriterResponse::query()->count());
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('Insurer response extraction is not set up')
            ->assertSee('Settings → AI')
            ->assertSee('Approve & Save Response')
            ->assertDontSee('Accept AI Extraction');
    }

    public function test_enter_manually_saves_a_corrected_premium_on_the_same_enquiry(): void
    {
        [$brand, $manager, $quotation, $submission, $connection, $entry] = $this->workspace();
        $version = $quotation->latestVersion;
        $this->assertNotNull($version);
        InsurerQuoteSelection::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $version->id,
            'insurer_name' => 'ERS',
            'annual_premium' => '600.00',
            'excess' => '250.00',
            'snapshot' => ['source' => 'direct', 'insurer_name' => 'ERS', 'total' => '600.00'],
            'selected_by' => $manager->id,
            'selected_at' => now(),
        ]);
        $this->approveAi();
        $this->fakeModel($this->offer());
        $message = $this->arrive($connection, $quotation, $entry, 'david.gay@sbgl.co.uk', 'We can offer comprehensive cover for £500 including IPT, with a £350 total excess. Our reference is SMB12345.');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.manual', $message), [
                'status' => 'quoted',
                'premium' => '510.00',
                'cover_type' => 'comprehensive',
                'total_excess' => '350.00',
                'underwriter_reference' => 'SMB12345',
                'terms_checked' => '1',
            ])
            ->assertRedirect();
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.manual', $message), [
                'status' => 'quoted',
                'premium' => '520.00',
                'cover_type' => 'comprehensive',
                'terms_checked' => '1',
            ])
            ->assertSessionHasErrors('status');

        $response = UnderwriterResponse::query()->firstOrFail();
        $this->assertSame(1, UnderwriterResponse::query()->count());
        $this->assertSame('510.00', $response->premium);
        $this->assertSame('350.00', $response->total_excess);
        $this->assertSame($message->id, $response->mailbox_message_id);
        $this->assertSame('500.00', $message->responseExtraction()->firstOrFail()->original_options[0]['insurer_premium']);
        $this->assertSame('quoted', $submission->fresh()->status->value);
        $this->assertSame('ERS', InsurerQuoteSelection::query()->firstOrFail()->insurer_name);
        $this->assertSame('600.00', InsurerQuoteSelection::query()->firstOrFail()->annual_premium);
        $this->assertSame(0, InsurancePolicy::query()->count());
        $this->assertSame(TaskStatus::Completed, Task::query()->findOrFail($message->task_id)->status);
    }

    public function test_decline_and_more_information_do_not_create_a_premium(): void
    {
        [$brand, $manager, $quotation, $submission, $connection, $entry] = $this->workspace();
        $this->approveAi();
        $this->fakeModel(['response_type' => 'declined', 'firmness' => 'firm', 'options' => [[
            'insurer_premium' => '500.00',
        ]]]);
        $declined = $this->arrive($connection, $quotation, $entry, 'david.gay@sbgl.co.uk', 'We are unable to quote for this risk.');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $declined))
            ->assertOk()
            ->assertSee('value="declined" selected', false)
            ->assertSee('Approve & Save Response');
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $declined), [
                'decision' => 'declined',
                'terms_checked' => '1',
                'options' => [['insurer_premium' => '500.00']],
            ])
            ->assertRedirect();

        $response = UnderwriterResponse::query()->firstOrFail();
        $this->assertNull($response->premium);
        $this->assertSame('declined', $submission->fresh()->status->value);
        $this->assertSame(TaskStatus::Completed, Task::query()->findOrFail($declined->task_id)->status);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Declined');

        $followUp = Task::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'assigned_user_id' => $manager->id,
            'title' => 'Follow up with Somerset Bridge',
            'priority' => TaskPriority::Normal,
            'status' => TaskStatus::Open,
        ]);
        $submission->update(['task_id' => $followUp->id, 'status' => UnderwriterSubmissionStatus::AwaitingResponse]);
        $this->fakeModel(['response_type' => 'information_requested', 'firmness' => null, 'options' => []]);
        $information = $this->arrive($connection, $quotation, $entry, 'david.gay@sbgl.co.uk', 'Please provide the driving licence.');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $information), [
                'decision' => 'information_requested',
                'terms_checked' => '1',
            ])
            ->assertRedirect();

        $this->assertSame(2, UnderwriterResponse::query()->count());
        $this->assertNull(UnderwriterResponse::query()->where('mailbox_message_id', $information->id)->firstOrFail()->premium);
        $this->assertSame('information_requested', $submission->fresh()->status->value);
        $this->assertSame(TaskStatus::Open, Task::query()->findOrFail($information->task_id)->status);
        $this->assertSame(TaskStatus::Open, $followUp->fresh()->status);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('Further information required');
        $this->assertSame(0, InsurancePolicy::query()->count());
    }

    public function test_a_referral_leaves_the_follow_up_open(): void
    {
        [$brand, $manager, $quotation, $submission, $connection, $entry] = $this->workspace();
        $followUp = Task::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'assigned_user_id' => $manager->id,
            'title' => 'Follow up with Somerset Bridge',
            'priority' => TaskPriority::Normal,
            'status' => TaskStatus::Open,
        ]);
        $submission->update(['task_id' => $followUp->id]);
        $this->approveAi();
        $this->fakeModel(['response_type' => 'referred', 'firmness' => 'firm', 'options' => []]);
        $message = $this->arrive($connection, $quotation, $entry, 'david.gay@sbgl.co.uk', 'This risk is referred to an underwriter.');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), [
                'decision' => 'referred',
                'terms_checked' => '1',
            ])
            ->assertRedirect();

        $this->assertSame('referred', $submission->fresh()->status->value);
        $this->assertNull(UnderwriterResponse::query()->firstOrFail()->premium);
        $this->assertSame(TaskStatus::Completed, Task::query()->findOrFail($message->task_id)->status);
        $this->assertSame(TaskStatus::Open, $followUp->fresh()->status);
        $this->assertSame(0, InsurancePolicy::query()->count());
    }

    public function test_an_unrecognised_sender_is_not_accepted_without_a_separate_check(): void
    {
        [$brand, $manager, $quotation, , $connection, $entry] = $this->workspace();
        $this->approveAi();
        $this->fakeModel($this->offer());
        $message = $this->arrive($connection, $quotation, $entry, 'stranger@example.com', 'We can offer comprehensive cover for £500 including IPT, with a £350 total excess. Our reference is SMB12345.');
        $this->assertFalse($message->senderIsVerified());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('Sender not recognised — check the original email before accepting.');
        $payload = [
            'decision' => 'quoted',
            'firmness' => 'firm',
            'terms_checked' => '1',
            'options' => $message->responseExtraction?->options,
        ];
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $payload)
            ->assertSessionHasErrors('verification_evidence');
        $this->assertSame(0, UnderwriterResponse::query()->count());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), $payload + [
                'insurer_verified' => '1',
                'verification_evidence' => 'Spoke to the Somerset Bridge underwriting desk.',
            ])
            ->assertRedirect();

        $response = UnderwriterResponse::query()->firstOrFail();
        $this->assertSame('agent_verified', $response->verification);
        $this->assertSame('500.00', $response->premium);
        $this->assertSame('david.gay@sbgl.co.uk', $entry->fresh()->contact_emails);
        $this->assertSame(0, InsurancePolicy::query()->count());
    }

    public function test_a_forwarded_broker_request_is_not_saved_as_a_new_quotation(): void
    {
        [$brand, $manager, $quotation, $submission] = $this->workspace();
        $this->approveAi();
        $body = "Morning Joe, yep, go for it.\nFrom: Joe Drein\nSent: Thursday, 16 November 2017 17:32\nThe Aviva direct rate is £1406.\nWould you be happy with £1889 inc IPT with a £1,000 excess?";
        $this->fakeModel([
            'response_type' => 'quoted',
            'firmness' => 'firm',
            'basis' => 'accepted_proposal',
            'explanation' => 'The latest reply appears to accept the premium and excess proposed in the earlier broker email.',
            'figure_source' => 'Would you be happy with £1889 inc IPT with a £1,000 excess?',
            'acceptance_source' => 'yep, go for it',
            'options' => [[
                'insurer_premium' => '1889.00',
                'ipt_treatment' => 'included',
                'ipt_amount' => '99.00',
                'total_excess' => '1000.00',
                'compulsory_excess' => '1000.00',
                'cover_type' => 'comprehensive',
            ]],
        ]);
        $message = MailboxMessage::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'microsoft_mailbox_connection_id' => MicrosoftMailboxConnection::withoutGlobalScopes()->where('brand_id', $brand->id)->firstOrFail()->id,
            'graph_message_id' => 'graph-forward',
            'from_address' => 'david.gay@sbgl.co.uk',
            'subject' => 'RE: Private Car Quotation Request - SMB — '.$quotation->reference,
            'body_text' => $body,
            'received_at' => now(),
            'match_status' => 'linked',
            'sender_verified' => true,
            'quotation_id' => $quotation->id,
            'underwriter_submission_id' => $submission->id,
        ]);

        $result = app(InsurerResponseExtractor::class)->prepare($message, $manager);

        $extraction = $result['extraction'];
        $this->assertInstanceOf(InsurerResponseExtraction::class, $extraction);
        $this->assertSame('quoted', $extraction->response_type);
        $this->assertSame('accepted_proposal', $extraction->basis);
        $this->assertTrue($extraction->historical);
        $this->assertNull($extraction->firmness);
        $this->assertSame('1889.00', $extraction->options[0]['insurer_premium']);
        $this->assertSame('included', $extraction->options[0]['ipt_treatment']);
        $this->assertNull($extraction->options[0]['ipt_amount']);
        $this->assertSame('1000.00', $extraction->options[0]['total_excess']);
        $this->assertNull($extraction->options[0]['compulsory_excess']);
        $this->assertNull($extraction->options[0]['cover_type']);
        $this->assertSame('The latest reply appears to accept the premium and excess proposed in the earlier broker email.', $extraction->explanation);
        $this->assertStringNotContainsString('1406', (string) json_encode($extraction->options));
        $this->assertContains('Historical conversation — Not a verified current insurer offer', $extraction->warnings);
        $this->assertSame(0, UnderwriterResponse::query()->count());
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('Historical conversation — Not a verified current insurer offer')
            ->assertSee('Quoted / Accepted proposed terms')
            ->assertSee('value="1889.00"', false)
            ->assertDontSee('value="1406.00"', false);
    }

    public function test_the_review_form_prefills_the_reading_and_saves_an_edited_quote(): void
    {
        [$brand, $manager, $quotation, $submission, $connection, $entry] = $this->workspace();
        $version = $quotation->latestVersion;
        $this->assertNotNull($version);
        InsurerQuoteSelection::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $version->id,
            'insurer_name' => 'ERS',
            'annual_premium' => '600.00',
            'excess' => '250.00',
            'snapshot' => ['source' => 'direct', 'insurer_name' => 'ERS', 'total' => '600.00'],
            'selected_by' => $manager->id,
            'selected_at' => now(),
        ]);
        $this->approveAi();
        $this->fakeModel($this->offer());
        $message = $this->arrive($connection, $quotation, $entry, 'david.gay@sbgl.co.uk', 'We can offer comprehensive cover for £500 including IPT, with a £350 total excess. Our reference is SMB12345.');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('value="500.00"', false)
            ->assertSee('value="350.00"', false)
            ->assertSee('value="comprehensive" selected', false)
            ->assertSee('Approve & Save Response')
            ->assertDontSee('Accept AI Extraction');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.manual', $message), [
                'intent' => 'approve',
                'status' => 'quoted',
                'premium' => '475.00',
                'ipt_treatment' => 'included',
                'cover_type' => 'comprehensive',
                'total_excess' => '350.00',
                'underwriter_reference' => 'SMB12345',
                'terms_checked' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'The insurer response was recorded. The selected insurer was not changed and cover was not bound.');

        $response = UnderwriterResponse::query()->firstOrFail();
        $this->assertSame('475.00', $response->premium);
        $this->assertSame('350.00', $response->total_excess);
        $this->assertSame('comprehensive', $response->cover_type);
        $this->assertTrue($response->ipt_included);
        $this->assertSame($manager->id, $response->recorded_by);
        $this->assertSame('quoted', $submission->fresh()->status->value);
        $this->assertSame('ERS', InsurerQuoteSelection::query()->firstOrFail()->insurer_name);
        $this->assertSame('600.00', InsurerQuoteSelection::query()->firstOrFail()->annual_premium);
        $this->assertSame(0, InsurancePolicy::query()->count());
        $this->assertSame(1, Activity::query()->where('event', 'submission.response')->count());
        $row = collect(app(QuotationSourcing::class)->present($quotation->fresh(), $manager)['comparison'])
            ->first(fn (array $item): bool => $item['source'] === 'Direct' && $item['status'] === 'Quoted');
        $this->assertIsArray($row);
        $this->assertSame('Somerset Bridge', $row['insurer']);
        $this->assertSame(475.0, $row['premium']);
        $this->assertSame('350.00', (string) $row['excess']);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.manual', $message), [
                'intent' => 'approve',
                'status' => 'quoted',
                'premium' => '480.00',
                'cover_type' => 'comprehensive',
                'terms_checked' => '1',
            ])
            ->assertSessionHasErrors('status');
        $this->assertSame(1, UnderwriterResponse::query()->count());
    }

    public function test_cover_aliases_are_stored_as_catalogue_values(): void
    {
        [$brand, $manager, $quotation, , $connection, $entry] = $this->workspace();
        $this->approveAi();
        $cases = [
            ['We can offer fully comp cover for £510 including IPT and a £200 excess.', 'Comp', '510.00', 'comprehensive'],
            ['We can offer TPFT cover for £520 including IPT and a £200 excess.', 'TPFT', '520.00', 'third_party_fire_theft'],
            ['We can offer TPO cover for £530 including IPT and a £200 excess.', 'TPO', '530.00', 'third_party'],
        ];

        foreach ($cases as [$body, $said, $premium, $stored]) {
            $this->fakeModel([
                'response_type' => 'quoted',
                'firmness' => 'firm',
                'basis' => 'explicit_premium',
                'figure_source' => $body,
                'acceptance_source' => $body,
                'options' => [[
                    'insurer_premium' => $premium,
                    'ipt_treatment' => 'included',
                    'cover_type' => $said,
                    'total_excess' => '200.00',
                ]],
            ]);
            $message = $this->arrive($connection, $quotation, $entry, 'david.gay@sbgl.co.uk', $body);

            $this->assertSame($stored, $message->responseExtraction?->options[0]['cover_type']);
            $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
                ->post(route('integrations.microsoft.manual', $message), [
                    'intent' => 'approve',
                    'status' => 'quoted',
                    'premium' => $premium,
                    'cover_type' => $said,
                    'total_excess' => '200.00',
                    'terms_checked' => '1',
                ])
                ->assertRedirect();
            $this->assertSame($stored, UnderwriterResponse::query()->where('mailbox_message_id', $message->id)->firstOrFail()->cover_type);
        }
    }

    public function test_a_historical_reading_can_be_drafted_and_needs_a_current_check_to_approve(): void
    {
        [$brand, $manager, $quotation, $submission] = $this->workspace();
        $this->approveAi();
        $body = "Morning Joe, yep, go for it.\nFrom: Joe Drein\nSent: Thursday, 16 November 2017 17:32\nWould you be happy with £1889 inc IPT with a £1,000 excess?";
        $this->fakeModel([
            'response_type' => 'quoted',
            'firmness' => 'firm',
            'basis' => 'accepted_proposal',
            'figure_source' => 'Would you be happy with £1889 inc IPT with a £1,000 excess?',
            'acceptance_source' => 'yep, go for it',
            'options' => [[
                'insurer_premium' => '1889.00',
                'ipt_treatment' => 'included',
                'total_excess' => '1000.00',
                'insurer_reference' => '3004',
            ]],
        ]);
        $message = MailboxMessage::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'microsoft_mailbox_connection_id' => MicrosoftMailboxConnection::withoutGlobalScopes()->where('brand_id', $brand->id)->firstOrFail()->id,
            'graph_message_id' => 'graph-form-historical',
            'from_address' => 'stranger@example.com',
            'subject' => 'RE: 3004 Private Car — '.$quotation->reference,
            'body_text' => $body,
            'received_at' => now(),
            'match_status' => 'linked',
            'sender_verified' => false,
            'quotation_id' => $quotation->id,
            'underwriter_submission_id' => $submission->id,
        ]);
        app(InsurerResponseExtractor::class)->prepare($message, $manager);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('value="1889.00"', false)
            ->assertSee('value="1000.00"', false)
            ->assertSee('Choose cover type')
            ->assertSee('Historical reference 3004')
            ->assertDontSee('value="3004"', false);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.manual', $message), [
                'intent' => 'draft',
                'status' => 'quoted',
                'premium' => '1889.00',
                'ipt_treatment' => 'included',
                'total_excess' => '1000.00',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'The reading was saved as a draft. No insurer quotation was created.');
        $this->assertSame(0, UnderwriterResponse::query()->count());
        $this->assertSame('pending_review', $message->responseExtraction()->firstOrFail()->status->value);
        $this->assertSame($manager->id, $message->responseExtraction()->firstOrFail()->edited_by);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.manual', $message), [
                'intent' => 'approve',
                'status' => 'quoted',
                'premium' => '1889.00',
                'cover_type' => 'Comp',
                'total_excess' => '1000.00',
                'terms_checked' => '1',
            ])
            ->assertSessionHasErrors('verification_evidence');
        $this->assertSame(0, UnderwriterResponse::query()->count());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.manual', $message), [
                'intent' => 'approve',
                'status' => 'quoted',
                'premium' => '1889.00',
                'ipt_treatment' => 'included',
                'cover_type' => 'Comp',
                'total_excess' => '1000.00',
                'terms_checked' => '1',
                'current_offer_verified' => '1',
            ])
            ->assertRedirect();

        $response = UnderwriterResponse::query()->firstOrFail();
        $this->assertSame('1889.00', $response->premium);
        $this->assertSame('1000.00', $response->total_excess);
        $this->assertSame('comprehensive', $response->cover_type);
        $this->assertTrue($response->ipt_included);
        $this->assertNull($response->underwriter_reference);
        $this->assertStringContainsString('Alex Morgan confirmed the current offer', (string) $response->notes);
        $this->assertSame(0, InsurancePolicy::query()->count());
        $this->assertSame(0, InsurerQuoteSelection::query()->count());
    }

    public function test_an_unverified_sender_records_the_agent_without_a_typed_note(): void
    {
        [$brand, $manager, $quotation, , $connection, $entry] = $this->workspace();
        $this->approveAi();
        $this->fakeModel($this->offer());
        $message = $this->arrive($connection, $quotation, $entry, 'stranger@example.com', 'We can offer comprehensive cover for £500 including IPT, with a £350 total excess. Our reference is SMB12345.');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.manual', $message), [
                'intent' => 'approve',
                'status' => 'quoted',
                'premium' => '500.00',
                'cover_type' => 'comprehensive',
                'total_excess' => '350.00',
                'terms_checked' => '1',
            ])
            ->assertSessionHasErrors('verification_evidence');
        $this->assertSame(0, UnderwriterResponse::query()->count());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.manual', $message), [
                'intent' => 'approve',
                'status' => 'quoted',
                'premium' => '500.00',
                'cover_type' => 'comprehensive',
                'total_excess' => '350.00',
                'terms_checked' => '1',
                'insurer_verified' => '1',
            ])
            ->assertRedirect();

        $response = UnderwriterResponse::query()->firstOrFail();
        $this->assertSame('agent_verified', $response->verification);
        $this->assertStringContainsString('Alex Morgan confirmed the current offer', (string) $response->notes);
        $this->assertSame(0, InsurancePolicy::query()->count());
    }

    public function test_a_declined_form_does_not_store_a_premium(): void
    {
        [$brand, $manager, $quotation, $submission, $connection, $entry] = $this->workspace();
        $this->approveAi();
        $this->fakeModel([
            'response_type' => 'declined',
            'options' => [[
                'insurer_premium' => '500.00',
            ]],
        ]);
        $message = $this->arrive($connection, $quotation, $entry, 'david.gay@sbgl.co.uk', 'We have to decline this risk.');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.manual', $message), [
                'intent' => 'approve',
                'status' => 'declined',
                'premium' => '500.00',
                'cover_type' => 'comprehensive',
                'terms_checked' => '1',
            ])
            ->assertRedirect();

        $response = UnderwriterResponse::query()->firstOrFail();
        $this->assertNull($response->premium);
        $this->assertSame('declined', $response->status->value);
        $this->assertSame('declined', $submission->fresh()->status->value);
        $row = collect(app(QuotationSourcing::class)->present($quotation->fresh(), $manager)['comparison'])
            ->first(fn (array $item): bool => $item['source'] === 'Direct' && $item['insurer'] === 'Somerset Bridge');
        $this->assertIsArray($row);
        $this->assertSame('Declined', $row['status']);
        $this->assertNull($row['premium']);
        $this->assertSame(0, InsurancePolicy::query()->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function offer(): array
    {
        return [
            'response_type' => 'quoted',
            'firmness' => 'firm',
            'options' => [[
                'label' => 'Comprehensive',
                'insurer_premium' => '500.00',
                'ipt_treatment' => 'included',
                'cover_type' => 'comprehensive',
                'total_excess' => '350.00',
                'insurer_reference' => 'SMB12345',
            ]],
        ];
    }

    private function arrive(MicrosoftMailboxConnection $connection, Quotation $quotation, InsurerMatrixEntry $entry, string $from, string $body): MailboxMessage
    {
        $message = MailboxMessage::withoutGlobalScopes()->create([
            'brand_id' => $connection->brand_id,
            'microsoft_mailbox_connection_id' => $connection->id,
            'graph_message_id' => 'graph-'.md5($from.$body),
            'from_address' => $from,
            'subject' => 'RE: Private Car Quotation Request - SMB — '.$quotation->reference,
            'body_text' => $body,
            'received_at' => now(),
            'match_status' => 'suggested',
            'match_basis' => 'subject',
            'sender_verified' => strtolower($from) === 'david.gay@sbgl.co.uk',
            'suggested_quotation_id' => $quotation->id,
            'suggested_insurer_matrix_entry_id' => $entry->id,
        ]);
        app(MailboxReplyFiler::class)->fileAutomatic($connection, $message, app(Microsoft365MailboxService::class));

        return $message->fresh(['responseExtraction', 'task']);
    }

    private function approveAi(): void
    {
        config([
            'eolas_ai.enabled' => true,
            'eolas_ai.provider_approved' => true,
            'eolas_ai.api_key' => 'test-key',
            'eolas_ai.base_url' => 'https://api.openai.com/v1',
            'eolas_ai.transmit' => 'aggregates',
            'eolas_ai.approved_categories' => ['insurer_response_extraction'],
            'eolas_ai.permitted_brands' => ['HBR'],
            'eolas_ai.emergency_stop' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fakeModel(array $payload): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode($payload)]]],
                'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 20],
            ]),
        ]);
    }

    /**
     * @return array{Brand, User, Quotation, UnderwriterSubmission, MicrosoftMailboxConnection, InsurerMatrixEntry}
     */
    private function workspace(): array
    {
        [$brand, $manager, $quotation, $submission] = $this->linked();
        $entry = InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => 'Somerset Bridge',
            'insurer_label' => 'Somerset Bridge',
            'email_code' => 'SMB',
            'contact_emails' => 'david.gay@sbgl.co.uk',
            'source_key' => 'hbr:private_car:smb-review',
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
        $connection = MicrosoftMailboxConnection::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'mailbox' => 'joe.drein@allsportinsurance.co.uk',
            'tenant_id' => 'contoso-tenant',
            'microsoft_user_id' => 'mailbox-review',
            'access_token' => 'stored-access',
            'refresh_token' => 'stored-refresh',
            'access_token_expires_at' => now()->addHour(),
            'status' => 'connected',
            'connected_by' => $manager->id,
        ]);

        return [$brand, $manager, $quotation, $submission, $connection, $entry];
    }

    /**
     * @return array{Brand, User, Quotation, UnderwriterSubmission}
     */
    private function linked(): array
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = User::factory()->create([
            'name' => 'Alex Morgan',
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $role = Role::query()->where('slug', 'super-administrator')->firstOrFail();
        $manager->brands()->attach($brand->id, ['is_default' => true]);
        $manager->roles()->attach($role->id, ['brand_scope' => $brand->id]);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => 'joe.review@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'joe.review@example.com'))->firstOrFail();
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
            'status' => UnderwriterSubmissionStatus::AwaitingResponse,
            'subject' => 'Private Car Quotation Request',
            'body' => 'Draft',
            'presentation' => [],
            'missing' => [],
        ]);
        Context::add('brand_id', $brand->id);

        return [$brand, $manager, $quotation->fresh(), $submission];
    }
}

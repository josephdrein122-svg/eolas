<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Brand;
use App\Models\EmailMessage;
use App\Models\InsurancePolicy;
use App\Models\InsurerMatrixEntry;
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
use App\Services\Microsoft\MailboxMessageMatcher;
use App\Services\Microsoft\MailboxReplyFiler;
use App\Services\Microsoft\Microsoft365MailboxService;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SubjectMatchFilingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-18 11:05:00');
        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
            InsuranceCatalogueSeeder::class,
        ]);
        Mail::fake();
        Http::preventStrayRequests();
    }

    public function test_an_unknown_sender_with_a_valid_code_and_reference_is_filed_on_the_enquiry(): void
    {
        [$brand, $manager, $quotation, $connection] = $this->workspace();
        $entry = $this->entry($brand, 'Somerset Bridge', 'SMB', 'david.gay@sbgl.co.uk');
        $submission = $this->enquiry($brand, $quotation, $manager, 'Somerset Bridge', 'david.gay@sbgl.co.uk', UnderwriterSubmissionStatus::Draft);
        $ers = $this->enquiry($brand, $quotation, $manager, 'ERS', 'quotes@ers.example', UnderwriterSubmissionStatus::Quoted);
        $message = $this->file($connection, 'stored-1', 'joe.drein@bespokehub.co.uk', 'RE: Private Car Quotation Request - SMB — QTE-ASI-000046', 'Please see the reply.');

        $this->assertSame('linked', $message->match_status);
        $this->assertSame('subject', $message->match_basis);
        $this->assertFalse($message->senderIsVerified());
        $this->assertSame($quotation->id, $message->quotation_id);
        $this->assertSame($entry->id, $message->insurer_matrix_entry_id);
        $this->assertSame($submission->id, $message->underwriter_submission_id);
        $this->assertSame('joe.drein@bespokehub.co.uk', $message->from_address);
        $this->assertSame(UnderwriterSubmissionStatus::ResponseReceived, $submission->fresh()->status);
        $this->assertSame(UnderwriterSubmissionStatus::Quoted, $ers->fresh()->status);
        $this->assertSame('david.gay@sbgl.co.uk', $entry->fresh()->contact_emails);
        $this->assertSame(0, DB::table('insurer_quote_recipients')->where('email', 'joe.drein@bespokehub.co.uk')->count());
        $this->assertSame(1, EmailMessage::query()->count());
        $this->assertSame(0, UnderwriterResponse::query()->count());
        $this->assertSame(0, DB::table('insurer_quote_confirmations')->count());
        $this->assertSame(0, InsurancePolicy::query()->count());

        $task = Task::query()->findOrFail($message->task_id);
        $this->assertSame('Unverified sender — Somerset Bridge response — QTE-ASI-000046', $task->title);
        $this->assertSame(TaskStatus::Open, $task->status);
        $this->assertSame(1, Task::query()->where('title', $task->title)->count());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('Direct underwriter enquiries')
            ->assertSee('Somerset Bridge')
            ->assertSee('Response received — Awaiting review')
            ->assertSee('1 incoming email')
            ->assertSee('Sender not recognised — check the original email before accepting.')
            ->assertDontSee('status-pill is-review">Sender unverified', false)
            ->assertSee('Review response')
            ->assertSee('status-pill is-review', false);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('joe.drein@bespokehub.co.uk')
            ->assertSee('Sender not recognised — check the original email before accepting.')
            ->assertSee('RE: Private Car Quotation Request - SMB — QTE-ASI-000046');
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('tasks.index'))
            ->assertOk()
            ->assertSee('Unverified sender — Somerset Bridge response — QTE-ASI-000046');
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('tasks.show', $task))
            ->assertOk()
            ->assertSee('Sender not recognised — check the original email before accepting.');

        app(MailboxReplyFiler::class)->reprocessStored($connection, app(Microsoft365MailboxService::class));
        $this->assertSame(1, MailboxMessage::withoutGlobalScopes()->count());
        $this->assertSame(1, EmailMessage::query()->count());
        $this->assertSame(1, Task::query()->count());
    }

    public function test_smb_matches_somerset_bridge_and_mks_matches_markerstudy(): void
    {
        [$brand, $manager, $quotation, $connection] = $this->workspace();
        $somerset = $this->entry($brand, 'Somerset Bridge', 'SMB', 'david.gay@sbgl.co.uk');
        $markerstudy = $this->entry($brand, 'Markerstudy', 'MKS', 'quotes@markerstudy.com');
        $somersetEnquiry = $this->enquiry($brand, $quotation, $manager, 'Somerset Bridge', 'david.gay@sbgl.co.uk', UnderwriterSubmissionStatus::AwaitingResponse);
        $markerstudyEnquiry = $this->enquiry($brand, $quotation, $manager, 'Markerstudy', 'quotes@markerstudy.com', UnderwriterSubmissionStatus::AwaitingResponse);

        $smb = $this->file($connection, 'smb-reply', 'colleague@sbgl.co.uk', 'Re: Private Car Quotation Request - SMB — QTE-ASI-000046', 'Passed to a colleague.');
        $mks = $this->file($connection, 'mks-reply', 'quotes@markerstudy.com', 'FW: Private Car Quotation Request - MKS — QTE-ASI-000046', 'Markerstudy reply.');

        $this->assertSame($somerset->id, $smb->insurer_matrix_entry_id);
        $this->assertSame($somersetEnquiry->id, $smb->underwriter_submission_id);
        $this->assertFalse($smb->senderIsVerified());
        $this->assertSame($markerstudy->id, $mks->insurer_matrix_entry_id);
        $this->assertSame($markerstudyEnquiry->id, $mks->underwriter_submission_id);
        $this->assertTrue($mks->senderIsVerified());
        $this->assertSame('Markerstudy response received — QTE-ASI-000046', Task::query()->findOrFail($mks->task_id)->title);
        $this->assertSame(2, EmailMessage::query()->count());
    }

    public function test_invalid_missing_cross_brand_and_ambiguous_subjects_are_not_guessed(): void
    {
        [$brand, $manager, $quotation, $connection] = $this->workspace();
        $this->entry($brand, 'Somerset Bridge', 'SMB', 'david.gay@sbgl.co.uk');
        $submission = $this->enquiry($brand, $quotation, $manager, 'Somerset Bridge', 'david.gay@sbgl.co.uk', UnderwriterSubmissionStatus::Draft);
        $this->enquiry($brand, $quotation, $manager, 'Somerset Bridge', 'enquiries@platoinsurance.co.uk', UnderwriterSubmissionStatus::Draft, $submission->underwriter_organisation_id);
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $rivieraConnection = $this->connection($riviera, $manager, 'riviera-user');

        $invalid = $this->classify($connection, 'bad-code', 'RE: Private Car Quotation Request - ZZZ — QTE-ASI-000046');
        $missing = $this->classify($connection, 'missing-quote', 'RE: Private Car Quotation Request - SMB — QTE-ASI-999999');
        $ambiguous = $this->classify($connection, 'two-enquiries', 'RE: Private Car Quotation Request - SMB — QTE-ASI-000046');
        $otherBrand = $this->classify($rivieraConnection, 'riviera-mail', 'RE: Private Car Quotation Request - SMB — QTE-ASI-000046');
        $plain = $this->classify($connection, 'plain-mail', 'Please call me about this car');

        foreach ([$invalid, $missing, $ambiguous, $otherBrand, $plain] as $message) {
            $this->assertNull($message->quotation_id);
            $this->assertNull($message->suggested_quotation_id);
            $this->assertNull($message->suggested_insurer_matrix_entry_id);
            $this->assertNull($message->email_message_id);
            $this->assertNull($message->task_id);
            $this->assertNotSame('linked', $message->match_status);
        }

        $this->assertSame('ambiguous', $ambiguous->match_status);
        $this->assertSame('unmatched', $otherBrand->match_status);
        $this->assertSame(UnderwriterSubmissionStatus::Draft, $submission->fresh()->status);
        $this->assertSame(0, EmailMessage::query()->count());
        $this->assertSame(0, Task::query()->count());
    }

    public function test_common_reply_and_forward_prefixes_match_the_same_quotation(): void
    {
        $matcher = app(MailboxMessageMatcher::class);
        $subjects = [
            'RE: Private Car Quotation Request - SMB — QTE-ASI-000046',
            'Re: Private Car Quotation Request - SMB - QTE-ASI-000046',
            'FW: Private Car Quotation Request: SMB QTE-ASI-000046',
            'FWD: Private Car Quotation Request — SMB — QTE-ASI-000046',
            'Private Car Quotation Request   -   smb   —   QTE-asi-000046',
        ];

        foreach ($subjects as $subject) {
            $parsed = $matcher->subject($subject);
            $this->assertSame('SMB', $parsed['code'] ?? null, $subject);
            $this->assertSame('QTE-ASI-000046', $parsed['reference'] ?? null, $subject);
        }

        $this->assertNull($matcher->subject('RE: Hello'));
        $this->assertNull($matcher->subject('Private Car Quotation Request - SMB'));
        $this->assertNull($matcher->subject('Private Car Quotation Request - SMB1 — QTE-ASI-000046'));

        [$brand, $manager, $quotation, $connection] = $this->workspace();
        $this->entry($brand, 'Somerset Bridge', 'SMB', 'david.gay@sbgl.co.uk');
        $submission = $this->enquiry($brand, $quotation, $manager, 'Somerset Bridge', 'david.gay@sbgl.co.uk', UnderwriterSubmissionStatus::AwaitingResponse);
        $message = $this->file($connection, 'forwarded', 'desk@sbgl.co.uk', 'FWD: Private Car Quotation Request — SMB — QTE-ASI-000046', 'Forwarded to the desk.');

        $this->assertSame($submission->id, $message->underwriter_submission_id);
        $this->assertSame('linked', $message->match_status);
    }

    public function test_quoted_declined_and_more_information_stay_pending_until_an_agent_approves(): void
    {
        [$brand, $manager, $quotation, $connection] = $this->workspace();
        $this->entry($brand, 'Somerset Bridge', 'SMB', 'david.gay@sbgl.co.uk');
        $submission = $this->enquiry($brand, $quotation, $manager, 'Somerset Bridge', 'david.gay@sbgl.co.uk', UnderwriterSubmissionStatus::AwaitingResponse);
        $this->approveAi();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::sequence()
                ->push($this->model(['response_type' => 'quoted', 'firmness' => 'firm', 'options' => [[
                    'insurer_premium' => '600.00',
                    'ipt_amount' => '64.80',
                    'insurer_fee' => '25.00',
                    'annual_total' => '625.00',
                    'cover_type' => 'comprehensive',
                ]]]))
                ->push($this->model(['response_type' => 'declined', 'firmness' => null, 'options' => [], 'decline_reason' => 'Claims history']))
                ->push($this->model(['response_type' => 'information_requested', 'firmness' => null, 'options' => [], 'requirements' => 'Driving licence'])),
        ]);

        $quoted = $this->file($connection, 'quoted-mail', 'stranger@example.com', 'RE: Private Car Quotation Request - SMB — QTE-ASI-000046', 'We are pleased to quote comprehensive cover. Premium £600.00.');
        $declined = $this->file($connection, 'declined-mail', 'stranger@example.com', 'RE: Private Car Quotation Request - SMB — QTE-ASI-000046', 'We are unable to quote because of the claims history.');
        $information = $this->file($connection, 'information-mail', 'stranger@example.com', 'RE: Private Car Quotation Request - SMB — QTE-ASI-000046', 'Please provide the driving licence.');

        $this->assertSame('quoted', $quoted->responseExtraction?->response_type);
        $this->assertSame('pending_review', $quoted->responseExtraction?->status->value);
        $this->assertTrue($quoted->responseExtraction?->unverified_sender);
        $this->assertSame('600.00', $quoted->responseExtraction?->options[0]['insurer_premium'] ?? null);
        $this->assertSame('declined', $declined->responseExtraction?->response_type);
        $this->assertSame('information_requested', $information->responseExtraction?->response_type);
        $this->assertSame('Somerset Bridge needs more information — QTE-ASI-000046', Task::query()->findOrFail($information->task_id)->title);
        $this->assertSame(UnderwriterSubmissionStatus::ResponseReceived, $submission->fresh()->status);
        $this->assertSame(0, UnderwriterResponse::query()->count());
        $this->assertSame(3, Task::query()->count());
        $this->assertSame(3, EmailMessage::query()->count());
        $this->assertTrue(Task::query()->whereKey($quoted->task_id)->where('status', TaskStatus::Open)->exists());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $quoted), [
                'decision' => 'quoted',
                'firmness' => 'firm',
                'terms_checked' => '1',
                'review_notes' => 'Checked against the reply.',
                'options' => [[
                    'label' => 'Comprehensive',
                    'insurer_premium' => '600.00',
                    'ipt_treatment' => 'included',
                    'ipt_amount' => '64.80',
                    'cover_type' => 'comprehensive',
                ]],
            ])
            ->assertSessionHasErrors('verification_evidence');

        $this->assertSame(0, UnderwriterResponse::query()->count());
        $this->assertSame(0, DB::table('insurer_quote_confirmations')->count());
        $this->assertSame(UnderwriterSubmissionStatus::ResponseReceived, $submission->fresh()->status);
        $this->assertSame(TaskStatus::Open, Task::query()->findOrFail($quoted->task_id)->status);
    }

    public function test_stored_unmatched_messages_are_reprocessed_once_and_a_repeat_sync_does_not_duplicate_them(): void
    {
        [$brand, $manager, $quotation, $connection] = $this->workspace();
        $this->entry($brand, 'Somerset Bridge', 'SMB', 'david.gay@sbgl.co.uk');
        $submission = $this->enquiry($brand, $quotation, $manager, 'Somerset Bridge', 'david.gay@sbgl.co.uk', UnderwriterSubmissionStatus::Draft);
        $subjects = 'RE: Private Car Quotation Request - SMB — QTE-ASI-000046';

        foreach (['hist-1', 'hist-2', 'hist-3'] as $id) {
            $this->stored($connection, $id, 'joe.drein@bespokehub.co.uk', $subjects, 'Stored reply '.$id);
        }

        $this->artisan('mailbox:rematch')->assertSuccessful();
        $this->artisan('mailbox:rematch')->assertSuccessful();

        $messages = MailboxMessage::withoutGlobalScopes()->orderBy('graph_message_id')->get();
        $this->assertCount(3, $messages);
        $this->assertSame(3, EmailMessage::query()->count());
        $this->assertSame(3, Task::query()->count());
        $this->assertSame(0, UnderwriterResponse::query()->count());
        $this->assertSame(0, InsurerResponseExtraction::query()->count());

        foreach ($messages as $message) {
            $this->assertSame('linked', $message->match_status);
            $this->assertFalse($message->senderIsVerified());
            $this->assertSame($submission->id, $message->underwriter_submission_id);
            $this->assertSame('joe.drein@bespokehub.co.uk', $message->from_address);
        }

        $this->assertSame(UnderwriterSubmissionStatus::ResponseReceived, $submission->fresh()->status);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.microsoft.com/*' => Http::response([
                'value' => array_map(fn (string $id): array => [
                    'id' => $id,
                    'internetMessageId' => '<'.$id.'@example.test>',
                    'conversationId' => 'conv-'.$id,
                    'subject' => $subjects,
                    'from' => ['emailAddress' => ['name' => 'Joe', 'address' => 'joe.drein@bespokehub.co.uk']],
                    'toRecipients' => [],
                    'ccRecipients' => [],
                    'receivedDateTime' => '2026-11-18T11:05:55Z',
                    'body' => ['contentType' => 'text', 'content' => 'Stored reply'],
                    'hasAttachments' => false,
                ], ['hist-1', 'hist-2', 'hist-3']),
                '@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages/delta?$deltatoken=again',
            ]),
        ]);

        app(Microsoft365MailboxService::class)->synchronise($connection->fresh());

        $this->assertSame(3, MailboxMessage::withoutGlobalScopes()->count());
        $this->assertSame(3, EmailMessage::query()->count());
        $this->assertSame(3, Task::query()->count());
        $this->assertSame(0, UnderwriterResponse::query()->count());
        Mail::assertNothingSent();
    }

    public function test_manual_linking_and_record_response_still_work(): void
    {
        [$brand, $manager, $quotation, $connection] = $this->workspace();
        $this->entry($brand, 'Somerset Bridge', 'SMB', 'david.gay@sbgl.co.uk');
        $submission = $this->enquiry($brand, $quotation, $manager, 'Somerset Bridge', 'david.gay@sbgl.co.uk', UnderwriterSubmissionStatus::Draft);
        $message = $this->classify($connection, 'manual-mail', 'Please call me about this car');

        $this->assertSame('unmatched', $message->match_status);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.link', $message), [
                'reference' => 'QTE-ASI-000046',
                'underwriter_submission_id' => $submission->id,
                'reason' => 'The sender rang the office.',
            ])
            ->assertRedirect();

        $message->refresh();
        $this->assertSame('manual', $message->match_status);
        $this->assertFalse($message->senderIsVerified());
        $this->assertSame(UnderwriterSubmissionStatus::Draft, $submission->fresh()->status);
        $this->assertSame('Unverified sender — Review required — Somerset Bridge — QTE-ASI-000046', Task::query()->findOrFail($message->task_id)->title);

        $submission->update(['submitted_on' => now()->toDateString()]);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('quotations.submissions.responses', [$quotation, $submission]), [
                'status' => 'quoted',
                'insurer_name' => 'Somerset Bridge',
                'premium' => '610.00',
                'cover_type' => 'comprehensive',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Response recorded. The earlier response was kept.');

        $response = UnderwriterResponse::query()->firstOrFail();
        $this->assertSame('610.00', $response->premium);
        $this->assertNull($response->mailbox_message_id);
        $this->assertSame(UnderwriterSubmissionStatus::Quoted, $submission->fresh()->status);
        $this->assertSame(1, EmailMessage::query()->count());
        Mail::assertNothingSent();
    }

    /**
     * @return array{0: Brand, 1: User, 2: Quotation, 3: MicrosoftMailboxConnection}
     */
    private function workspace(): array
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->manager($brand);
        $quotation = $this->quotation($manager);
        $quotation->forceFill(['reference' => 'QTE-ASI-000046'])->save();

        return [$brand, $manager, $quotation->fresh(), $this->connection($brand, $manager, 'mailbox-user')];
    }

    private function file(MicrosoftMailboxConnection $connection, string $id, string $from, string $subject, string $body): MailboxMessage
    {
        $message = $this->stored($connection, $id, $from, $subject, $body);
        app(MailboxMessageMatcher::class)->classify($connection, $message);
        app(MailboxReplyFiler::class)->fileAutomatic($connection, $message->fresh(), app(Microsoft365MailboxService::class));

        return $message->fresh(['responseExtraction', 'task']);
    }

    private function classify(MicrosoftMailboxConnection $connection, string $id, string $subject): MailboxMessage
    {
        $message = $this->stored($connection, $id, 'joe.drein@bespokehub.co.uk', $subject, 'Stored reply');
        app(MailboxMessageMatcher::class)->classify($connection, $message);

        return $message->fresh();
    }

    private function stored(MicrosoftMailboxConnection $connection, string $id, string $from, string $subject, string $body): MailboxMessage
    {
        return MailboxMessage::withoutGlobalScopes()->create([
            'brand_id' => $connection->brand_id,
            'microsoft_mailbox_connection_id' => $connection->id,
            'graph_message_id' => $id,
            'internet_message_id' => '<'.$id.'@example.test>',
            'from_name' => 'Joe Drein',
            'from_address' => $from,
            'subject' => $subject,
            'body_text' => $body,
            'received_at' => now(),
            'match_status' => 'unmatched',
        ]);
    }

    private function entry(Brand $brand, string $name, string $code, string $email): InsurerMatrixEntry
    {
        return InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => $name,
            'insurer_label' => $name,
            'email_code' => $code,
            'contact_emails' => $email,
            'source_key' => 'hbr:private_car:'.strtolower($code),
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
    }

    private function enquiry(Brand $brand, Quotation $quotation, User $agent, string $name, string $email, UnderwriterSubmissionStatus $status, ?string $organisationId = null): UnderwriterSubmission
    {
        if ($organisationId === null) {
            $organisationId = UnderwriterOrganisation::query()->create([
                'brand_id' => $brand->id,
                'name' => $name,
                'kind' => 'insurer',
                'information_source' => 'test',
                'status' => 'active',
            ])->id;
        }

        return UnderwriterSubmission::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'underwriter_organisation_id' => $organisationId,
            'assigned_user_id' => $agent->id,
            'created_by' => $agent->id,
            'recipient_email' => $email,
            'status' => $status,
            'subject' => 'Private Car Quotation Request',
            'body' => 'Draft',
            'presentation' => [],
            'missing' => [],
        ]);
    }

    private function connection(Brand $brand, User $manager, string $microsoftUser): MicrosoftMailboxConnection
    {
        return MicrosoftMailboxConnection::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'mailbox' => 'joe.drein@allsportinsurance.co.uk',
            'tenant_id' => 'contoso-tenant',
            'microsoft_user_id' => $microsoftUser,
            'access_token' => 'stored-access',
            'refresh_token' => 'stored-refresh',
            'access_token_expires_at' => now()->addHour(),
            'status' => 'connected',
            'connected_by' => $manager->id,
        ]);
    }

    private function quotation(User $agent): Quotation
    {
        $this->actingAs($agent)->withSession(['brand_id' => Brand::query()->where('code', 'HBR')->firstOrFail()->id])->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => 'joe.subject@example.com',
        ])->assertRedirect();

        return Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'joe.subject@example.com'))->firstOrFail();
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
     * @return array<string, mixed>
     */
    private function model(array $payload): array
    {
        return [
            'choices' => [['message' => ['content' => json_encode($payload)]]],
            'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 20],
        ];
    }
}

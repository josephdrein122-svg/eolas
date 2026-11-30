<?php

namespace Tests\Feature;

use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\Document;
use App\Models\EmailMessage;
use App\Models\InsurerMatrixEntry;
use App\Models\MailboxMessage;
use App\Models\MicrosoftMailboxConnection;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Task;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Microsoft\MailboxMessageMatcher;
use App\Services\Microsoft\Microsoft365MailboxService;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MailboxReplyFilingTest extends TestCase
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

    public function test_smb_is_somerset_bridge_and_a_verified_reply_is_filed_once(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->manager($brand);
        $quotation = $this->quotation($manager);
        $quotation->forceFill(['reference' => 'QTE-ASI-000046'])->save();
        $markerstudy = $this->entry($brand, 'Markerstudy', 'MKS', 'quotes@markerstudy.example', 'mks');
        $somerset = $this->entry($brand, 'Somerset Bridge', 'SMB', 'david.gay@sbgl.co.uk & enquiries@platoinsurance.co.uk', 'smb');
        $submission = $this->enquiry($brand, $quotation, $manager, 'Somerset Bridge', 'david.gay@sbgl.co.uk', UnderwriterSubmissionStatus::AwaitingResponse);
        $connection = $this->connection($brand, $manager);
        $this->fakeInbox();

        app(Microsoft365MailboxService::class)->synchronise($connection);
        app(Microsoft365MailboxService::class)->synchronise($connection->fresh());

        $detected = app(MailboxMessageMatcher::class)->subject('RE: Private Car Quotation Request - SMB — QTE-ASI-000046');
        $this->assertSame('SMB', $detected['code']);
        $this->assertSame($somerset->id, InsurerMatrixEntry::query()->where('email_code', 'SMB')->firstOrFail()->id);
        $this->assertNotSame($markerstudy->id, InsurerMatrixEntry::query()->where('email_code', 'SMB')->firstOrFail()->id);

        $verified = MailboxMessage::withoutGlobalScopes()->where('graph_message_id', 'smb-verified')->firstOrFail();
        $unverified = MailboxMessage::withoutGlobalScopes()->where('graph_message_id', 'smb-test')->firstOrFail();
        $this->assertSame('linked', $verified->match_status);
        $this->assertSame($quotation->id, $verified->quotation_id);
        $this->assertSame($somerset->id, $verified->insurer_matrix_entry_id);
        $this->assertSame($submission->id, $verified->underwriter_submission_id);
        $this->assertSame(UnderwriterSubmissionStatus::ResponseReceived, $submission->fresh()->status);
        $this->assertSame('linked', $unverified->match_status);
        $this->assertFalse($unverified->senderIsVerified());
        $this->assertSame($quotation->id, $unverified->quotation_id);
        $this->assertSame($submission->id, $unverified->underwriter_submission_id);
        $this->assertSame('joe.drein@bespokehub.co.uk', $unverified->from_address);
        $this->assertNotNull($unverified->email_message_id);
        $this->assertNotNull($unverified->task_id);
        $this->assertStringContainsString('Sender unverified — Review required', (string) $unverified->review_note);
        $this->assertSame('david.gay@sbgl.co.uk & enquiries@platoinsurance.co.uk', $somerset->fresh()->contact_emails);

        $email = EmailMessage::query()->where('provider_message_id', 'smb-verified')->firstOrFail();
        $this->assertSame('inbound', $email->direction);
        $this->assertSame('microsoft_graph', $email->method);
        $this->assertSame('david.gay@sbgl.co.uk', $email->from_address);
        $this->assertSame($quotation->id, $email->conversation->quotation_id);
        $this->assertSame(1, EmailMessage::query()->where('provider_message_id', 'smb-verified')->count());

        $task = Task::query()->findOrFail($verified->task_id);
        $this->assertSame($brand->id, $task->brand_id);
        $this->assertSame($manager->id, $task->assigned_user_id);
        $this->assertSame($quotation->id, $task->quotation_id);
        $this->assertSame($submission->id, $verified->underwriter_submission_id);
        $this->assertSame('open', $task->status->value);
        $this->assertSame('Somerset Bridge response received — QTE-ASI-000046', $task->title);
        $this->assertSame(1, Task::query()->where('title', 'Somerset Bridge response received — QTE-ASI-000046')->count());
        $this->assertSame(1, Task::query()->where('title', 'Unverified sender — Somerset Bridge response — QTE-ASI-000046')->count());
        $this->assertTrue($verified->senderIsVerified());

        $document = Document::query()->firstOrFail();
        $this->assertSame($quotation->id, $document->quotation_id);
        $this->assertSame($quotation->customer_id, $document->customer_id);
        $this->assertSame('local', $document->disk);
        $this->assertTrue(Storage::disk('local')->exists($document->path));
        $this->assertSame(1, Document::query()->count());
        $this->assertSame(0, DB::table('underwriter_responses')->count());
        $this->assertSame(0, $quotation->fresh()->latestVersion->options()->count());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('documents.download', $document))
            ->assertOk();
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft'))
            ->assertOk()
            ->assertSee('Somerset Bridge')
            ->assertSee('SMB')
            ->assertSee('QTE-ASI-000046')
            ->assertSee('Sender not recognised — check the original email before accepting.')
            ->assertDontSee($document->path);
        Mail::assertNothingSent();
    }

    public function test_an_authorised_agent_can_manually_link_an_unverified_sender(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->manager($brand);
        $viewer = $this->viewer($brand);
        $quotation = $this->quotation($manager);
        $quotation->forceFill(['reference' => 'QTE-ASI-000046'])->save();
        $entry = $this->entry($brand, 'Somerset Bridge', 'SMB', 'david.gay@sbgl.co.uk', 'smb');
        $submission = $this->enquiry($brand, $quotation, $manager, 'Somerset Bridge', 'david.gay@sbgl.co.uk', UnderwriterSubmissionStatus::Draft);
        $connection = $this->connection($brand, $manager);
        Http::fake(fn () => Http::response([
            'value' => [$this->message('smb-test', 'joe.drein@bespokehub.co.uk', false, 'Hello from my own address')],
            '@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages/delta?$deltatoken=manual',
        ]));

        app(Microsoft365MailboxService::class)->synchronise($connection);
        $stored = MailboxMessage::withoutGlobalScopes()->where('graph_message_id', 'smb-test')->firstOrFail();
        $this->assertSame('unmatched', $stored->match_status);

        $this->actingAs($viewer)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.link', $stored), [
                'reference' => 'QTE-ASI-000046',
                'underwriter_submission_id' => $submission->id,
                'reason' => 'Test reply from my own address.',
            ])->assertForbidden();

        $this->actingAs($manager)->withSession(['brand_id' => $riviera->id])
            ->get(route('integrations.microsoft.message', $stored))
            ->assertNotFound();

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $stored).'?reference=QTE-ASI-000046')
            ->assertOk()
            ->assertSee('joe.drein@bespokehub.co.uk')
            ->assertSee('Link to quotation')
            ->assertSee('Somerset Bridge');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.link', $stored), [
                'reference' => 'QTE-ASI-000046',
                'underwriter_submission_id' => $submission->id,
                'reason' => 'Test reply from my own address.',
            ])->assertRedirect(route('integrations.microsoft.message', $stored));

        $stored->refresh();
        $this->assertSame('manual', $stored->match_status);
        $this->assertSame('Manually linked — Sender not verified. Test reply from my own address.', $stored->review_note);
        $this->assertSame($manager->id, $stored->linked_by);
        $this->assertSame('joe.drein@bespokehub.co.uk', $stored->from_address);
        $this->assertNotNull($stored->linked_at);
        $this->assertSame(UnderwriterSubmissionStatus::Draft, $submission->fresh()->status);
        $this->assertSame('david.gay@sbgl.co.uk', $entry->fresh()->contact_emails);
        $this->assertSame(0, DB::table('underwriter_responses')->count());

        $task = Task::query()->findOrFail($stored->task_id);
        $this->assertSame('Unverified sender — Review required — Somerset Bridge — QTE-ASI-000046', $task->title);
        $this->assertSame($brand->id, $task->brand_id);
        $this->assertNotSame($riviera->id, $task->brand_id);
        $email = EmailMessage::query()->where('provider_message_id', 'smb-test')->firstOrFail();
        $this->assertSame($quotation->id, $email->conversation->quotation_id);
        $this->assertTrue(Activity::query()->where('subject_id', $quotation->id)->where('event', 'mailbox.reply_linked')->exists());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.link', $stored), [
                'reference' => 'QTE-ASI-000046',
                'underwriter_submission_id' => $submission->id,
                'reason' => 'Test reply from my own address.',
            ])->assertRedirect();
        $this->assertSame(1, EmailMessage::query()->count());
        $this->assertSame(1, MailboxMessage::query()->where('underwriter_submission_id', $submission->id)->count());
        Mail::assertNothingSent();
    }

    private function fakeInbox(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, '/attachments/att-pdf')) {
                return Http::response([
                    'id' => 'att-pdf',
                    'name' => 'terms.pdf',
                    'contentType' => 'application/pdf',
                    'size' => 16,
                    'contentBytes' => base64_encode('%PDF-1.4 terms'),
                ]);
            }

            if (str_contains($url, '/attachments')) {
                return Http::response([
                    'value' => [[
                        'id' => 'att-pdf',
                        'name' => 'terms.pdf',
                        'contentType' => 'application/pdf',
                        'size' => 16,
                        'isInline' => false,
                    ]],
                ]);
            }

            return Http::response([
                'value' => [
                    $this->message('smb-verified', 'david.gay@sbgl.co.uk', true),
                    $this->message('smb-test', 'joe.drein@bespokehub.co.uk', false),
                ],
                '@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages/delta?$deltatoken=smb',
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function message(string $id, string $from, bool $attachment, string $subject = 'RE: Private Car Quotation Request - SMB — QTE-ASI-000046'): array
    {
        return [
            'id' => $id,
            'internetMessageId' => '<'.$id.'@sbgl.co.uk>',
            'conversationId' => 'conv-'.$id,
            'subject' => $subject,
            'from' => ['emailAddress' => ['name' => 'Sender', 'address' => $from]],
            'toRecipients' => [['emailAddress' => ['address' => 'joe.drein@allsportinsurance.co.uk']]],
            'ccRecipients' => [],
            'receivedDateTime' => '2026-11-18T11:05:55Z',
            'body' => ['contentType' => 'text', 'content' => 'Please see the attached terms.'],
            'internetMessageHeaders' => [
                ['name' => 'In-Reply-To', 'value' => '<out@eolas.test>'],
            ],
            'hasAttachments' => $attachment,
        ];
    }

    private function entry(Brand $brand, string $name, string $code, string $emails, string $key): InsurerMatrixEntry
    {
        return InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => $name,
            'insurer_label' => $name,
            'email_code' => $code,
            'contact_emails' => $emails,
            'source_key' => 'hbr:private_car:'.$key,
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
    }

    private function enquiry(Brand $brand, Quotation $quotation, User $agent, string $name, string $email, UnderwriterSubmissionStatus $status): UnderwriterSubmission
    {
        $organisation = UnderwriterOrganisation::query()->create([
            'brand_id' => $brand->id,
            'name' => $name,
            'kind' => 'insurer',
            'information_source' => 'test',
            'status' => 'active',
        ]);

        return UnderwriterSubmission::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'underwriter_organisation_id' => $organisation->id,
            'assigned_user_id' => $agent->id,
            'created_by' => $agent->id,
            'recipient_email' => $email,
            'status' => $status,
            'subject' => 'Private Car Quotation Request - SMB — '.$quotation->reference,
            'body' => 'Draft',
            'presentation' => [],
            'missing' => [],
        ]);
    }

    private function connection(Brand $brand, User $manager): MicrosoftMailboxConnection
    {
        return MicrosoftMailboxConnection::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'mailbox' => 'joe.drein@allsportinsurance.co.uk',
            'tenant_id' => 'contoso-tenant',
            'microsoft_user_id' => 'mailbox-user',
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
            'email' => 'joe.mail@example.com',
        ])->assertRedirect();

        return Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'joe.mail@example.com'))->firstOrFail();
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

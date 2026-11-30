<?php

namespace Tests\Feature;

use App\Jobs\SyncMicrosoftMailbox;
use App\Models\Brand;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteRecipient;
use App\Models\MailboxAttachment;
use App\Models\MailboxMessage;
use App\Models\MicrosoftMailboxConnection;
use App\Models\MicrosoftOauthState;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Task;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Microsoft\Microsoft365MailboxService;
use App\Services\Microsoft\MicrosoftGraphException;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class MicrosoftMailboxTest extends TestCase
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
        $this->travelTo('2026-11-18 10:00:00');
        config([
            'microsoft.graph.tenant_id' => 'contoso-tenant',
            'microsoft.graph.client_id' => 'client-id',
            'microsoft.graph.client_secret' => 'client-secret',
            'microsoft.graph.redirect_uri' => 'http://localhost:8101/integrations/microsoft-365/callback',
            'microsoft.graph.mailbox' => 'joe.drein@allsportinsurance.co.uk',
            'microsoft.graph.lookback_days' => 14,
            'microsoft.graph.page_limit' => 5,
        ]);
        Mail::fake();
    }

    public function test_the_integrations_page_shows_setup_and_refuses_an_unconfigured_connection(): void
    {
        config(['microsoft.graph.client_secret' => null]);
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->manager($brand);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft'))
            ->assertOk()
            ->assertSee('MICROSOFT_GRAPH_CLIENT_SECRET')
            ->assertSee('http://localhost:8101/integrations/microsoft-365/callback')
            ->assertSee('Not connected')
            ->assertDontSee('client-secret');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.index'))
            ->assertOk()
            ->assertSee('Microsoft 365');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.connect'))
            ->assertRedirect(route('integrations.microsoft'))
            ->assertSessionHas('status', 'Microsoft 365 is not configured.');
        $this->assertSame(0, MicrosoftOauthState::query()->count());
    }

    public function test_connect_starts_delegated_oauth_for_the_all_sport_mailbox_only(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->manager($brand);
        $agent = $this->staff('sales-agent', $brand, 'Casey Agent');
        $viewer = $this->viewer($brand);

        $this->actingAs($agent)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.connect'))
            ->assertForbidden();

        $this->actingAs($manager)->withSession(['brand_id' => $riviera->id])
            ->get(route('integrations.microsoft'))
            ->assertOk()
            ->assertSee('Mailbox for Riviera Insurance');

        $this->actingAs($viewer)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft'))
            ->assertOk()
            ->assertDontSee('Connect Microsoft 365');

        URL::forceRootUrl('http://127.0.0.1:8101');
        $blocked = $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post('/integrations/microsoft-365/connect');
        URL::forceRootUrl('http://localhost:8000');
        $blocked->assertRedirect();
        $this->assertStringNotContainsString('login.microsoftonline.com', (string) $blocked->headers->get('Location'));
        $blocked->assertSessionHas('status', 'Open Eòlas at the registered localhost address before connecting. Microsoft accepts http://localhost and does not accept http://127.0.0.1.');
        $this->assertSame(0, MicrosoftOauthState::query()->count());

        $response = $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.connect'));
        $location = (string) $response->headers->get('Location');
        $response->assertRedirect();
        $this->assertStringContainsString('https://login.microsoftonline.com/contoso-tenant/oauth2/v2.0/authorize', $location);
        $this->assertStringContainsString('Mail.Read', $location);
        $this->assertStringContainsString('offline_access', $location);
        $this->assertStringContainsString('User.Read', $location);
        $this->assertStringNotContainsString('Mail.ReadWrite', $location);
        $this->assertStringContainsString('Mail.Send', $location);
        $this->assertStringNotContainsString('client-secret', $location);
        $this->assertSame(1, MicrosoftOauthState::query()->count());
    }

    public function test_the_callback_rejects_a_bad_state_another_tenant_and_the_wrong_mailbox(): void
    {
        Http::preventStrayRequests();
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->manager($brand);

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.callback', ['state' => 'forged', 'code' => 'auth-code']))
            ->assertRedirect(route('integrations.microsoft'))
            ->assertSessionHas('status', 'The Microsoft sign-in could not be verified.');
        Http::assertNothingSent();

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])->post(route('integrations.microsoft.connect'));
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response($this->token('other-tenant')),
        ]);
        $state = MicrosoftOauthState::query()->firstOrFail();
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.callback', ['state' => $state->state, 'code' => 'auth-code']))
            ->assertSessionHas('status', 'The Microsoft account is not in the configured All Sport tenant.');
        $this->assertSame(0, MicrosoftMailboxConnection::query()->count());

    }

    public function test_the_callback_rejects_a_mailbox_that_is_not_the_all_sport_mailbox(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response($this->token('contoso-tenant')),
            'https://graph.microsoft.com/v1.0/me*' => Http::response([
                'id' => 'user-2',
                'mail' => 'someone@example.com',
                'userPrincipalName' => 'someone@example.com',
            ]),
        ]);
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->manager($brand);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])->post(route('integrations.microsoft.connect'));
        $state = MicrosoftOauthState::query()->firstOrFail();

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.callback', ['state' => $state->state, 'code' => 'auth-code']))
            ->assertSessionHas('status', 'The signed-in mailbox is not the All Sport mailbox.');
        $this->assertSame(0, MicrosoftMailboxConnection::query()->count());
    }

    public function test_a_verified_callback_stores_encrypted_tokens_and_can_be_disconnected(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response($this->token('contoso-tenant')),
            'https://graph.microsoft.com/v1.0/me*' => Http::response([
                'id' => 'mailbox-user',
                'mail' => 'joe.drein@allsportinsurance.co.uk',
                'userPrincipalName' => 'joe.drein@allsportinsurance.co.uk',
            ]),
        ]);
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->manager($brand);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])->post(route('integrations.microsoft.connect'));
        $state = MicrosoftOauthState::query()->firstOrFail();

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.callback', ['state' => $state->state, 'code' => 'auth-code']))
            ->assertRedirect(route('integrations.microsoft'))
            ->assertSessionHas('status', 'All Sport mailbox connected. No messages were changed in Outlook.');

        $connection = MicrosoftMailboxConnection::query()->firstOrFail();
        $this->assertTrue($connection->connected());
        $this->assertSame('joe.drein@allsportinsurance.co.uk', $connection->mailbox);
        $this->assertSame('contoso-tenant', $connection->tenant_id);
        $this->assertSame('access-token', $connection->access_token);
        $stored = (string) DB::table('microsoft_mailbox_connections')->value('access_token');
        $this->assertStringNotContainsString('access-token', $stored);
        $this->assertStringNotContainsString('refresh-token', (string) DB::table('microsoft_mailbox_connections')->value('refresh_token'));

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.disconnect'))
            ->assertRedirect();
        $connection->refresh();
        $this->assertFalse($connection->connected());
        $this->assertNull($connection->access_token);
        $this->assertSame('disconnected', $connection->status);
    }

    public function test_inbox_synchronisation_is_incremental_idempotent_and_does_not_act_on_quotations(): void
    {
        Http::preventStrayRequests();
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->manager($brand);
        $quotation = $this->quotation($manager);
        $quotation->forceFill(['reference' => 'QTE-ASI-000046'])->save();
        $entry = InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => 'ERS',
            'insurer_label' => 'ERS',
            'email_code' => 'ERS',
            'contact_emails' => 'quotes@ers.example',
            'source_key' => 'hbr:private_car:ers-mail',
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
        InsurerQuoteRecipient::query()->create([
            'brand_id' => $brand->id,
            'insurer_matrix_entry_id' => $entry->id,
            'email' => 'quotes@ers.example',
            'status' => 'active',
        ]);
        $organisation = UnderwriterOrganisation::query()->create([
            'brand_id' => $brand->id,
            'name' => 'ERS',
            'kind' => 'insurer',
            'information_source' => 'test',
            'status' => 'active',
        ]);
        UnderwriterSubmission::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'underwriter_organisation_id' => $organisation->id,
            'assigned_user_id' => $manager->id,
            'created_by' => $manager->id,
            'recipient_email' => 'quotes@ers.example',
            'status' => 'awaiting_response',
            'subject' => 'Private Car Quotation Request',
            'body' => 'Draft',
            'presentation' => [],
            'missing' => [],
        ]);
        $connection = $this->connection($brand, $manager);
        $tasks = Task::query()->count();
        $messages = DB::table('email_messages')->count();
        Http::fake(fn ($request) => $this->graphResponse($request->url()));

        app(Microsoft365MailboxService::class)->synchronise($connection);

        $this->assertSame(2, MailboxMessage::withoutGlobalScopes()->count());
        $matched = MailboxMessage::withoutGlobalScopes()->where('graph_message_id', 'graph-1')->firstOrFail();
        $this->assertSame('<graph-1@ers.example>', $matched->internet_message_id);
        $this->assertSame('conv-1', $matched->graph_conversation_id);
        $this->assertSame('<out@eolas.test>', $matched->in_reply_to);
        $this->assertSame('quotes@ers.example', $matched->from_address);
        $this->assertTrue($matched->senderIsVerified());
        $this->assertSame('linked', $matched->match_status);
        $this->assertSame($quotation->id, $matched->suggested_quotation_id);
        $this->assertSame($entry->id, $matched->suggested_insurer_matrix_entry_id);
        $this->assertStringNotContainsString('<script', (string) $matched->body_html);
        $this->assertStringContainsString('Premium 600', (string) $matched->body_text);
        $unverified = MailboxMessage::withoutGlobalScopes()->where('graph_message_id', 'graph-2')->firstOrFail();
        $this->assertSame('linked', $unverified->match_status);
        $this->assertFalse($unverified->senderIsVerified());
        $this->assertSame($quotation->id, $unverified->quotation_id);
        $attachment = MailboxAttachment::query()->firstOrFail();
        $this->assertSame('quote.pdf', $attachment->name);
        $this->assertSame(1200, $attachment->size);
        $this->assertStringNotContainsString('SHOULD-NOT-BE-STORED', json_encode(DB::table('mailbox_attachments')->get()));
        $this->assertNotNull($connection->fresh()->last_synced_at);
        $this->assertSame($tasks + 2, Task::query()->count());
        $this->assertSame($messages + 2, DB::table('email_messages')->count());
        $this->assertSame('QTE-ASI-000046', $quotation->fresh()->reference);
        $this->assertSame(0, $quotation->fresh()->latestVersion->options()->count());
        Mail::assertNothingSent();
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'graph.microsoft.com') && $request->method() !== 'GET');

        app(Microsoft365MailboxService::class)->synchronise($connection->fresh());
        $this->assertSame(2, MailboxMessage::withoutGlobalScopes()->count());
        $this->assertSame(1, MailboxAttachment::query()->count());
        $this->assertSame($tasks + 2, Task::query()->count());
        $this->assertSame($messages + 2, DB::table('email_messages')->count());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft'))
            ->assertOk()
            ->assertSee('quotes@ers.example')
            ->assertSee('Sender verified')
            ->assertSee('QTE-ASI-000046')
            ->assertDontSee('alert(1)')
            ->assertDontSee('javascript:');

        Context::add('brand_id', Brand::query()->where('code', 'RIV')->firstOrFail()->id);
        $this->assertSame(0, MailboxMessage::query()->count());
    }

    public function test_synchronisation_records_rate_limits_network_failures_and_removals_without_importing_twice(): void
    {
        Http::preventStrayRequests();
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->manager($brand);
        $connection = $this->connection($brand, $manager);
        Http::fake([
            'https://graph.microsoft.com/*' => Http::response(['error' => 'too many'], 429, ['Retry-After' => '30']),
        ]);

        try {
            app(Microsoft365MailboxService::class)->synchronise($connection);
            $this->fail('A rate limit was expected.');
        } catch (MicrosoftGraphException $exception) {
            $this->assertSame(429, $exception->status);
            $this->assertSame(30, $exception->retryAfter);
        }
        $this->assertSame(0, MailboxMessage::withoutGlobalScopes()->count());
        $this->assertSame('Microsoft Graph asked Eòlas to wait before reading the mailbox again.', $connection->fresh()->last_error);

        $connection->refresh();
        $connection->forceFill(['status' => 'connected'])->save();
        $this->resetHttp();
        Http::fake(function () {
            throw new ConnectionException('timeout');
        });
        try {
            app(Microsoft365MailboxService::class)->synchronise($connection->fresh());
            $this->fail('A network failure was expected.');
        } catch (MicrosoftGraphException $exception) {
            $this->assertSame('Microsoft Graph could not be reached.', $exception->getMessage());
        }

        $connection->refresh();
        $connection->forceFill([
            'access_token' => 'stale-access',
            'access_token_expires_at' => now()->subMinute(),
            'status' => 'connected',
        ])->save();
        $this->resetHttp();
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response($this->token('contoso-tenant', 'refreshed-access')),
            'https://graph.microsoft.com/*' => Http::response([
                'value' => [[
                    'id' => 'graph-old',
                    '@removed' => ['reason' => 'deleted'],
                ], [
                    'id' => 'graph-kept',
                    'subject' => 'Hello',
                    'from' => ['emailAddress' => ['name' => 'Office', 'address' => 'office@example.com']],
                    'receivedDateTime' => '2026-11-18T09:00:00Z',
                    'body' => ['contentType' => 'text', 'content' => 'Unrelated'],
                    'hasAttachments' => false,
                ]],
                '@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages/delta?$deltatoken=cursor',
            ]),
        ]);
        MailboxMessage::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'microsoft_mailbox_connection_id' => $connection->id,
            'graph_message_id' => 'graph-old',
            'subject' => 'Old',
            'match_status' => 'unmatched',
        ]);
        app(Microsoft365MailboxService::class)->synchronise($connection->fresh());
        $this->assertNotNull(MailboxMessage::withoutGlobalScopes()->where('graph_message_id', 'graph-old')->firstOrFail()->removed_at);
        $this->assertSame(2, MailboxMessage::withoutGlobalScopes()->count());
        $this->assertSame('refreshed-access', $connection->fresh()->access_token);
        $this->assertStringNotContainsString('refreshed-access', (string) DB::table('microsoft_mailbox_connections')->value('access_token'));
        $this->assertSame(0, DB::table('tasks')->where('title', 'like', '%response%')->count());
    }

    public function test_the_scheduler_queues_only_the_connected_all_sport_mailbox(): void
    {
        Queue::fake();
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->manager($brand);
        $allSport = $this->connection($brand, $manager);
        $this->connection($riviera, $manager, 'riviera@example.com');

        $this->artisan('mailbox:sync')->assertOk();

        Queue::assertPushed(SyncMicrosoftMailbox::class, 1);
        Queue::assertPushed(SyncMicrosoftMailbox::class, fn (SyncMicrosoftMailbox $job): bool => $job->connectionId === $allSport->id);

        $allSport->forceFill(['status' => 'error'])->save();
        Cache::flush();
        Queue::fake();
        $this->artisan('mailbox:sync')->assertOk();
        Queue::assertPushed(SyncMicrosoftMailbox::class, 1);
        Queue::assertPushed(SyncMicrosoftMailbox::class, fn (SyncMicrosoftMailbox $job): bool => $job->connectionId === $allSport->id);
    }

    public function test_a_reply_subject_files_a_known_sender_and_an_unknown_sender_on_the_same_enquiry(): void
    {
        Http::preventStrayRequests();
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->manager($brand);
        $quotation = $this->quotation($manager);
        $quotation->forceFill(['reference' => 'QTE-ASI-000046'])->save();
        $entry = InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => 'Markerstudy',
            'insurer_label' => 'Markerstudy',
            'email_code' => 'MKS',
            'contact_emails' => 'quotes@markerstudy.example',
            'source_key' => 'hbr:private_car:mks-mail',
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
        $organisation = UnderwriterOrganisation::query()->create([
            'brand_id' => $brand->id,
            'name' => 'Markerstudy',
            'kind' => 'insurer',
            'information_source' => 'test',
            'status' => 'active',
        ]);
        UnderwriterSubmission::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'underwriter_organisation_id' => $organisation->id,
            'assigned_user_id' => $manager->id,
            'created_by' => $manager->id,
            'recipient_email' => 'quotes@markerstudy.example',
            'status' => 'awaiting_response',
            'subject' => 'Private Car Quotation Request',
            'body' => 'Draft',
            'presentation' => [],
            'missing' => [],
        ]);
        $connection = $this->connection($brand, $manager);
        $subject = 'RE: Private Car Quotation Request - MKS — QTE-ASI-000046';
        Http::fake(function ($request) use ($subject) {
            $url = $request->url();

            if (str_contains($url, 'internetMessageHeaders')) {
                return Http::response([
                    'internetMessageHeaders' => [
                        ['name' => 'In-Reply-To', 'value' => '<out@eolas.test>'],
                        ['name' => 'References', 'value' => '<out@eolas.test>'],
                    ],
                ]);
            }

            return Http::response([
                'value' => [
                    $this->replyMessage('self-sent', 'joe.drein@allsportinsurance.co.uk', $subject),
                    $this->replyMessage('markerstudy', 'quotes@markerstudy.example', $subject),
                ],
                '@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages/delta?$deltatoken=mks',
            ]);
        });

        $tasks = Task::query()->count();
        $emails = DB::table('email_messages')->count();
        app(Microsoft365MailboxService::class)->synchronise($connection);
        app(Microsoft365MailboxService::class)->synchronise($connection->fresh());

        $self = MailboxMessage::withoutGlobalScopes()->where('graph_message_id', 'self-sent')->firstOrFail();
        $matched = MailboxMessage::withoutGlobalScopes()->where('graph_message_id', 'markerstudy')->firstOrFail();
        $this->assertSame('linked', $self->match_status);
        $this->assertFalse($self->senderIsVerified());
        $this->assertSame($quotation->id, $self->quotation_id);
        $this->assertNotNull($self->task_id);
        $this->assertSame('<out@eolas.test>', $self->in_reply_to);
        $this->assertSame('linked', $matched->match_status);
        $this->assertTrue($matched->senderIsVerified());
        $this->assertSame($quotation->id, $matched->quotation_id);
        $this->assertSame($entry->id, $matched->insurer_matrix_entry_id);
        $this->assertSame($tasks + 2, Task::query()->count());
        $this->assertSame($emails + 2, DB::table('email_messages')->count());
        $this->assertSame(2, MailboxMessage::withoutGlobalScopes()->count());
        Mail::assertNothingSent();
        Http::assertNotSent(fn ($request): bool => $request->method() !== 'GET');
    }

    /**
     * @return array<string, mixed>
     */
    private function token(string $tenant, string $access = 'access-token'): array
    {
        $header = rtrim(strtr(base64_encode('{"alg":"none"}'), '+/', '-_'), '=');
        $payload = rtrim(strtr(base64_encode((string) json_encode(['tid' => $tenant])), '+/', '-_'), '=');

        return [
            'access_token' => $access,
            'refresh_token' => 'refresh-token',
            'expires_in' => 3600,
            'id_token' => $header.'.'.$payload.'.signature',
        ];
    }

    private function graphResponse(string $url): PromiseInterface
    {
        if (str_contains($url, '/attachments')) {
            return Http::response(['value' => [[
                'id' => 'att-1',
                'name' => 'quote.pdf',
                'contentType' => 'application/pdf',
                'size' => 1200,
                'isInline' => false,
                'contentBytes' => 'SHOULD-NOT-BE-STORED',
            ]]]);
        }

        if (str_contains($url, 'deltatoken=cursor')) {
            return Http::response([
                'value' => [$this->graphMessage('graph-1')],
                '@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages/delta?$deltatoken=cursor',
            ]);
        }

        if (str_contains($url, 'skiptoken=page2')) {
            return Http::response([
                'value' => [$this->graphMessage('graph-2', 'stranger@example.com', 'Private Car Quotation Request - ERS — QTE-ASI-000046')],
                '@odata.deltaLink' => 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages/delta?$deltatoken=cursor',
            ]);
        }

        return Http::response([
            'value' => [$this->graphMessage('graph-1')],
            '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/me/mailFolders/inbox/messages/delta?$skiptoken=page2',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function replyMessage(string $id, string $from, string $subject): array
    {
        $message = $this->graphMessage($id, $from, $subject);
        $message['hasAttachments'] = false;
        unset($message['internetMessageHeaders']);

        return $message;
    }

    private function graphMessage(string $id, string $from = 'quotes@ers.example', ?string $subject = null): array
    {
        return [
            'id' => $id,
            'internetMessageId' => '<'.$id.'@ers.example>',
            'conversationId' => 'conv-1',
            'subject' => $subject ?? 'Private Car Quotation Request - ERS — QTE-ASI-000046',
            'from' => ['emailAddress' => ['name' => 'ERS Quotes', 'address' => $from]],
            'toRecipients' => [['emailAddress' => ['address' => 'joe.drein@allsportinsurance.co.uk']]],
            'ccRecipients' => [],
            'receivedDateTime' => '2026-11-18T09:00:00Z',
            'body' => ['contentType' => 'html', 'content' => '<p>Premium 600</p><script>alert(1)</script><a href="javascript:alert(1)">link</a>'],
            'internetMessageHeaders' => [
                ['name' => 'In-Reply-To', 'value' => '<out@eolas.test>'],
                ['name' => 'References', 'value' => '<out@eolas.test>'],
            ],
            'hasAttachments' => $id === 'graph-1',
        ];
    }

    private function connection(Brand $brand, User $manager, string $mailbox = 'joe.drein@allsportinsurance.co.uk'): MicrosoftMailboxConnection
    {
        return MicrosoftMailboxConnection::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'mailbox' => $mailbox,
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
        return $this->staff('super-administrator', $brand, 'Alex Morgan');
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

    private function resetHttp(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    private function staff(string $role, Brand $brand, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach(Role::query()->where('slug', $role)->firstOrFail()->id, ['brand_scope' => '*']);

        return $user;
    }
}

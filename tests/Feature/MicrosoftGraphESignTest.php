<?php

namespace Tests\Feature;

use App\Communications\SmsProvider;
use App\Enums\ESignPackStatus;
use App\Enums\RecordStatus;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\Conversation;
use App\Models\EmailMessage;
use App\Models\ESignPack;
use App\Models\InsurerQuoteSelection;
use App\Models\MicrosoftMailboxConnection;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\SmsMessage;
use App\Models\Task;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterResponse;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Microsoft\Microsoft365MailboxService;
use App\Services\Microsoft\MicrosoftGraphException;
use App\Services\Underwriting\ESignRequestDispatch;
use App\Services\Underwriting\ESignStaffAlerts;
use App\Services\Underwriting\SigningLinkAddress;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MicrosoftGraphESignTest extends TestCase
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
        Http::preventStrayRequests();
        $this->travelTo('2026-11-18 12:00:00');
        config([
            'microsoft.graph.tenant_id' => 'contoso-tenant',
            'microsoft.graph.client_id' => 'client-id',
            'microsoft.graph.client_secret' => 'client-secret',
            'microsoft.graph.redirect_uri' => 'http://localhost:8101/integrations/microsoft-365/callback',
            'microsoft.graph.mailbox' => 'joe.drein@allsportinsurance.co.uk',
            'underwriters.esign_email.test_recipient' => 'esign-test@eolas.test',
            'eolas.public_url' => 'https://sign.example.com',
        ]);
    }

    public function test_mail_send_must_be_granted_again_before_a_customer_email_can_leave(): void
    {
        [$agent, $quotation, $pack] = $this->acceptancePack('alex.scope@example.com');
        $this->mailbox($quotation, 'Mail.Read User.Read');
        $this->productionGates();
        $this->makeProductionReady($pack);

        try {
            app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);
            $this->fail('A mailbox without Mail.Send accepted a customer email.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Reconnect Microsoft 365 and grant Mail.Send', $exception->errors()['send'][0]);
        }

        Http::assertNothingSent();
        $this->assertSame(0, EmailMessage::query()->count());
    }

    public function test_reconnect_asks_for_mail_send_consent_until_it_is_granted(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->staff('super-administrator', $brand);
        $this->mailboxFor($brand, null);

        $missing = $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.connect'));
        $this->assertStringContainsString('prompt=consent', (string) $missing->headers->get('Location'));
        $this->assertStringContainsString('Mail.Send', (string) $missing->headers->get('Location'));
        $this->assertStringNotContainsString('Mail.ReadWrite', (string) $missing->headers->get('Location'));

        MicrosoftMailboxConnection::query()->delete();
        $this->mailboxFor($brand, 'openid profile offline_access User.Read Mail.Read Mail.Send');
        $granted = $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.connect'));
        $this->assertStringContainsString('prompt=select_account', (string) $granted->headers->get('Location'));
    }

    public function test_an_expired_token_is_refreshed_and_http_202_is_not_called_delivered(): void
    {
        [$agent, $quotation, $pack] = $this->acceptancePack('alex.graph@example.com');
        $connection = $this->mailbox($quotation, 'Mail.Read Mail.Send');
        $connection->access_token_expires_at = now()->addHour();
        $connection->save();
        $this->productionGates();
        $this->makeProductionReady($pack);
        Http::fake([
            'login.microsoftonline.com/*' => Http::response([
                'access_token' => 'refreshed-access',
                'refresh_token' => 'refresh-token',
                'expires_in' => 3600,
                'scope' => 'Mail.Read Mail.Send',
            ]),
            'graph.microsoft.com/*' => Http::sequence()
                ->push(['error' => ['code' => 'InvalidAuthenticationToken']], 401)
                ->push('', 202),
        ]);

        $result = app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);

        $message = $result['message']->fresh();
        $payload = $this->sentPayload();
        $this->assertSame('accepted_by_microsoft_365', $message->status);
        $this->assertFalse($message->document_snapshot['delivered']);
        $this->assertSame(202, $message->document_snapshot['graph_http_status']);
        $this->assertNotSame('Delivered', $message->status);
        $this->assertSame('joe.drein@allsportinsurance.co.uk', $message->from_address);
        $this->assertSame(['alex.graph@example.com'], $payload['message']['toRecipients'][0]['emailAddress']['address'] ? [$payload['message']['toRecipients'][0]['emailAddress']['address']] : []);
        $this->assertCount(1, $payload['message']['toRecipients']);
        $this->assertSame('joe.drein@allsportinsurance.co.uk', $payload['message']['replyTo'][0]['emailAddress']['address']);
        $this->assertTrue($payload['saveToSentItems']);
        $this->assertSame('HTML', $payload['message']['body']['contentType']);
        $this->assertStringContainsString('https://sign.example.com/sign/', $payload['message']['body']['content']);
        $this->assertStringNotContainsString('localhost', $payload['message']['body']['content']);
        $this->assertStringNotContainsString('[The secure link is added when this request is sent.]', $payload['message']['body']['content']);
        $this->assertSame('refreshed-access', $connection->fresh()->access_token);
        $this->assertStringContainsString('Mail.Send', (string) $connection->fresh()->granted_scopes);
        $this->assertSame(0, DB::table('policies')->count());
        Mail::assertNothingSent();

        $pack->refresh();
        $pack->status = ESignPackStatus::Signed;
        $pack->save();
        app(ESignStaffAlerts::class)->completed($pack->fresh());
        $this->assertSame(1, Task::query()->count());
        $this->assertStringContainsString('Policy Setup Required', (string) Task::query()->value('title'));
        $this->assertSame(0, DB::table('policies')->count());
    }

    public function test_a_graph_failure_is_recorded_and_a_duplicate_send_is_refused(): void
    {
        [$agent, $quotation, $pack] = $this->acceptancePack('alex.failgraph@example.com');
        $this->mailbox($quotation, 'Mail.Read Mail.Send');
        $this->productionGates();
        $this->makeProductionReady($pack);
        $attempts = 0;
        Http::fake(function ($request) use (&$attempts) {
            if (! str_contains($request->url(), '/me/sendMail')) {
                return Http::response('', 404);
            }

            $attempts++;

            return Http::response('', $attempts === 1 ? 500 : 202);
        });

        try {
            app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);
            $this->fail('A failed Graph response was treated as accepted.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('did not accept the email', $exception->errors()['send'][0]);
        }

        $failed = EmailMessage::query()->firstOrFail();
        $this->assertSame('failed', $failed->status);
        $this->assertSame(1, $this->sendCount());

        app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);
        $this->assertSame(1, EmailMessage::query()->where('status', 'accepted_by_microsoft_365')->count());

        try {
            app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);
            $this->fail('The same signing pack was emailed twice.');
        } catch (ValidationException $exception) {
            $this->assertSame('This signing request was already submitted.', $exception->errors()['send'][0]);
        }

        $this->assertSame(2, $this->sendCount());
    }

    public function test_a_local_test_email_uses_the_allowlist_and_does_not_accept_the_quotation(): void
    {
        [$agent, $quotation, $pack] = $this->acceptancePack('alex.customer@example.com', 'esign-test@eolas.test');
        $admin = $this->staff('super-administrator', $quotation->brand);
        $this->mailbox($quotation, 'Mail.Read Mail.Send');
        $this->app->instance('env', 'local');
        Http::fake([
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $this->withSession(['_token' => 'csrf-token'])->actingAs($agent)->post(route('quotations.esign.request', $quotation), [
            'recipient_email' => 'esign-test@eolas.test',
            'email_subject' => 'Please review your quotation',
            'email_body' => "Hello <script>alert(1)</script>\n[The secure link is added when this request is sent.]",
            'offered_customer_premium' => '600.00',
            'delivery' => 'graph_test',
            '_token' => 'csrf-token',
        ])->assertForbidden();
        $this->assertSame(0, $this->sendCount());

        $result = app(ESignRequestDispatch::class)->sendGraphTest($quotation->fresh(), $pack->fresh(), $admin);
        $payload = $this->sentPayload();
        $message = $result['message']->fresh();

        $this->assertSame('accepted_by_microsoft_365', $message->status);
        $this->assertSame(['esign-test@eolas.test'], $message->to_addresses);
        $this->assertStringStartsWith('TEST ONLY', (string) $payload['message']['subject']);
        $this->assertStringContainsString('TEST ONLY', $payload['message']['body']['content']);
        $this->assertStringNotContainsString('<script>', $payload['message']['body']['content']);
        $this->assertStringContainsString('https://sign.example.com/sign/', $payload['message']['body']['content']);
        $this->assertTrue($pack->fresh()->snapshot['test_delivery']);
        $this->assertSame(0, Task::query()->count());
        $this->assertSame(0, DB::table('policies')->count());
        $this->assertTrue(Conversation::query()->where('quotation_id', $quotation->id)->exists());
        $this->assertTrue(Activity::query()->where('event', 'esign_request.test_accepted')->exists());
        $this->assertNotSame('Customer accepted quotation — Awaiting policy arrangement', $pack->fresh()->statusLabel());

        $this->actingAs($admin)->get(route('communications.index'))
            ->assertOk()
            ->assertSee('TEST ONLY');
        $this->actingAs($admin)->get(route('quotations.esign.show', $quotation))
            ->assertOk()
            ->assertSee('Accepted by Microsoft 365')
            ->assertSee('Microsoft 365 accepted this message. Delivery is not confirmed.')
            ->assertSee('Resend invitation');

        $pack->refresh();
        $pack->status = ESignPackStatus::Signed;
        $pack->save();
        app(ESignStaffAlerts::class)->completed($pack->fresh());
        $this->assertSame('Test signature recorded', $pack->fresh()->statusLabel());
        $this->assertSame(0, Task::query()->count());
        $this->assertSame(0, DB::table('policies')->count());
        $this->assertTrue(Activity::query()->where('event', 'esign_pack.test_signed')->exists());
    }

    public function test_test_delivery_refuses_a_recipient_outside_the_allowlist_and_a_local_signing_url(): void
    {
        [$agent, $quotation, $pack] = $this->acceptancePack('alex.allow@example.com', 'alex.allow@example.com');
        $this->app->instance('env', 'local');
        $admin = $this->staff('super-administrator', $quotation->brand);
        $this->mailbox($quotation, 'Mail.Read Mail.Send');

        try {
            app(ESignRequestDispatch::class)->sendGraphTest($quotation, $pack, $admin);
            $this->fail('A customer address was used for test delivery.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('configured test recipient', $exception->errors()['recipient_email'][0]);
        }

        config(['app.debug' => false, 'eolas.public_url' => 'http://localhost:8101']);
        $pack = $this->retarget($pack, 'esign-test@eolas.test');

        try {
            app(ESignRequestDispatch::class)->sendGraphTest($quotation->fresh(), $pack->fresh(), $admin);
            $this->fail('A localhost signing link was emailed without local debug mode.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('APP_DEBUG', $exception->errors()['send'][0]);
        }

        config(['app.debug' => true, 'eolas.public_url' => 'http://127.0.0.1:8101']);

        try {
            app(ESignRequestDispatch::class)->sendGraphTest($quotation->fresh(), $pack->fresh(), $admin);
            $this->fail('A 127.0.0.1 signing link was emailed.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('http://localhost', $exception->errors()['send'][0]);
        }

        Http::assertNothingSent();
        $this->assertNull(app(SigningLinkAddress::class)->base());
        config(['eolas.public_url' => 'https://sign.example.com']);
        $this->assertSame(
            'https://sign.example.com/sign/'.str_repeat('a', 48),
            app(SigningLinkAddress::class)->urlFor('http://localhost/sign/'.str_repeat('a', 48)),
        );
    }

    public function test_local_debug_test_delivery_emails_a_localhost_signing_link_only_to_the_allowlist(): void
    {
        config([
            'app.debug' => true,
            'eolas.public_url' => 'http://localhost:8101',
            'underwriters.esign_email.test_recipient' => 'alex.local@example.com',
        ]);
        [$agent, $quotation, $pack] = $this->acceptancePack('alex.local@example.com', 'alex.local@example.com');
        $admin = $this->staff('super-administrator', $quotation->brand);
        $this->mailbox($quotation, 'Mail.Read Mail.Send');
        $this->productionGates();
        $this->makeProductionReady($pack);

        try {
            app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);
            $this->fail('A localhost signing link was used for a genuine invitation.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('HTTPS address', $exception->errors()['send'][0]);
        }

        Http::assertNothingSent();
        $this->assertNull(app(SigningLinkAddress::class)->base());
        $this->assertNull(app(SigningLinkAddress::class)->urlFor('http://localhost/sign/'.str_repeat('b', 48)));

        $this->app->instance('env', 'local');
        Http::fake([
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $result = app(ESignRequestDispatch::class)->sendGraphTest($quotation->fresh(), $pack->fresh(), $admin);
        $payload = $this->sentPayload();

        $this->assertSame('accepted_by_microsoft_365', $result['message']->status);
        $this->assertSame(['alex.local@example.com'], $result['message']->to_addresses);
        $this->assertStringStartsWith('TEST ONLY', (string) $payload['message']['subject']);
        $this->assertStringContainsString('TEST ONLY', $payload['message']['body']['content']);
        $this->assertStringContainsString('http://localhost:8101/sign/', $payload['message']['body']['content']);
        $this->assertMatchesRegularExpression('#http://localhost:8101/sign/[A-Za-z0-9]{40,80}#', $payload['message']['body']['content']);
        $this->assertSame(0, Task::query()->count());
        $this->assertSame(0, DB::table('policies')->count());
        $this->assertNotSame('Customer accepted quotation — Awaiting policy arrangement', $pack->fresh()->statusLabel());

        $this->retarget($pack->fresh(), 'other@example.com');

        try {
            app(ESignRequestDispatch::class)->sendGraphTest($quotation->fresh(), $pack->fresh(), $admin);
            $this->fail('A recipient outside the allowlist was accepted.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('configured test recipient', $exception->errors()['recipient_email'][0]);
        }

        $this->assertSame(1, $this->sendCount());
    }

    public function test_the_quotation_page_warns_that_a_localhost_test_link_stays_on_this_computer(): void
    {
        config([
            'app.debug' => true,
            'eolas.public_url' => 'http://localhost:8101',
        ]);
        [$agent, $quotation] = $this->quotation('Alex', 'Local', 'alex.localpage@example.com');
        $admin = $this->staff('super-administrator', $quotation->brand);
        $this->direct($quotation);
        $this->mailbox($quotation, 'Mail.Read');
        $this->app->instance('env', 'local');

        $this->actingAs($admin)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('value="graph_test"', false)
            ->assertSee('only on the computer running Eòlas')
            ->assertSee('http://localhost:8101')
            ->assertSee('Reconnect Microsoft 365 and grant Mail.Send');

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertDontSee('value="graph_test"', false);
    }

    public function test_production_sending_keeps_the_acceptance_safeguards(): void
    {
        [$agent, $quotation, $pack] = $this->acceptancePack('alex.safeguard@example.com');
        $this->mailbox($quotation, 'Mail.Read Mail.Send');
        $this->productionGates();

        try {
            app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);
            $this->fail('A Test IPID pack was sent as a production acceptance.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('complete current pack', $exception->errors()['send'][0]);
        }

        $this->makeProductionReady($pack);
        config(['underwriters.esign_quotation_acceptance.approved' => false]);

        try {
            app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);
            $this->fail('A pack was sent without an approved acceptance declaration.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('declaration has not been approved', $exception->errors()['send'][0]);
        }

        config([
            'underwriters.esign_quotation_acceptance.approved' => true,
            'underwriters.esign_verification.authorised' => false,
            'underwriters.esign_verification.channel' => '',
            'mail.default' => 'smtp',
            'underwriters.outbound_email.live_mailers' => ['smtp'],
        ]);
        Http::fake([
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);

        $result = app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);

        $this->assertSame('live', $result['mode']);
        $this->assertNull($result['code']);
        $this->assertSame('accepted_by_microsoft_365', $result['message']->status);
        $this->assertSame(0, SmsMessage::query()->count());
        $this->assertSame(0, DB::table('policies')->count());
        $this->assertNotSame(ESignPackStatus::Signed, $pack->fresh()->status);
        $this->assertSame(0, DB::table('policies')->count());
    }

    public function test_graph_rejects_header_injection_and_a_lost_refresh_token_sends_nothing(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $connection = $this->mailboxFor($brand, 'Mail.Read Mail.Send');
        $service = app(Microsoft365MailboxService::class);

        Http::fake([
            'graph.microsoft.com/*' => Http::response('', 202),
        ]);
        $service->sendQuotationInvitation($connection, 'person@example.com', 'Quotation', "Hello\n<script>alert(1)</script>");
        $escaped = json_decode(Http::recorded()[0][0]->body(), true);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $escaped['message']['body']['content']);
        $this->assertStringNotContainsString('<script>', $escaped['message']['body']['content']);

        try {
            $service->sendQuotationInvitation($connection, "person@example.com\nBcc: other@example.com", 'Subject', 'Body');
            $this->fail('A recipient header was accepted.');
        } catch (MicrosoftGraphException $exception) {
            $this->assertStringContainsString('recipient', strtolower($exception->getMessage()));
        }

        $connection->access_token_expires_at = now()->subMinute();
        $connection->save();
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        try {
            $service->sendQuotationInvitation($connection->fresh(), 'person@example.com', 'Subject', 'Body');
            $this->fail('An expired consent token sent mail.');
        } catch (MicrosoftGraphException $exception) {
            $this->assertStringContainsString('Reconnect Microsoft 365', $exception->getMessage());
        }

        $this->assertSame(0, $this->sendCount());
    }

    public function test_the_quotation_page_explains_the_public_signing_address_and_shows_test_delivery_to_an_administrator(): void
    {
        [$agent, $quotation] = $this->quotation('Alex', 'Page', 'alex.page@example.com');
        $admin = $this->staff('super-administrator', $quotation->brand);
        $this->direct($quotation);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('EOLAS_PUBLIC_URL')
            ->assertDontSee('Send preview copy');

        $this->app->instance('env', 'local');
        $this->actingAs($admin)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Send preview copy')
            ->assertSee('https://sign.example.com')
            ->assertSee('does not open a public tunnel', false);
    }

    /**
     * @return array{0: User, 1: Quotation, 2: ESignPack}
     */
    private function acceptancePack(string $email, string $recipient = ''): array
    {
        [$agent, $quotation] = $this->quotation('Alex', 'Graph', $email);
        $quotation->customer->mobile = '07700900123';
        $quotation->customer->save();
        $this->direct($quotation);
        config(['underwriters.esign_quotation_acceptance.approved' => true]);
        $this->actingAs($agent)->post(route('quotations.esign.request', $quotation), [
            'recipient_email' => $recipient !== '' ? $recipient : $email,
            'email_subject' => 'Please review your quotation',
            'email_body' => '[The secure link is added when this request is sent.]',
            'offered_customer_premium' => '600.00',
            'proposed_cover_start' => '2026-11-29',
        ])->assertRedirect();

        return [$agent, $quotation->fresh(), ESignPack::query()->where('quotation_id', $quotation->id)->firstOrFail()];
    }

    private function makeProductionReady(ESignPack $pack): void
    {
        $snapshot = $pack->snapshot;
        $documentId = $pack->document_ids[0] ?? null;
        $snapshot['complete'] = true;
        $snapshot['sample'] = false;
        $snapshot['declaration_approved'] = true;
        $snapshot['test_delivery'] = false;
        $snapshot['ipids'] = [[
            'name' => 'ERS IPID',
            'version' => '1',
            'document_id' => $documentId,
            'sample' => false,
        ]];
        $pack->snapshot = $snapshot;
        $pack->status = ESignPackStatus::ReadyForSigning;
        $pack->save();
    }

    private function retarget(ESignPack $pack, string $recipient): ESignPack
    {
        $snapshot = $pack->snapshot;
        $snapshot['recipient_email'] = $recipient;
        $pack->snapshot = $snapshot;
        $pack->save();

        return $pack;
    }

    private function productionGates(): void
    {
        $this->app->instance(SmsProvider::class, new class implements SmsProvider
        {
            public function send(SmsMessage $message): array
            {
                return ['sent' => true, 'message' => 'accepted'];
            }
        });
        config([
            'underwriters.esign_email.authorised' => true,
            'underwriters.esign_verification.authorised' => true,
            'underwriters.esign_verification.channel' => 'sms',
            'underwriters.esign_quotation_acceptance.approved' => true,
        ]);
        $this->app->instance('env', 'production');
    }

    private function mailbox(Quotation $quotation, ?string $scopes): MicrosoftMailboxConnection
    {
        return $this->mailboxFor($quotation->brand, $scopes);
    }

    private function mailboxFor(Brand $brand, ?string $scopes): MicrosoftMailboxConnection
    {
        return MicrosoftMailboxConnection::query()->create([
            'brand_id' => $brand->id,
            'mailbox' => 'joe.drein@allsportinsurance.co.uk',
            'tenant_id' => 'contoso-tenant',
            'status' => 'connected',
            'access_token' => 'access-token',
            'refresh_token' => 'refresh-token',
            'granted_scopes' => $scopes,
            'access_token_expires_at' => now()->addHour(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sentPayload(): array
    {
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), '/me/sendMail') && $request->method() === 'POST') {
                $payload = json_decode($request->body(), true);

                if (is_array($payload) && isset($payload['saveToSentItems'])) {
                    return $payload;
                }
            }
        }

        $this->fail('Microsoft Graph sendMail was not called.');
    }

    private function sendCount(): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/me/sendMail'))
            ->count();
    }

    /**
     * @return array{0: User, 1: Quotation}
     */
    private function quotation(string $first, string $last, string $email): array
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
        ])->assertRedirect();

        return [$agent, Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', $email))->firstOrFail()];
    }

    private function direct(Quotation $quotation): void
    {
        $organisation = UnderwriterOrganisation::query()->create([
            'brand_id' => $quotation->brand_id,
            'name' => 'ERS',
            'kind' => 'insurer',
            'information_source' => 'Direct response',
            'status' => RecordStatus::Active,
        ]);
        $submission = UnderwriterSubmission::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'underwriter_organisation_id' => $organisation->id,
            'status' => UnderwriterSubmissionStatus::Quoted,
            'subject' => 'Quotation request',
            'body' => 'Please quote.',
            'presentation' => [],
            'missing' => [],
        ]);
        $response = UnderwriterResponse::query()->create([
            'brand_id' => $quotation->brand_id,
            'underwriter_submission_id' => $submission->id,
            'sequence' => 1,
            'status' => UnderwriterSubmissionStatus::Quoted,
            'insurer_name' => 'ERS',
            'premium' => '600.00',
            'total_excess' => '250.00',
            'underwriter_reference' => 'abcERS123',
            'conditions' => 'Subject to the proposal.',
        ]);
        $version = $quotation->fresh()->latestVersion;
        InsurerQuoteSelection::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $version->id,
            'insurer_name' => 'ERS',
            'annual_premium' => '600.00',
            'excess' => '250.00',
            'snapshot' => [
                'source' => 'direct',
                'response_id' => $response->id,
                'quote_reference' => 'abcERS123',
            ],
            'selected_at' => now(),
        ]);
    }

    private function staff(string $role, Brand $brand): User
    {
        $user = User::factory()->create([
            'name' => 'Graph Agent',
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

<?php

namespace Tests\Feature;

use App\Communications\SmsProvider;
use App\Enums\RecordStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\CommunicationAuditEvent;
use App\Models\CustomerAddress;
use App\Models\EmailMessage;
use App\Models\ESignAccessToken;
use App\Models\ESignPack;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteConfirmation;
use App\Models\InsurerSchemeDocument;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Underwriting\ESignRequestDispatch;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

class ESignRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-17 12:00:00');
        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
            InsuranceCatalogueSeeder::class,
        ]);
        config([
            'mail.from.address' => 'allsport-test@eolas.test',
            'mail.from.name' => 'Eolas',
            'underwriters.esign_declaration.approved' => true,
            'underwriters.esign_email.authorised' => false,
            'underwriters.esign_email.test_recipient' => 'esign-test@eolas.test',
            'underwriters.esign_verification.authorised' => false,
            'underwriters.esign_verification.channel' => '',
        ]);
        RecordingSmsProvider::$bodies = [];
    }

    protected function tearDown(): void
    {
        URL::forceScheme('http');

        parent::tearDown();
    }

    public function test_development_send_uses_the_safe_recipient_and_all_sport_wording(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.sign@example.com');

        $this->actingAs($agent)->get(route('quotations.esign.show', $quotation))
            ->assertOk()
            ->assertSee('Send Quotation for Acceptance')
            ->assertSee('Email status: Prepared')
            ->assertSee('esign-test@eolas.test')
            ->assertSee('alex.sign@example.com')
            ->assertSee('not independent proof of the signer\'s legal identity');

        $response = $this->actingAs($agent)->post(route('quotations.esign.send', [$quotation, $pack]), [
            'confirm_recipient' => '1',
        ]);
        $response->assertRedirect();
        $response->assertSessionMissing('signing_code');

        $message = EmailMessage::query()->where('esign_pack_id', $pack->id)->firstOrFail();
        $this->assertSame('test_submitted', $message->status);
        $this->assertSame(['esign-test@eolas.test'], $message->to_addresses);
        $this->assertSame('alex.sign@example.com', $message->document_snapshot['recorded_customer_email']);
        $this->assertSame($pack->reference, $message->document_snapshot['pack_reference']);
        $this->assertSame($pack->version_number, $message->document_snapshot['pack_version']);
        $this->assertSame(ESignRequestDispatch::SUBJECT, $message->subject);
        $this->assertStringContainsString('Hi Alex,', $message->body);
        $this->assertStringContainsString('does not mean insurance cover has been accepted or started', $message->body);
        $this->assertStringContainsString('All Sport Insurance', $message->body);
        $this->assertStringNotContainsString('verification code', strtolower($message->body));
        $this->assertNotNull($message->provider_message_id);
        $this->assertSame('allsport-test@eolas.test', $message->from_address);
        $this->assertSame(0, EmailMessage::query()->where('status', 'sent')->count());

        $email = $this->messages()->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame(ESignRequestDispatch::SUBJECT, $email->getSubject());
        $this->assertSame(['esign-test@eolas.test'], array_map(fn ($address) => $address->getAddress(), $email->getTo()));
        $this->assertSame('All Sport Insurance', $email->getFrom()[0]->getName());
        $this->assertStringContainsString('#1f4b5a', (string) $email->getHtmlBody());
        $this->assertStringContainsString('Review and Sign Documents', (string) $email->getHtmlBody());
        $this->assertStringNotContainsString('verification code', strtolower((string) $email->getHtmlBody()));
        $this->assertStringNotContainsString('verification code', strtolower((string) $email->getTextBody()));

        $token = ESignAccessToken::query()->where('esign_pack_id', $pack->id)->firstOrFail();
        $this->assertSame('email_link', $token->verification_channel);
        $this->assertSame(64, strlen((string) $token->code_hash));
        $this->assertTrue($token->code_expires_at->isFuture());
        $plain = $this->tokenFrom($message->body);
        $this->assertDoesNotMatchRegularExpression('/code=/', $message->body);
        $this->secretsStayOutOfLogs('000000', $plain);

        $this->actingAs($agent)->get(route('quotations.esign.show', $quotation))
            ->assertSee('Test submitted')
            ->assertSee('did not deliver it')
            ->assertSee($pack->reference)
            ->assertSee('Provider message ID: '.$message->provider_message_id);
    }

    public function test_a_repeated_send_does_not_create_another_message(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.repeat@example.com');

        $this->actingAs($agent)->post(route('quotations.esign.send', [$quotation, $pack]), [
            'confirm_recipient' => '1',
        ])->assertRedirect();
        $this->actingAs($agent)->post(route('quotations.esign.send', [$quotation, $pack]), [
            'confirm_recipient' => '1',
        ])->assertSessionHasErrors('send');

        $this->assertSame(1, EmailMessage::query()->where('esign_pack_id', $pack->id)->count());
        $this->assertSame(1, ESignAccessToken::query()->where('esign_pack_id', $pack->id)->count());
        $this->assertSame('test_submitted', EmailMessage::query()->where('esign_pack_id', $pack->id)->value('status'));
    }

    public function test_send_requires_confirmation_and_blocks_incomplete_sample_and_outdated_packs(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.gate@example.com');

        $this->actingAs($agent)->post(route('quotations.esign.send', [$quotation, $pack]))
            ->assertSessionHasErrors('confirm_recipient');
        $this->assertSame(0, EmailMessage::query()->count());

        [$agent, $quotation, $pack] = $this->pack('alex.sample@example.com', sample: true);
        $this->actingAs($agent)->post(route('quotations.esign.send', [$quotation, $pack]), [
            'confirm_recipient' => '1',
        ])->assertSessionHasErrors('send');

        [$agent, $quotation, $pack] = $this->pack('alex.missing@example.com', complete: false);
        $this->actingAs($agent)->post(route('quotations.esign.send', [$quotation, $pack]), [
            'confirm_recipient' => '1',
        ])->assertSessionHasErrors('send');

        [$agent, $quotation, $pack] = $this->pack('alex.stale@example.com');
        $this->risk($quotation, ['vehicle_value' => '15000']);
        $this->actingAs($agent)->post(route('quotations.esign.send', [$quotation, $pack]), [
            'confirm_recipient' => '1',
        ])->assertSessionHasErrors('send');
        $this->assertSame(0, EmailMessage::query()->count());
    }

    public function test_unapproved_declaration_and_same_inbox_recipient_are_refused(): void
    {
        config(['underwriters.esign_declaration.approved' => false]);
        [$agent, $quotation, $pack] = $this->pack('alex.approval@example.com');

        $this->actingAs($agent)->get(route('quotations.esign.show', $quotation))
            ->assertOk()
            ->assertDontSee('Send Quotation for Acceptance')
            ->assertSee('The declaration has not been approved for customer signing.');
        $this->actingAs($agent)->post(route('quotations.esign.send', [$quotation, $pack]), [
            'confirm_recipient' => '1',
        ])->assertSessionHasErrors('send');

        config([
            'underwriters.esign_declaration.approved' => true,
            'underwriters.esign_email.test_recipient' => 'alex.same@example.com',
        ]);
        [$agent, $quotation, $pack] = $this->pack('alex.same@example.com');
        $this->actingAs($agent)->post(route('quotations.esign.send', [$quotation, $pack]), [
            'confirm_recipient' => '1',
        ])->assertSessionHasErrors('send');
        $this->assertSame(0, EmailMessage::query()->count());
    }

    public function test_staff_outside_the_brand_or_without_permission_cannot_send(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.scope@example.com');
        $reviewer = $this->staff('renewals-agent', Brand::query()->where('code', 'HBR')->firstOrFail(), 'Review Manager');

        $this->actingAs($reviewer)->get(route('quotations.esign.show', $quotation))
            ->assertOk()
            ->assertDontSee('Send Quotation for Acceptance');
        $this->actingAs($reviewer)->post(route('quotations.esign.send', [$quotation, $pack]), [
            'confirm_recipient' => '1',
        ])->assertForbidden();
        $this->actingAs($this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail()))
            ->post(route('quotations.esign.send', [$quotation, $pack]), ['confirm_recipient' => '1'])
            ->assertNotFound();
        $this->assertSame(0, EmailMessage::query()->count());

        $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]))
            ->assertRedirect()
            ->assertSessionHas('signing_url');
        $this->assertSame(0, EmailMessage::query()->count());
    }

    public function test_a_valid_signing_link_opens_documents_without_a_code(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.code@example.com');
        $sent = $this->actingAs($agent)->post(route('quotations.esign.send', [$quotation, $pack]), [
            'confirm_recipient' => '1',
        ]);
        $sent->assertSessionMissing('signing_code');
        $plain = $this->tokenFrom((string) EmailMessage::query()->where('esign_pack_id', $pack->id)->value('body'));

        $this->get(route('esign.review', ['token' => $plain]))
            ->assertOk()
            ->assertSee('Quotation Proposal')
            ->assertSee('Your Signature')
            ->assertDontSee('Enter the test code')
            ->assertDontSee('verification code');
        $this->get(route('esign.review', ['token' => str_repeat('a', 48)]))
            ->assertOk()
            ->assertSee('This signing link is not available')
            ->assertDontSee('Your Signature');
        $this->get(route('esign.document', ['token' => str_repeat('a', 48), 'document' => $pack->document_ids[0]]))
            ->assertNotFound();
        $this->secretsStayOutOfLogs('000000', $plain);
    }

    public function test_production_stays_blocked_without_a_live_mailer_and_separate_channel(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.prod@example.com');
        $this->actingAs($agent)->get(route('quotations.esign.show', $quotation))->assertOk();
        $this->app->instance('env', 'production');

        try {
            app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);
            $this->fail('Production send should have been refused.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('log or array mailer', $exception->errors()['send'][0]);
        }

        $this->assertSame(0, EmailMessage::query()->count());

        $this->liveMailer();
        config(['underwriters.esign_email.authorised' => true]);

        try {
            app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);
            $this->fail('Production send should have been refused without a genuine quotation.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('A genuine insurer quotation has not been selected for customer acceptance.', $exception->errors()['send'][0]);
        }

        $this->assertSame(0, EmailMessage::query()->where('status', 'sent')->count());
    }

    public function test_live_delivery_sends_the_link_by_email_and_the_code_by_sms(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.live@example.com');
        $quotation->customer->mobile = '07700900123';
        $quotation->customer->save();
        $this->actingAs($agent)->get(route('quotations.esign.show', $quotation))->assertOk();
        $sms = new RecordingSmsProvider;
        $this->app->instance(SmsProvider::class, $sms);
        $this->liveMailer();
        config([
            'underwriters.esign_email.authorised' => true,
            'underwriters.esign_verification.authorised' => true,
            'underwriters.esign_verification.channel' => 'sms',
        ]);
        $this->app->instance('env', 'production');

        try {
            app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);
            $this->fail('A live signing request was sent before the insurer quotation was confirmed.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('A genuine insurer quotation has not been selected for customer acceptance.', $exception->errors()['send'][0]);
        }

        $this->confirmPack($quotation, $pack, $agent);
        $result = app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);

        $this->assertNull($result['code']);
        $message = $result['message']->fresh();
        $this->assertSame('sent', $message->status);
        $this->assertSame(['alex.live@example.com'], $message->to_addresses);
        $this->assertSame($pack->id, $message->esign_pack_id);
        $this->assertNotNull($message->provider_message_id);
        $this->assertSame(0, SmsMessage::query()->count());
        $this->assertSame([], RecordingSmsProvider::$bodies);
        $this->assertStringStartsWith('https://', $this->urlFrom((string) $message->body));
        $this->assertSame('email_link', ESignAccessToken::query()->where('esign_pack_id', $pack->id)->value('verification_channel'));
        $plain = $this->tokenFrom((string) $message->body);
        $this->secretsStayOutOfLogs('000000', $plain);
        $this->assertSame(0, DB::table('policies')->count());

        $email = Mail::mailer('approved')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertSame(['alex.live@example.com'], array_map(fn ($address) => $address->getAddress(), $email->getTo()));
        $this->assertStringNotContainsString('verification code', strtolower((string) $email->getHtmlBody()));
    }

    public function test_a_rejected_live_message_is_failed_and_not_marked_sent(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.fail@example.com');
        $quotation->customer->mobile = '07700900123';
        $quotation->customer->save();
        $this->confirmPack($quotation, $pack, $agent);
        $this->actingAs($agent)->get(route('quotations.esign.show', $quotation))->assertOk();
        $this->app->instance(SmsProvider::class, new RecordingSmsProvider);
        Mail::purge('approved');
        Mail::extend('approved', fn () => new class implements TransportInterface
        {
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new TransportException('The mail service timed out.');
            }

            public function __toString(): string
            {
                return 'approved';
            }
        });
        config([
            'mail.default' => 'approved',
            'mail.mailers.approved' => ['transport' => 'approved'],
            'underwriters.outbound_email.live_mailers' => ['approved'],
            'underwriters.esign_email.authorised' => true,
            'underwriters.esign_verification.authorised' => true,
            'underwriters.esign_verification.channel' => 'sms',
        ]);
        $this->app->instance('env', 'production');

        try {
            app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);
            $this->fail('A rejected message should not be accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame('The mail service did not accept the signing request.', $exception->errors()['send'][0]);
        }

        $message = EmailMessage::query()->where('esign_pack_id', $pack->id)->firstOrFail();
        $this->assertSame('failed', $message->status);
        $this->assertSame('The mail service timed out.', $message->error);
        $this->assertNull($message->provider_message_id);
        $this->assertSame(0, EmailMessage::query()->where('status', 'sent')->count());
        $this->assertSame('revoked', $pack->fresh()->status->value);
        $plain = $this->tokenFrom((string) $message->body);
        $this->secretsStayOutOfLogs('000000', $plain);
        $this->assertSame(0, SmsMessage::query()->count());
    }

    public function test_quotation_acceptance_email_does_not_depend_on_sms(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.sms@example.com');
        $quotation->customer->mobile = null;
        $quotation->customer->save();
        $this->confirmPack($quotation, $pack, $agent);
        $this->actingAs($agent)->get(route('quotations.esign.show', $quotation))->assertOk();
        $sms = new RecordingSmsProvider;
        $sms->accept = false;
        $this->app->instance(SmsProvider::class, $sms);
        $this->liveMailer();
        config([
            'underwriters.esign_email.authorised' => true,
            'underwriters.esign_verification.authorised' => false,
            'underwriters.esign_verification.channel' => '',
        ]);
        $this->app->instance('env', 'production');

        $result = app(ESignRequestDispatch::class)->send($quotation->fresh(), $pack->fresh(), $agent);

        $this->assertSame('sent', $result['message']->fresh()->status);
        $this->assertSame(0, SmsMessage::query()->count());
        $this->assertSame([], RecordingSmsProvider::$bodies);
        $this->assertSame(0, DB::table('policies')->count());
    }

    /**
     * @return array{0: User, 1: Quotation, 2: ESignPack}
     */
    private function pack(string $email, bool $complete = true, bool $sample = false): array
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $hbr, 'Casey Agent');
        $scheme = InsurerMatrixEntry::query()->create([
            'brand_id' => $hbr->id,
            'product_code' => 'private_car',
            'name' => 'Allianz',
            'insurer_label' => 'Allianz',
            'source_key' => 'hbr:private_car:request-'.md5($email),
            'contact_emails' => 'workbook@example.com',
            'review_status' => 'pending_review',
            'status' => RecordStatus::Active,
        ]);
        $this->ipid($agent, $scheme, 'Sports IPID', '3', 'IPID-VERSION-3');
        $quotation = $this->quotation($agent, $email);
        $this->risk($quotation, [
            'date_of_birth' => '1992-04-01',
            'sporting_profession' => 'Footballer',
            'team_club' => 'Arsenal',
            'licence_type' => 'full',
            'licence_date' => '2014-04-01',
            'claims' => 'no',
            'convictions' => 'no',
            'make' => 'Ford',
            'model' => 'Focus',
            'registration' => 'AB12CDE',
            'vehicle_value' => '12000',
            'cover_type' => 'comprehensive',
            'inception_date' => '2026-12-01',
            'postcode' => 'SW1A 1AA',
        ]);
        CustomerAddress::query()->create([
            'customer_id' => $quotation->customer_id,
            'type' => 'home',
            'line_1' => '1 Stadium Road',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country' => 'United Kingdom',
            'is_primary' => true,
        ]);
        $payload = [];

        if ($complete || $sample) {
            $payload['ipid_ids'] = [InsurerSchemeDocument::query()->where('name', 'Sports IPID')->where('insurer_matrix_entry_id', $scheme->id)->value('id')];
        }

        if ($sample) {
            $payload['include_sample'] = '1';
        }

        $this->actingAs($agent)->post(route('quotations.esign.store', $quotation), $payload)->assertRedirect();

        return [$agent, $quotation->fresh(), ESignPack::query()->where('quotation_id', $quotation->id)->firstOrFail()];
    }

    private function quotation(User $agent, string $email): Quotation
    {
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Alex',
            'last_name' => 'Sport',
            'email' => $email,
        ])->assertRedirect();

        return Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', $email))->firstOrFail();
    }

    /**
     * @param  array<string, string>  $values
     */
    private function risk(Quotation $quotation, array $values): void
    {
        $version = $quotation->fresh()->latestVersion;
        $proposal = $version->proposal_data;
        $proposal['motor_risk']['values'] = array_merge($proposal['motor_risk']['values'] ?? [], $values);
        $version->proposal_data = $proposal;
        $version->save();
    }

    private function ipid(User $agent, InsurerMatrixEntry $entry, string $name, string $version, string $contents): void
    {
        $path = 'insurer-documents/'.$entry->id.'/'.$version.'.pdf';
        Storage::disk('local')->put($path, $contents);
        InsurerSchemeDocument::query()->create([
            'brand_id' => $entry->brand_id,
            'insurer_matrix_entry_id' => $entry->id,
            'product_code' => 'private_car',
            'category' => 'ipid',
            'name' => $name,
            'version' => $version,
            'status' => RecordStatus::Active,
            'uploaded_by' => $agent->id,
            'original_name' => $name.'.pdf',
            'disk' => 'local',
            'path' => $path,
            'mime' => 'application/pdf',
            'size' => strlen($contents),
        ]);
    }

    private function staff(string $role, Brand $brand, string $name = 'Test Agent'): User
    {
        $user = User::factory()->create([
            'name' => $name,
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

    private function confirmPack(Quotation $quotation, ESignPack $pack, User $agent): void
    {
        $entry = InsurerMatrixEntry::query()->create([
            'brand_id' => $quotation->brand_id,
            'product_code' => 'private_car',
            'name' => 'ERS',
            'insurer_label' => 'ERS',
            'source_key' => 'live-'.$pack->id,
            'review_status' => 'pending_review',
            'status' => RecordStatus::Active,
        ]);
        $confirmation = InsurerQuoteConfirmation::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'insurer_matrix_entry_id' => $entry->id,
            'insurer_name' => 'ERS',
            'insurer_premium' => '600.00',
            'ipt' => '0.00',
            'insurer_fees' => '0.00',
            'customer_premium' => '600.00',
            'cover_start_date' => '2026-12-01',
            'terms' => 'Comprehensive terms recorded for the test.',
            'confirmed_by' => $agent->id,
            'confirmed_at' => now(),
        ]);
        $snapshot = $pack->snapshot;
        $snapshot['facts']['confirmed'] = true;
        $snapshot['facts']['confirmation_id'] = $confirmation->id;
        $snapshot['facts']['insurer'] = 'ERS';
        $snapshot['facts']['premium'] = 'GBP 600.00';
        $pack->snapshot = $snapshot;
        $pack->save();
    }

    private function liveMailer(): void
    {
        Mail::purge('approved');
        Mail::extend('approved', fn () => new ArrayTransport);
        config([
            'mail.default' => 'approved',
            'mail.mailers.approved' => ['transport' => 'approved'],
            'underwriters.outbound_email.live_mailers' => ['approved'],
        ]);
    }

    private function messages(): Collection
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport->messages();
    }

    private function tokenFrom(string $body): string
    {
        $this->assertSame(1, preg_match('#/sign/([A-Za-z0-9]{40,80})#', $body, $matches));

        return $matches[1];
    }

    private function urlFrom(string $body): string
    {
        $this->assertSame(1, preg_match('#https://\S+#', $body, $matches));

        return rtrim($matches[0], '.)');
    }

    private function secretsStayOutOfLogs(string $code, string $token): void
    {
        $activity = Activity::query()->get()->map(fn (Activity $row): string => $row->description.' '.json_encode($row->properties))->implode("\n");
        $audit = CommunicationAuditEvent::query()->get()->map(fn (CommunicationAuditEvent $row): string => json_encode($row->metadata))->implode("\n");
        $this->assertStringNotContainsString($code, $activity);
        $this->assertStringNotContainsString($token, $activity);
        $this->assertStringNotContainsString($code, $audit);
        $this->assertStringNotContainsString($token, $audit);
    }
}

class RecordingSmsProvider implements SmsProvider
{
    public static array $bodies = [];

    public bool $accept = true;

    public function send(SmsMessage $message): array
    {
        self::$bodies[] = (string) $message->body;

        return [
            'sent' => $this->accept,
            'message' => $this->accept ? 'accepted' : 'rejected',
        ];
    }
}

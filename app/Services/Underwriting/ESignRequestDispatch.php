<?php

namespace App\Services\Underwriting;

use App\Communications\NullSmsProvider;
use App\Communications\SmsProvider;
use App\Enums\CommunicationChannel;
use App\Enums\InsurerEmailStatus;
use App\Mail\ESignRequestMail;
use App\Models\Brand;
use App\Models\CommunicationAuditEvent;
use App\Models\Conversation;
use App\Models\EmailMessage;
use App\Models\ESignPack;
use App\Models\InsurerQuoteConfirmation;
use App\Models\MicrosoftMailboxConnection;
use App\Models\Quotation;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Microsoft\Microsoft365MailboxService;
use App\Services\Microsoft\MicrosoftGraphException;
use App\Services\Organisation\BrandCorrespondence;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Emails a signing link through the application mailer.
 * The secure link is the customer's way into the documents. Opening it is not independent proof of legal identity.
 */
class ESignRequestDispatch
{
    public const SUBJECT = 'All Sport Insurance — Please Review and Sign Your Documents';

    public function __construct(
        private ESignSigning $signing,
        private ESignPackBuilder $packs,
        private ActivityRecorder $activity,
        private BrandCorrespondence $correspondence,
        private SmsProvider $sms,
        private Microsoft365MailboxService $mailbox,
        private SigningLinkAddress $links,
    ) {}

    /**
     * @return array{can_send: bool, reason: string, reasons: list<string>, recipient: string, recorded_email: string, mode: string, note: string, email_status: string}
     */
    public function preview(Quotation $quotation, ESignPack $pack): array
    {
        $quotation->loadMissing('customer');
        $recorded = trim((string) $quotation->customer?->email);
        $mode = $this->deliveryMode($quotation);
        $recipient = $mode === 'test' ? $this->testRecipient() : $recorded;
        $reasons = $this->reasons($quotation, $pack, $mode, $recorded, $recipient);
        $latest = $this->latest($pack);

        return [
            'can_send' => $reasons === [] && in_array($mode, ['test', 'live'], true),
            'reason' => implode(' ', $reasons),
            'reasons' => $reasons,
            'recipient' => $recipient,
            'recorded_email' => $recorded,
            'mode' => $mode,
            'note' => $this->note($mode),
            'email_status' => $this->emailStatus($pack, $latest, $reasons),
            'can_resend' => $latest instanceof EmailMessage
                && $pack->status->value !== 'signed'
                && in_array($latest->status, [InsurerEmailStatus::AcceptedByMicrosoft365->value, InsurerEmailStatus::Failed->value], true),
        ];
    }

    /**
     * @return array{message: EmailMessage, code: ?string, mode: string}
     */
    public function sendGraphTest(Quotation $quotation, ESignPack $pack, User $user, bool $resend = false): array
    {
        if (! app()->environment('local')) {
            throw ValidationException::withMessages([
                'send' => 'Test E-Sign Delivery is available only in the local environment.',
            ]);
        }

        if ($user->hasPermission('integrations.manage') !== true) {
            throw ValidationException::withMessages([
                'send' => 'Test E-Sign Delivery is limited to an administrator.',
            ]);
        }

        $quotation->loadMissing('customer');
        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];
        $facts = is_array($snapshot['facts'] ?? null) ? $snapshot['facts'] : [];
        $recipient = strtolower(trim((string) ($snapshot['recipient_email'] ?? '')));
        $allowlist = strtolower($this->testRecipient());
        $connection = $this->graphConnection($quotation);

        if ($pack->quotation_id !== $quotation->id || $pack->status->value === 'signed') {
            throw ValidationException::withMessages([
                'send' => 'This signing pack cannot be emailed.',
            ]);
        }

        if (($facts['journey'] ?? null) !== 'customer_quotation_acceptance' || ($facts['genuine_offer'] ?? false) !== true || ($facts['customer_premium_recorded'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'send' => 'A genuine insurer quotation and the premium offered to the customer are required before a test email can be sent.',
            ]);
        }

        if (filter_var($allowlist, FILTER_VALIDATE_EMAIL) === false || strcasecmp($recipient, $allowlist) !== 0) {
            throw ValidationException::withMessages([
                'recipient_email' => 'Test E-Sign Delivery sends only to the configured test recipient.',
            ]);
        }

        if (! $connection instanceof MicrosoftMailboxConnection) {
            $stored = $this->storedConnection($quotation);

            throw ValidationException::withMessages([
                'send' => $stored instanceof MicrosoftMailboxConnection && $stored->connected()
                    ? 'Reconnect Microsoft 365 and grant Mail.Send before a customer email can be sent. Incoming mail is unchanged.'
                    : 'The All Sport Microsoft 365 mailbox is not connected. No email was sent.',
            ]);
        }

        if ($this->links->testBase() === null) {
            throw ValidationException::withMessages([
                'send' => $this->links->testReason(),
            ]);
        }

        $lock = Cache::lock('esign-email:'.$pack->id, 30);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'send' => 'This signing request is already being submitted.',
            ]);
        }

        try {
            $hash = $this->hash($pack, $recipient).($resend ? ':resend:'.now()->timestamp : '');
            $latest = $this->latest($pack);

            if ($latest instanceof EmailMessage && $latest->status === InsurerEmailStatus::Sending->value) {
                throw ValidationException::withMessages([
                    'send' => 'This signing request is already being submitted.',
                ]);
            }

            if (! $resend && $latest instanceof EmailMessage && str_starts_with((string) $latest->content_hash, $this->hash($pack, $recipient)) && $latest->status === InsurerEmailStatus::AcceptedByMicrosoft365->value) {
                throw ValidationException::withMessages([
                    'send' => 'This signing request was already submitted.',
                ]);
            }

            $snapshot['test_delivery'] = true;
            $pack->snapshot = $snapshot;
            $pack->save();
            $issued = $this->signing->open($pack->fresh() ?? $pack, $user, 'email_link');
            $body = $this->outboundBody($pack->fresh() ?? $pack, $this->messageBody($this->firstName($quotation), $issued['url']), $issued['url']);

            return $this->acceptGraph(
                $quotation,
                $pack->fresh() ?? $pack,
                $user,
                [
                    'recipient' => $recipient,
                    'recorded_email' => strtolower(trim((string) $quotation->customer?->email)),
                    'mode' => 'graph_test',
                ],
                $issued['url'],
                $body,
                $hash,
                $connection,
                true,
                $resend,
                $issued['code'],
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{message: EmailMessage, code: ?string, mode: string}
     */
    public function resend(Quotation $quotation, ESignPack $pack, User $user): array
    {
        if ($pack->status->value === 'signed') {
            throw ValidationException::withMessages([
                'send' => 'A signed pack cannot be resent.',
            ]);
        }

        $latest = $this->latest($pack);

        if (! $latest instanceof EmailMessage || ! in_array($latest->status, [InsurerEmailStatus::AcceptedByMicrosoft365->value, InsurerEmailStatus::Failed->value], true)) {
            throw ValidationException::withMessages([
                'send' => 'Send the invitation before resending it.',
            ]);
        }

        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];

        if (($snapshot['test_delivery'] ?? false) === true) {
            return $this->sendGraphTest($quotation, $pack, $user, true);
        }

        return $this->send($quotation, $pack, $user, true);
    }

    /**
     * @return array{message: EmailMessage, code: ?string, mode: string}
     */
    public function send(Quotation $quotation, ESignPack $pack, User $user, bool $resend = false): array
    {
        $preview = $this->preview($quotation, $pack);

        if (! $preview['can_send']) {
            throw ValidationException::withMessages([
                'send' => $preview['reason'] !== '' ? $preview['reason'] : 'This signing request cannot be sent.',
            ]);
        }

        $lock = Cache::lock('esign-email:'.$pack->id, 20);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'send' => 'This signing request is already being submitted.',
            ]);
        }

        try {
            $preview = $this->preview($quotation, $pack);

            if (! $preview['can_send']) {
                throw ValidationException::withMessages([
                    'send' => $preview['reason'] !== '' ? $preview['reason'] : 'This signing request cannot be sent.',
                ]);
            }

            $hash = $this->hash($pack, $preview['recipient']);
            $latest = $this->latest($pack);

            if ($latest instanceof EmailMessage && $latest->status === InsurerEmailStatus::Sending->value) {
                throw ValidationException::withMessages([
                    'send' => 'This signing request is already being submitted.',
                ]);
            }

            if (! $resend && $latest instanceof EmailMessage && $latest->content_hash === $hash && in_array($latest->status, [InsurerEmailStatus::Sent->value, InsurerEmailStatus::TestSubmitted->value, InsurerEmailStatus::AcceptedByMicrosoft365->value], true)) {
                throw ValidationException::withMessages([
                    'send' => 'This signing request was already submitted.',
                ]);
            }

            $issued = $this->signing->open($pack, $user, 'email_link');
            $body = $this->outboundBody($pack, $this->messageBody($this->firstName($quotation), $issued['url']), $issued['url']);
            $connection = $this->graphConnection($quotation);

            if ($preview['mode'] === 'live' && $connection instanceof MicrosoftMailboxConnection) {
                return $this->acceptGraph($quotation, $pack, $user, $preview, $issued['url'], $body, $hash, $connection, false, $resend);
            }

            $message = $this->record($quotation, $pack, $user, $preview, InsurerEmailStatus::Sending, $body, $hash, null);
            $sender = $this->sender($quotation);
            $sent = null;

            try {
                $sent = Mail::mailer()->send(new ESignRequestMail(
                    mailSubject: $this->outboundSubject($pack),
                    mailBody: $body,
                    signingUrl: $issued['url'],
                    fromAddress: $sender['address'],
                    fromName: $sender['name'],
                    toAddress: $preview['recipient'],
                ));
            } catch (TransportExceptionInterface|Throwable $exception) {
                $this->fail($quotation, $pack, $user, $message, $exception);
            }

            if (! $sent instanceof SentMessage || ($preview['mode'] === 'live' && ! $this->genuineDelivery())) {
                $this->fail($quotation, $pack, $user, $message, new \RuntimeException('The mail service did not accept the message.'));
            }

            $accepted = $preview['mode'] === 'test' ? InsurerEmailStatus::TestSubmitted : InsurerEmailStatus::Sent;
            $message->fill([
                'status' => $accepted->value,
                'from_address' => $sender['address'],
                'sent_at' => now(),
                'provider_message_id' => $sent->getMessageId(),
                'error' => null,
            ])->save();
            $this->audit($quotation, $message, $user, 'esign_request_accepted');
            $this->activity->record(
                $quotation,
                'esign_request.accepted',
                $accepted === InsurerEmailStatus::Sent
                    ? 'The mail service accepted the signing request for '.$pack->reference.'. Delivery is not confirmed. The customer opens the documents from the secure email link.'
                    : 'Test submitted for '.$pack->reference.'. The application mailer recorded the signing link and did not deliver it.',
                $pack->customer_id,
                ['email_message_id' => $message->id, 'esign_pack_id' => $pack->id, 'version' => $pack->version_number, 'provider_message_id' => $message->provider_message_id],
            );

            return [
                'message' => $message,
                'code' => null,
                'mode' => $preview['mode'],
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(Quotation $quotation): array
    {
        $messages = EmailMessage::query()
            ->whereNotNull('esign_pack_id')
            ->whereHas('conversation', fn ($query) => $query->where('quotation_id', $quotation->id))
            ->with('initiator')
            ->orderBy('created_at')
            ->get();
        $packs = ESignPack::query()->whereIn('id', $messages->pluck('esign_pack_id'))->get()->keyBy('id');
        $rows = [];

        foreach ($messages as $message) {
            $snapshot = is_array($message->document_snapshot) ? $message->document_snapshot : [];
            $pack = $packs->get($message->esign_pack_id);
            $rows[] = [
                'pack_id' => (string) $message->esign_pack_id,
                'pack_reference' => (string) ($snapshot['pack_reference'] ?? ''),
                'pack_version' => (string) ($snapshot['pack_version'] ?? ''),
                'status' => InsurerEmailStatus::tryFrom((string) $message->status)?->label() ?? (string) $message->status,
                'to' => implode(', ', $message->to_addresses ?? []),
                'recorded_email' => (string) ($snapshot['recorded_customer_email'] ?? ''),
                'subject' => (string) $message->subject,
                'body' => (string) $message->body,
                'at' => $message->sent_at ?? $message->failed_at ?? $message->created_at,
                'by' => $message->initiator?->name,
                'provider_message_id' => $message->provider_message_id,
                'delivery_note' => match ($message->status) {
                    InsurerEmailStatus::TestSubmitted->value => 'Test submitted. The application mailer recorded the email and did not deliver it.',
                    InsurerEmailStatus::Sent->value => 'The mail service accepted this message for submission. Delivery is not confirmed.',
                    InsurerEmailStatus::AcceptedByMicrosoft365->value => 'Microsoft 365 accepted this message. Delivery is not confirmed.',
                    default => null,
                },
                'error' => $message->error,
                'can_resend' => $pack instanceof ESignPack
                    && $pack->status->value !== 'signed'
                    && in_array($message->status, [InsurerEmailStatus::AcceptedByMicrosoft365->value, InsurerEmailStatus::Failed->value], true),
            ];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function reasons(Quotation $quotation, ESignPack $pack, string $mode, string $recorded, string $recipient): array
    {
        $reasons = [];

        if ($pack->quotation_id !== $quotation->id || $pack->brand_id !== $quotation->brand_id) {
            $reasons[] = 'This pack does not belong to the quotation.';
        }

        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];
        $acceptancePack = (($snapshot['facts']['journey'] ?? null) === 'customer_quotation_acceptance');

        if (! $acceptancePack && config('underwriters.esign_declaration.approved') !== true) {
            $reasons[] = 'The declaration has not been approved for customer signing.';
        }

        if (($snapshot['complete'] ?? false) !== true || ($snapshot['sample'] ?? false) === true || ! filled($snapshot['declaration'] ?? null)) {
            $reasons[] = 'A signing request can be sent for a complete current pack only.';
        }

        if ($pack->risk_hash !== $this->packs->currentRiskHash($quotation)) {
            $reasons[] = 'This document pack is outdated. Save a new version before sending a signing request.';
        }

        if (! in_array($pack->status->value, ['ready_for_signing', 'awaiting_signature', 'expired', 'revoked'], true)) {
            $reasons[] = 'A signing request can be sent for a complete current pack only.';
        }

        if (filter_var($recorded, FILTER_VALIDATE_EMAIL) === false) {
            $reasons[] = 'The customer does not have a valid email address.';
        }

        if ($this->firstName($quotation) === '') {
            $reasons[] = 'The customer first name is not recorded.';
        }

        if ($mode === 'test') {
            if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
                $reasons[] = 'The safe test recipient is not configured.';
            } elseif (strcasecmp($recipient, $recorded) === 0) {
                $reasons[] = 'The safe test recipient must be different from the customer\'s email address.';
            }
        }

        if ($mode === 'live') {
            $facts = is_array($pack->snapshot['facts'] ?? null) ? $pack->snapshot['facts'] : [];
            $acceptance = ($facts['journey'] ?? null) === 'customer_quotation_acceptance'
                && ($facts['genuine_offer'] ?? false) === true
                && ($facts['customer_premium_recorded'] ?? false) === true
                && config('underwriters.esign_quotation_acceptance.approved') === true;

            if (! $acceptance && ! InsurerQuoteConfirmation::recordedFor($pack, $facts)) {
                $reasons[] = 'A genuine insurer quotation has not been selected for customer acceptance.';
            }

            if (($facts['journey'] ?? null) === 'customer_quotation_acceptance' && config('underwriters.esign_quotation_acceptance.approved') !== true) {
                $reasons[] = 'The quotation acceptance declaration has not been approved.';
            }

            if (($facts['journey'] ?? null) === 'customer_quotation_acceptance') {
                $genuineIpid = false;

                foreach ((array) ($snapshot['ipids'] ?? []) as $ipid) {
                    if (is_array($ipid) && ($ipid['sample'] ?? false) !== true && filled($ipid['document_id'] ?? null)) {
                        $genuineIpid = true;
                    }
                }

                if (! $genuineIpid) {
                    $reasons[] = 'A genuine IPID is not on the prepared pack.';
                }
            }

            if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
                $reasons[] = 'The customer does not have a valid email address.';
            }

            $connected = $this->storedConnection($quotation);

            if ($connected instanceof MicrosoftMailboxConnection && $connected->connected()) {
                if (! $connected->mailSendGranted()) {
                    $reasons[] = 'Reconnect Microsoft 365 and grant Mail.Send before a customer email can be sent. Incoming mail is unchanged.';
                } elseif ($this->links->base() === null) {
                    $reasons[] = $this->links->reason();
                }
            }
        }

        if ($mode === 'blocked') {
            $reasons[] = $this->blockedReason($quotation);
        }

        if (filter_var($this->sender($quotation)['address'], FILTER_VALIDATE_EMAIL) === false) {
            $reasons[] = 'The application sender address is not valid.';
        }

        return array_values(array_unique($reasons));
    }

    private function blockedReason(Quotation $quotation): string
    {
        $mailer = (string) config('mail.default');
        $testing = app()->environment(['local', 'testing']);
        $connected = $this->storedConnection($quotation);

        if (! $testing && $connected instanceof MicrosoftMailboxConnection && $connected->connected() && ! $connected->mailSendGranted()) {
            return 'Reconnect Microsoft 365 and grant Mail.Send before a customer email can be sent. Incoming mail is unchanged.';
        }

        if (! $testing && $connected instanceof MicrosoftMailboxConnection && $connected->mailSendGranted() && $this->links->base() === null) {
            return $this->links->reason();
        }

        if (! $testing && in_array($mailer, ['array', 'log'], true)) {
            return 'Production messages cannot be sent through the log or array mailer.';
        }

        if (! $testing && ! $this->genuineDelivery()) {
            return 'Production customer email needs an approved live mailer in EOLAS_INSURER_EMAIL_LIVE_MAILERS. The log and array mailers cannot be used.';
        }

        if (! $testing && config('underwriters.esign_email.authorised') !== true) {
            return 'Customer e-sign email is not authorised. Set EOLAS_ESIGN_EMAIL_AUTHORISED=true only after the sender and live mailer are approved.';
        }

        if ($testing && ! in_array($mailer, ['array', 'log'], true)) {
            return 'Development sends the signing link only through the log or array mailer to the safe test recipient.';
        }

        return 'This signing request cannot be sent with the current email and verification configuration.';
    }

    private function deliveryMode(Quotation $quotation): string
    {
        $mailer = (string) config('mail.default');
        $testing = app()->environment(['local', 'testing']);

        if ($testing && in_array($mailer, ['array', 'log'], true)) {
            return 'test';
        }

        $graph = $this->graphConnection($quotation);

        if (! $testing && $graph instanceof MicrosoftMailboxConnection && $this->links->base() !== null && config('underwriters.esign_email.authorised') === true) {
            return 'live';
        }

        if (! $testing && $this->genuineDelivery() && config('underwriters.esign_email.authorised') === true) {
            return 'live';
        }

        return 'blocked';
    }

    private function genuineDelivery(): bool
    {
        $mailer = (string) config('mail.default');
        $live = config('underwriters.outbound_email.live_mailers', []);

        return ! in_array($mailer, ['array', 'log'], true)
            && is_array($live)
            && in_array($mailer, $live, true);
    }

    private function testRecipient(): string
    {
        return strtolower(trim((string) config('underwriters.esign_email.test_recipient')));
    }

    private function firstName(Quotation $quotation): string
    {
        return trim((string) $quotation->customer?->first_name);
    }

    private function note(string $mode): string
    {
        if ($mode === 'test') {
            return 'Development sends this secure link to the safe test recipient through the application mailer. The customer email address is not used. Opening the link is not independent proof of the signer\'s legal identity, and acceptance by the log or array mailer is not delivery.';
        }

        if ($mode === 'live') {
            return 'The secure signing link will be emailed to the customer. Opening the link is not independent proof of the signer\'s legal identity. Signing does not confirm or start insurance cover.';
        }

        return '';
    }

    private function emailStatus(ESignPack $pack, ?EmailMessage $latest, array $reasons): string
    {
        if ($latest instanceof EmailMessage) {
            return InsurerEmailStatus::tryFrom((string) $latest->status)?->label() ?? (string) $latest->status;
        }

        if ($reasons === [] && in_array($pack->status->value, ['ready_for_signing', 'expired', 'revoked'], true)) {
            return 'Prepared';
        }

        return 'Not sent';
    }

    /**
     * @param  array{recipient: string, recorded_email: string, mode: string}  $preview
     * @return array{message: EmailMessage, code: ?string, mode: string}
     */
    private function acceptGraph(
        Quotation $quotation,
        ESignPack $pack,
        User $user,
        array $preview,
        string $issuedUrl,
        string $body,
        string $hash,
        MicrosoftMailboxConnection $connection,
        bool $test,
        bool $resend = false,
        ?string $code = null,
    ): array {
        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];

        if (! $test && (($snapshot['sample'] ?? false) === true || ($snapshot['complete'] ?? false) !== true)) {
            throw ValidationException::withMessages([
                'send' => 'A signing request can be sent for a complete current pack only.',
            ]);
        }

        $public = $this->links->urlFor($issuedUrl, $test);

        if ($public === null) {
            if ($pack->fresh()?->status?->value === 'awaiting_signature') {
                $this->signing->revoke($pack->fresh(), $user);
            }

            throw ValidationException::withMessages([
                'send' => $test ? $this->links->testReason() : $this->links->reason(),
            ]);
        }

        $body = str_replace($issuedUrl, $public, $body);

        if (! str_contains($body, $public)) {
            $body .= "\n\n".$public;
        }

        if ($test) {
            $subject = $this->outboundSubject($pack);
            $subject = str_starts_with($subject, 'TEST ONLY') ? $subject : 'TEST ONLY — '.$subject;
            $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];
            $snapshot['email_subject'] = $subject;
            $snapshot['test_delivery'] = true;
            $pack->snapshot = $snapshot;
            $pack->save();
            $body = str_contains($body, 'TEST ONLY')
                ? $body
                : "TEST ONLY. This is not a customer acceptance and it does not arrange insurance.\n\n".$body;
        }

        $message = $this->record($quotation, $pack, $user, $preview, InsurerEmailStatus::Sending, $body, $hash, null);

        try {
            $result = $this->mailbox->sendQuotationInvitation($connection, $preview['recipient'], $this->outboundSubject($pack), $body);
        } catch (MicrosoftGraphException $exception) {
            $this->fail($quotation, $pack, $user, $message, $exception);
        }

        if ($result['http_status'] !== 202 || $result['delivered'] !== false) {
            $this->fail($quotation, $pack, $user, $message, new MicrosoftGraphException('Microsoft 365 did not accept the email. Delivery was not confirmed.'));
        }

        $message->fill([
            'status' => InsurerEmailStatus::AcceptedByMicrosoft365->value,
            'from_address' => strtolower((string) $connection->mailbox),
            'sent_at' => now(),
            'provider_message_id' => null,
            'error' => null,
        ])->save();
        $stored = is_array($message->document_snapshot) ? $message->document_snapshot : [];
        $stored['graph_http_status'] = 202;
        $stored['delivered'] = false;
        $stored['resend'] = $resend;
        $message->document_snapshot = $stored;
        $message->save();
        $this->audit($quotation, $message, $user, $resend ? 'esign_request_resent' : 'esign_request_accepted');
        $this->activity->record(
            $quotation,
            $test ? 'esign_request.test_accepted' : 'esign_request.accepted',
            $test
                ? 'Microsoft 365 accepted a TEST ONLY signing email for '.$pack->reference.'. Delivery is not confirmed. This is not customer acceptance.'
                : 'Microsoft 365 accepted the signing request for '.$pack->reference.'. Delivery is not confirmed. The customer opens the documents from the secure email link.',
            $pack->customer_id,
            ['email_message_id' => $message->id, 'esign_pack_id' => $pack->id, 'version' => $pack->version_number, 'resend' => $resend],
        );

        return [
            'message' => $message->fresh() ?? $message,
            'code' => $test ? $code : null,
            'mode' => $test ? 'graph_test' : 'live',
        ];
    }

    private function graphConnection(Quotation $quotation): ?MicrosoftMailboxConnection
    {
        $connection = $this->storedConnection($quotation);

        return $connection instanceof MicrosoftMailboxConnection && $connection->connected() && $connection->mailSendGranted()
            ? $connection
            : null;
    }

    private function storedConnection(Quotation $quotation): ?MicrosoftMailboxConnection
    {
        $connection = MicrosoftMailboxConnection::query()->where('brand_id', $quotation->brand_id)->first();

        return $connection instanceof MicrosoftMailboxConnection ? $connection : null;
    }

    private function latest(ESignPack $pack): ?EmailMessage
    {
        $message = EmailMessage::query()
            ->where('esign_pack_id', $pack->id)
            ->orderByDesc('id')
            ->first();

        return $message instanceof EmailMessage ? $message : null;
    }

    private function hash(ESignPack $pack, string $recipient): string
    {
        return hash('sha256', (string) json_encode([
            'pack' => $pack->id,
            'version' => $pack->version_number,
            'to' => strtolower($recipient),
            'subject' => self::SUBJECT,
        ], JSON_THROW_ON_ERROR));
    }

    public function draftBody(Quotation $quotation): string
    {
        $name = $this->firstName($quotation);

        return 'Hi '.($name !== '' ? $name : 'there').",\n\n"
            ."We have prepared your insurance proposal documents for review.\n\n"
            ."The documents are the Quotation Proposal, the Statement of Fact and the Insurance Product Information Document. You can read and download each one after a secure check.\n\n"
            ."Review & Sign Documents\n"
            ."[The secure link is added when this request is sent.]\n\n"
            ."Signing authorises All Sport Insurance to proceed with arranging the policy. It does not start cover. Cover begins only when All Sport confirms that the policy has been arranged.\n\n"
            ."Thanks,\n\n"
            .'All Sport Insurance';
    }

    private function outboundSubject(ESignPack $pack): string
    {
        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];
        $subject = trim((string) ($snapshot['email_subject'] ?? ''));

        return $subject !== '' ? $subject : self::SUBJECT;
    }

    private function outboundBody(ESignPack $pack, string $fallback, string $url): string
    {
        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];
        $stored = trim((string) ($snapshot['email_body'] ?? ''));

        if ($stored === '') {
            return $fallback;
        }

        $body = str_replace('[The secure link is added when this request is sent.]', $url, $stored);

        if (! str_contains($body, $url)) {
            $body .= "\n\nReview & Sign Documents\n".$url;
        }

        return $body;
    }

    private function messageBody(string $firstName, string $url): string
    {
        return "Hi {$firstName},\n\n"
            ."We have prepared your insurance proposal documents for review.\n\n"
            ."Please use the secure link below to review your quotation/proposal information, Statement of Fact and relevant Insurance Product Information Documents.\n\n"
            ."Once you have checked the information, you can sign electronically using your finger, mouse or stylus.\n\n"
            ."If any of the details are incorrect, please let us know before signing.\n\n"
            ."Review and Sign Documents\n"
            ."{$url}\n\n"
            ."Please note that signing your documents does not mean insurance cover has been accepted or started.\n\n"
            ."Thanks,\n\n"
            .'All Sport Insurance';
    }

    private function undeliveredBody(ESignPack $pack): string
    {
        return 'The signing request for '.$pack->reference.' was not emailed because the verification code could not be sent by SMS.';
    }

    /**
     * @param  array{recipient: string, recorded_email: string, mode: string}  $preview
     */
    private function record(
        Quotation $quotation,
        ESignPack $pack,
        User $user,
        array $preview,
        InsurerEmailStatus $status,
        string $body,
        string $hash,
        ?string $error,
    ): EmailMessage {
        $conversation = Conversation::query()->firstOrCreate(
            [
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'channel' => CommunicationChannel::Email,
                'subject' => $this->outboundSubject($pack),
            ],
            [
                'customer_id' => $quotation->customer_id,
                'status' => 'open',
                'assigned_user_id' => $user->id,
            ],
        );
        $conversation->participants()->firstOrCreate(
            ['address' => $preview['recipient'], 'role' => 'to'],
            ['participant_type' => 'customer', 'name' => $quotation->customer?->display_name],
        );

        return $conversation->emails()->create([
            'esign_pack_id' => $pack->id,
            'initiated_by' => $user->id,
            'direction' => 'outbound',
            'from_address' => $this->sender($quotation)['address'],
            'to_addresses' => [$preview['recipient']],
            'cc_addresses' => [],
            'subject' => $this->outboundSubject($pack),
            'body' => $body,
            'status' => $status->value,
            'method' => 'eolas',
            'error' => $error,
            'document_snapshot' => [
                'pack_reference' => $pack->reference,
                'pack_version' => $pack->version_number,
                'recorded_customer_email' => $preview['recorded_email'],
                'delivery' => $preview['mode'],
            ],
            'content_hash' => $hash,
            'failed_at' => $status === InsurerEmailStatus::Failed ? now() : null,
        ]);
    }

    private function fail(Quotation $quotation, ESignPack $pack, User $user, EmailMessage $message, Throwable $exception): never
    {
        $message->fill([
            'status' => InsurerEmailStatus::Failed->value,
            'error' => $this->safeError($exception),
            'failed_at' => now(),
        ])->save();

        if ($pack->fresh()?->status?->value === 'awaiting_signature') {
            $this->signing->revoke($pack->fresh(), $user);
        }

        $this->audit($quotation, $message, $user, 'esign_request_failed');
        $this->activity->record(
            $quotation,
            'esign_request.failed',
            'The signing request for '.$pack->reference.' was not accepted by the mail service.',
            $pack->customer_id,
            ['email_message_id' => $message->id, 'esign_pack_id' => $pack->id, 'version' => $pack->version_number],
        );

        throw ValidationException::withMessages([
            'send' => $exception instanceof MicrosoftGraphException
                ? $exception->getMessage()
                : 'The mail service did not accept the signing request.',
        ]);
    }

    private function deliverCode(Quotation $quotation, ESignPack $pack, User $user, string $code): bool
    {
        $mobile = trim((string) $quotation->customer?->mobile);
        $minutes = max(1, (int) config('underwriters.esign_code_minutes', 15));
        $conversation = Conversation::query()->firstOrCreate(
            [
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'channel' => CommunicationChannel::Sms,
                'subject' => 'Customer e-sign verification',
            ],
            [
                'customer_id' => $quotation->customer_id,
                'status' => 'open',
                'assigned_user_id' => $user->id,
            ],
        );
        $delivery = new SmsMessage([
            'to_number' => $mobile,
            'body' => 'Your All Sport document check code is '.$code.'. It expires in '.$minutes.' minutes.',
        ]);
        $result = $this->sms->send($delivery);
        $accepted = ($result['sent'] ?? false) === true && ! $this->sms instanceof NullSmsProvider;
        $conversation->smsMessages()->create([
            'direction' => 'outbound',
            'to_number' => $mobile,
            'body' => 'A verification code for '.$pack->reference.' was submitted by SMS. The code is not stored.',
            'status' => $accepted ? 'accepted' : 'failed',
            'sent_at' => $accepted ? now() : null,
        ]);

        return $accepted;
    }

    /**
     * @return array{address: string, name: string}
     */
    private function sender(Quotation $quotation): array
    {
        $brand = $quotation->brand;

        if ($brand instanceof Brand && $this->correspondence->confirmed($brand) && filter_var((string) $brand->email, FILTER_VALIDATE_EMAIL)) {
            return [
                'address' => (string) $brand->email,
                'name' => $brand->name,
            ];
        }

        return [
            'address' => (string) config('mail.from.address'),
            'name' => $brand instanceof Brand && $brand->name !== '' ? $brand->name : (string) config('mail.from.name'),
        ];
    }

    private function safeError(Throwable $exception): string
    {
        $message = trim($exception->getMessage());

        if ($message === '' || str_contains(strtolower($message), 'password') || str_contains(strtolower($message), 'secret') || str_contains(strtolower($message), 'code')) {
            return 'The submission failed.';
        }

        return mb_substr($message, 0, 300);
    }

    private function audit(Quotation $quotation, EmailMessage $message, User $user, string $event): void
    {
        CommunicationAuditEvent::query()->create([
            'brand_id' => $quotation->brand_id,
            'conversation_id' => $message->conversation_id,
            'message_type' => EmailMessage::class,
            'message_id' => $message->id,
            'event' => $event,
            'actor_id' => $user->id,
            'metadata' => [
                'quotation_id' => $quotation->id,
                'esign_pack_id' => $message->esign_pack_id,
                'status' => $message->status,
                'method' => $message->method,
                'provider_message_id' => $message->provider_message_id,
            ],
            'occurred_at' => now(),
        ]);
    }
}

<?php

namespace App\Services\Underwriting;

use App\Enums\CommunicationChannel;
use App\Enums\InsurerEmailStatus;
use App\Mail\InsurerQuotationMail;
use App\Models\Brand;
use App\Models\CommunicationAuditEvent;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\EmailMessage;
use App\Models\InsurerShortlistItem;
use App\Models\Quotation;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Organisation\BrandCorrespondence;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

class InsurerEmailDispatch
{
    private const MAILTO_LIMIT = 1800;

    /**
     * @var list<string>
     */
    private const ALLOWED_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx'];

    /**
     * @var list<string>
     */
    private const ALLOWED_MIMES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    public function __construct(
        private ActivityRecorder $activity,
        private BrandCorrespondence $correspondence,
    ) {}

    /**
     * @return array{enabled: bool, reason: string}
     */
    public function available(): array
    {
        $mailer = (string) config('mail.default');
        $safe = config('underwriters.outbound_email.safe_mailers', ['array', 'log']);
        $authorised = config('underwriters.outbound_email.authorised') === true;

        if (! $authorised) {
            return [
                'enabled' => false,
                'reason' => 'Send via Eòlas is unavailable because outgoing insurer email is not authorised. No message is delivered to an insurer.',
            ];
        }

        if (! is_array($safe) || ! in_array($mailer, $safe, true)) {
            return [
                'enabled' => false,
                'reason' => 'Send via Eòlas is unavailable because '.$mailer.' is not an approved test mailer. No message is delivered to an insurer.',
            ];
        }

        if (filter_var((string) config('mail.from.address'), FILTER_VALIDATE_EMAIL) === false) {
            return [
                'enabled' => false,
                'reason' => 'Send via Eòlas is unavailable because the application sender address is not valid.',
            ];
        }

        return [
            'enabled' => true,
            'reason' => 'Send via Eòlas uses the application test mailer ('.$mailer.'). Acceptance means the mail service accepted the message for submission. It does not confirm delivery to the insurer.',
        ];
    }

    public function label(InsurerShortlistItem $item): string
    {
        $latest = $item->relationLoaded('emails') ? $item->emails->first() : $item->emails()->first();

        if ($latest instanceof EmailMessage) {
            $status = InsurerEmailStatus::tryFrom((string) $latest->status);

            if ($status instanceof InsurerEmailStatus && $status !== InsurerEmailStatus::Draft) {
                return $status->label();
            }
        }

        return $item->hasDraft() ? InsurerEmailStatus::Draft->label() : 'No draft';
    }

    /**
     * @return array{url: ?string, too_long: bool}
     */
    public function mailto(InsurerShortlistItem $item): array
    {
        $to = $this->addresses($item->draft_to);
        $cc = $this->addresses($item->draft_cc);
        $query = http_build_query(array_filter([
            'cc' => $cc === [] ? null : implode(',', $cc),
            'subject' => (string) $item->draft_subject,
            'body' => (string) $item->draft_body,
        ], fn (mixed $value): bool => $value !== null && $value !== ''), '', '&', PHP_QUERY_RFC3986);
        $url = 'mailto:'.implode(',', $to).($query !== '' ? '?'.$query : '');

        if (strlen($url) > self::MAILTO_LIMIT) {
            return ['url' => null, 'too_long' => true];
        }

        return ['url' => $url, 'too_long' => false];
    }

    public function handoff(Quotation $quotation, InsurerShortlistItem $item, User $user): EmailMessage
    {
        $this->requireDraft($item);
        $files = $this->attachmentSnapshot($quotation, $item, false);
        $link = $this->mailto($item);
        $note = $link['too_long']
            ? 'The saved email is too long for a reliable mailto link. It was not shortened. Copy the full email into the mail programme. Attachments must be added manually.'
            : null;
        $message = $this->record($quotation, $item, $user, 'mailto', InsurerEmailStatus::OpenedInEmailClient, $files, $note);
        $message->handed_off_at = now();
        $message->save();
        $item->draft_status = InsurerEmailStatus::OpenedInEmailClient->value;
        $item->save();
        $this->audit($quotation, $message, $user, 'insurer_email_opened');
        $this->activity->record(
            $quotation,
            'insurer_email.opened',
            'Opened the '.($item->entry?->displayName() ?? 'insurer').' quotation email in an email client. This does not confirm it was sent.',
            $quotation->customer_id,
            ['email_message_id' => $message->id, 'scheme_id' => $item->insurer_matrix_entry_id],
        );

        return $message;
    }

    public function send(Quotation $quotation, InsurerShortlistItem $item, User $user): EmailMessage
    {
        $availability = $this->available();

        if (! $availability['enabled']) {
            throw ValidationException::withMessages([
                'send' => $availability['reason'],
            ]);
        }

        $this->requireDraft($item);
        $lock = Cache::lock('insurer-email:'.$item->id, 20);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'send' => 'This email is already being submitted.',
            ]);
        }

        try {
            $files = $this->attachmentSnapshot($quotation, $item, true);
            $hash = $this->hash($item, $files);
            $latest = $item->emails()->first();

            if ($latest instanceof EmailMessage && $latest->status === InsurerEmailStatus::Sending->value) {
                throw ValidationException::withMessages([
                    'send' => 'This email is already being submitted.',
                ]);
            }

            if ($latest instanceof EmailMessage && in_array($latest->status, [InsurerEmailStatus::Sent->value, InsurerEmailStatus::TestSubmitted->value], true) && $latest->content_hash === $hash) {
                throw ValidationException::withMessages([
                    'send' => 'This email was already submitted. Edit the draft before sending it again.',
                ]);
            }

            $message = $this->record($quotation, $item, $user, 'eolas', InsurerEmailStatus::Sending, $files, null, $hash);
            $sender = $this->sender($quotation);
            $message->from_address = $sender['address'];
            $message->save();

            try {
                $sent = Mail::mailer()->send(new InsurerQuotationMail(
                    mailSubject: (string) $item->draft_subject,
                    mailBody: (string) $item->draft_body,
                    fromAddress: $sender['address'],
                    fromName: $sender['name'],
                    toAddresses: $this->addresses($item->draft_to),
                    ccAddresses: $this->addresses($item->draft_cc),
                    files: array_map(fn (array $file): array => [
                        'disk' => $file['disk'],
                        'path' => $file['path'],
                        'name' => $file['name'],
                        'mime' => $file['mime'],
                    ], $files),
                ));
            } catch (TransportExceptionInterface|Throwable $exception) {
                return $this->fail($quotation, $item, $user, $message, $exception);
            }

            if (! $sent instanceof SentMessage) {
                return $this->fail($quotation, $item, $user, $message, new \RuntimeException('The mail service did not accept the message.'));
            }

            $accepted = $this->genuineDelivery() ? InsurerEmailStatus::Sent : InsurerEmailStatus::TestSubmitted;
            $message->fill([
                'status' => $accepted->value,
                'sent_at' => now(),
                'provider_message_id' => $sent->getMessageId(),
                'error' => null,
            ])->save();
            $item->draft_status = $accepted->value;
            $item->save();
            $this->audit($quotation, $message, $user, 'insurer_email_accepted');
            $this->activity->record(
                $quotation,
                'insurer_email.accepted',
                $accepted === InsurerEmailStatus::Sent
                    ? 'The mail service accepted the '.($item->entry?->displayName() ?? 'insurer').' quotation email for submission. Delivery is not confirmed.'
                    : 'Test submitted for the '.($item->entry?->displayName() ?? 'insurer').' quotation email. The application mailer did not deliver it.',
                $quotation->customer_id,
                ['email_message_id' => $message->id, 'provider_message_id' => $message->provider_message_id],
            );

            return $message;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(Quotation $quotation): array
    {
        $items = InsurerShortlistItem::query()
            ->where('quotation_id', $quotation->id)
            ->with(['entry', 'preparedBy', 'emails.initiator'])
            ->get()
            ->sortBy(fn (InsurerShortlistItem $item): string => $item->entry?->name ?? '');
        $rows = [];

        foreach ($items as $item) {
            if (! $item->hasDraft() && $item->emails->isEmpty()) {
                continue;
            }

            $attempts = [];

            foreach ($item->emails as $email) {
                $attempts[] = [
                    'status' => InsurerEmailStatus::tryFrom((string) $email->status)?->label() ?? (string) $email->status,
                    'method' => match ($email->method) {
                        'mailto' => 'Email client',
                        'microsoft_graph' => 'Microsoft 365',
                        default => 'Eòlas',
                    },
                    'from' => (string) $email->from_address,
                    'to' => implode(', ', $email->to_addresses ?? []),
                    'cc' => implode(', ', $email->cc_addresses ?? []),
                    'subject' => (string) $email->subject,
                    'body' => (string) $email->body,
                    'documents' => collect($email->document_snapshot ?? [])->pluck('name')->filter()->values()->all(),
                    'at' => $email->sent_at ?? $email->handed_off_at ?? $email->failed_at ?? $email->created_at,
                    'by' => $email->initiator?->name,
                    'provider_message_id' => $email->provider_message_id,
                    'delivery_note' => match ($email->status) {
                        InsurerEmailStatus::TestSubmitted->value => 'Test submitted. This mailer does not deliver email.',
                        InsurerEmailStatus::Sent->value => 'The mail service accepted this message for submission. Delivery is not confirmed.',
                        default => null,
                    },
                    'error' => $email->error,
                ];
            }

            $rows[] = [
                'name' => $item->entry?->displayName() ?? 'Insurer',
                'scheme_id' => $item->insurer_matrix_entry_id,
                'prepared_by' => $item->preparedBy?->name,
                'prepared_at' => $item->draft_prepared_at,
                'edited_at' => $item->draft_edited_at,
                'status' => $this->label($item),
                'attempts' => $attempts,
            ];
        }

        return $rows;
    }

    private function requireDraft(InsurerShortlistItem $item): void
    {
        if (! $item->hasDraft() || $this->addresses($item->draft_to) === [] || ! filled($item->draft_subject) || ! filled($item->draft_body)) {
            throw ValidationException::withMessages([
                'send' => 'Save the email draft before opening or sending it.',
            ]);
        }
    }

    /**
     * @return list<array{id: string, name: string, path: string, disk: string, mime: string, size: int, version: ?string, scheme_document_id: ?string}>
     */
    private function attachmentSnapshot(Quotation $quotation, InsurerShortlistItem $item, bool $required): array
    {
        $ids = array_values(array_filter(
            $item->draft_document_ids ?? [],
            fn (mixed $id): bool => is_string($id) && $id !== '',
        ));

        if ($ids === []) {
            return [];
        }

        $documents = Document::query()->whereIn('id', $ids)->get()->keyBy('id');
        $files = [];

        foreach ($ids as $id) {
            $document = $documents->get($id);
            $files[] = $this->checkedFile($quotation, $item, $document instanceof Document ? $document : null, $required);
        }

        return $files;
    }

    /**
     * @return array{id: string, name: string, path: string, disk: string, mime: string, size: int, version: ?string, scheme_document_id: ?string}
     */
    private function checkedFile(Quotation $quotation, InsurerShortlistItem $item, ?Document $document, bool $required): array
    {
        $invalid = $document === null
            || $document->quotation_id !== $quotation->id
            || $document->brand_id !== $quotation->brand_id
            || $document->insurer_matrix_entry_id !== $item->insurer_matrix_entry_id
            || $document->disk !== 'local'
            || str_contains((string) $document->path, '..');

        if (! $document instanceof Document || $invalid || ! Storage::disk('local')->exists((string) $document->path)) {
            throw ValidationException::withMessages([
                'send' => $required
                    ? 'A selected document could not be read for this quotation. Nothing was sent.'
                    : 'A selected document could not be read. Add the quotation copy manually if you use an email client. Nothing was attached automatically.',
            ]);
        }

        $extension = strtolower(pathinfo((string) $document->path, PATHINFO_EXTENSION));
        $mime = strtolower((string) $document->mime);
        $size = Storage::disk('local')->size((string) $document->path);

        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true) || ! in_array($mime, self::ALLOWED_MIMES, true) || $size < 1 || $size > 10 * 1024 * 1024) {
            throw ValidationException::withMessages([
                'send' => 'A selected document has an unsupported type or size. Nothing was sent.',
            ]);
        }

        $name = (string) $document->name;

        if (! str_ends_with(strtolower($name), '.'.$extension)) {
            $name .= '.'.$extension;
        }

        return [
            'id' => $document->id,
            'name' => $name,
            'path' => (string) $document->path,
            'disk' => 'local',
            'mime' => $mime,
            'size' => $size,
            'version' => $document->source_version,
            'scheme_document_id' => $document->insurer_scheme_document_id,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $files
     */
    private function record(
        Quotation $quotation,
        InsurerShortlistItem $item,
        User $user,
        string $method,
        InsurerEmailStatus $status,
        array $files,
        ?string $error = null,
        ?string $hash = null,
    ): EmailMessage {
        $item->loadMissing('entry');
        $conversation = Conversation::query()->firstOrCreate(
            [
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'insurer_matrix_entry_id' => $item->insurer_matrix_entry_id,
                'channel' => CommunicationChannel::Email,
            ],
            [
                'customer_id' => $quotation->customer_id,
                'subject' => ($item->entry?->displayName() ?? 'Insurer').' quotation email',
                'status' => 'open',
                'assigned_user_id' => $user->id,
            ],
        );

        foreach ($this->addresses($item->draft_to) as $address) {
            $conversation->participants()->firstOrCreate(
                ['address' => $address, 'role' => 'to'],
                ['participant_type' => 'insurer', 'name' => $item->entry?->displayName()],
            );
        }

        foreach ($this->addresses($item->draft_cc) as $address) {
            $conversation->participants()->firstOrCreate(
                ['address' => $address, 'role' => 'cc'],
                ['participant_type' => 'insurer', 'name' => null],
            );
        }

        return $conversation->emails()->create([
            'insurer_shortlist_item_id' => $item->id,
            'insurer_matrix_entry_id' => $item->insurer_matrix_entry_id,
            'initiated_by' => $user->id,
            'direction' => 'outbound',
            'from_address' => null,
            'to_addresses' => $this->addresses($item->draft_to),
            'cc_addresses' => $this->addresses($item->draft_cc),
            'subject' => $item->draft_subject,
            'body' => $item->draft_body,
            'status' => $status->value,
            'method' => $method,
            'error' => $error,
            'document_ids' => array_column($files, 'id'),
            'document_snapshot' => $files,
            'content_hash' => $hash ?? $this->hash($item, $files),
        ]);
    }

    private function fail(Quotation $quotation, InsurerShortlistItem $item, User $user, EmailMessage $message, Throwable $exception): EmailMessage
    {
        $message->fill([
            'status' => InsurerEmailStatus::Failed->value,
            'failed_at' => now(),
            'error' => 'The mail service did not accept the message. '.$this->safeError($exception),
            'provider_message_id' => null,
        ])->save();
        $item->draft_status = InsurerEmailStatus::Failed->value;
        $item->save();
        $this->audit($quotation, $message, $user, 'insurer_email_failed');
        $this->activity->record(
            $quotation,
            'insurer_email.failed',
            'The '.($item->entry?->displayName() ?? 'insurer').' quotation email was not accepted by the mail service.',
            $quotation->customer_id,
            ['email_message_id' => $message->id],
        );

        return $message;
    }

    private function safeError(Throwable $exception): string
    {
        $message = trim($exception->getMessage());

        if ($message === '' || str_contains(strtolower($message), 'password') || str_contains(strtolower($message), 'secret')) {
            return 'The submission failed.';
        }

        return mb_substr($message, 0, 300);
    }

    /**
     * @param  list<array<string, mixed>>  $files
     */
    private function hash(InsurerShortlistItem $item, array $files): string
    {
        return hash('sha256', (string) json_encode([
            'to' => $this->addresses($item->draft_to),
            'cc' => $this->addresses($item->draft_cc),
            'subject' => (string) $item->draft_subject,
            'body' => (string) $item->draft_body,
            'files' => array_map(fn (array $file): array => [
                $file['path'] ?? '',
                $file['size'] ?? 0,
                $file['name'] ?? '',
            ], $files),
        ], JSON_THROW_ON_ERROR));
    }

    private function genuineDelivery(): bool
    {
        $mailer = (string) config('mail.default');
        $live = config('underwriters.outbound_email.live_mailers', []);

        return ! in_array($mailer, ['array', 'log'], true)
            && is_array($live)
            && in_array($mailer, $live, true);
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
            'name' => (string) config('mail.from.name'),
        ];
    }

    /**
     * @return list<string>
     */
    private function addresses(?string $value): array
    {
        $addresses = array_values(array_filter(array_map(
            trim(...),
            preg_split('/[\s,;]+/', trim((string) $value)) ?: [],
        ), fn (string $address): bool => $address !== ''));

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw ValidationException::withMessages([
                    'send' => 'Enter a valid email address.',
                ]);
            }
        }

        return $addresses;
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
                'scheme_id' => $message->insurer_matrix_entry_id,
                'status' => $message->status,
                'method' => $message->method,
                'provider_message_id' => $message->provider_message_id,
            ],
            'occurred_at' => now(),
        ]);
    }
}

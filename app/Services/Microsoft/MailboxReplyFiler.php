<?php

namespace App\Services\Microsoft;

use App\Enums\CommunicationChannel;
use App\Enums\InsurerEmailStatus;
use App\Enums\TaskPriority;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\EmailMessage;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerShortlistItem;
use App\Models\MailboxAttachment;
use App\Models\MailboxMessage;
use App\Models\MicrosoftMailboxConnection;
use App\Models\Quotation;
use App\Models\Task;
use App\Models\Team;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Tasks\TaskService;
use App\Services\Underwriting\InsurerResponseExtractor;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MailboxReplyFiler
{
    private const int MaxBytes = 20971520;

    public function __construct(
        private ActivityRecorder $activity,
        private TaskService $tasks,
        private InsurerResponseExtractor $extractor,
        private MailboxMessageMatcher $matcher,
    ) {}

    public function fileAutomatic(MicrosoftMailboxConnection $connection, MailboxMessage $message, Microsoft365MailboxService $mailboxes): void
    {
        if ($message->match_status !== 'suggested' || filled($message->email_message_id) || $message->removed_at !== null) {
            return;
        }

        $quotation = $message->suggestedQuotation;
        $entry = $message->suggestedEntry;

        if (! $quotation instanceof Quotation || ! $entry instanceof InsurerMatrixEntry) {
            return;
        }

        $submission = $this->submissionFor($quotation, $entry);
        $this->file($connection, $message, $quotation, $entry, $submission, null, null, false, $mailboxes);
    }

    public function reprocessStored(MicrosoftMailboxConnection $connection, Microsoft365MailboxService $mailboxes): int
    {
        $connection->loadMissing('brand');

        if ($connection->brand?->code !== 'HBR') {
            return 0;
        }

        $filed = 0;
        $messages = MailboxMessage::withoutGlobalScopes()
            ->where('microsoft_mailbox_connection_id', $connection->id)
            ->whereNull('email_message_id')
            ->whereNull('removed_at')
            ->whereIn('match_status', ['unmatched', 'ambiguous', 'suggested'])
            ->get();

        foreach ($messages as $message) {
            $this->matcher->classify($connection, $message);
            $message->refresh();
            $this->fileAutomatic($connection, $message, $mailboxes);
            $message->refresh();

            if (filled($message->email_message_id)) {
                $filed++;
            }
        }

        return $filed;
    }

    public function link(
        MicrosoftMailboxConnection $connection,
        MailboxMessage $message,
        Quotation $quotation,
        UnderwriterSubmission $submission,
        User $user,
        string $reason,
        Microsoft365MailboxService $mailboxes,
    ): void {
        if (filled($message->email_message_id)) {
            throw ValidationException::withMessages([
                'message' => 'This email is already filed.',
            ]);
        }

        if ($submission->quotation_id !== $quotation->id || $submission->brand_id !== $quotation->brand_id || $message->brand_id !== $quotation->brand_id) {
            throw ValidationException::withMessages([
                'underwriter_submission_id' => 'Choose an enquiry on this quotation.',
            ]);
        }

        $entry = $this->entryForSubmission($quotation, $submission);

        if (! $entry instanceof InsurerMatrixEntry) {
            throw ValidationException::withMessages([
                'underwriter_submission_id' => 'This enquiry is not linked to an All Sport insurer profile.',
            ]);
        }

        $message->match_status = 'manual';
        $message->match_basis = 'manual';
        $message->suggested_quotation_id = $quotation->id;
        $message->suggested_insurer_matrix_entry_id = $entry->id;
        $message->manual_reason = $reason;
        $this->file($connection, $message, $quotation, $entry, $submission, $user, $reason, true, $mailboxes);
    }

    public function retryAttachments(MicrosoftMailboxConnection $connection, MailboxMessage $message, Microsoft365MailboxService $mailboxes): void
    {
        if (! filled($message->email_message_id) || $message->brand_id !== $connection->brand_id) {
            return;
        }

        $message->loadMissing('attachments');
        $this->storeFiles($connection, $message, $mailboxes);
    }

    private function file(
        MicrosoftMailboxConnection $connection,
        MailboxMessage $message,
        Quotation $quotation,
        InsurerMatrixEntry $entry,
        ?UnderwriterSubmission $submission,
        ?User $user,
        ?string $reason,
        bool $manual,
        Microsoft365MailboxService $mailboxes,
    ): void {
        $quotation->loadMissing(['brand', 'customer', 'product']);

        if ($quotation->brand?->code !== 'HBR' || $connection->brand_id !== $quotation->brand_id) {
            return;
        }

        $previous = Context::get('brand_id');
        Context::add('brand_id', $quotation->brand_id);

        try {
            $this->storeFiling($connection, $message, $quotation, $entry, $submission, $user, $reason, $manual, $mailboxes);
            $reader = $user instanceof User
                ? $user
                : (is_string($quotation->created_by) ? User::query()->find($quotation->created_by) : null);

            if ($reader instanceof User) {
                $this->extractor->prepare($message->fresh(), $reader);
                $this->noteClassification($message->fresh());
            }
        } finally {
            if (is_string($previous) && $previous !== '') {
                Context::add('brand_id', $previous);
            }
        }
    }

    private function storeFiling(
        MicrosoftMailboxConnection $connection,
        MailboxMessage $message,
        Quotation $quotation,
        InsurerMatrixEntry $entry,
        ?UnderwriterSubmission $submission,
        ?User $user,
        ?string $reason,
        bool $manual,
        Microsoft365MailboxService $mailboxes,
    ): void {
        $existing = EmailMessage::query()->where('provider_message_id', $message->graph_message_id)->first();

        if ($existing instanceof EmailMessage) {
            $message->email_message_id = $existing->id;
            $message->save();

            return;
        }

        $shortlist = InsurerShortlistItem::withoutGlobalScopes()
            ->where('quotation_id', $quotation->id)
            ->where('insurer_matrix_entry_id', $entry->id)
            ->first();
        $insurer = $entry->displayName();
        $verified = ! $manual && $message->senderIsVerified();
        $message->sender_verified = $verified;

        $email = DB::transaction(function () use ($message, $quotation, $entry, $submission, $shortlist, $user, $reason, $manual, $insurer, $verified): EmailMessage {
            $conversation = Conversation::query()->firstOrCreate(
                [
                    'brand_id' => $quotation->brand_id,
                    'quotation_id' => $quotation->id,
                    'insurer_matrix_entry_id' => $entry->id,
                    'channel' => CommunicationChannel::Email,
                ],
                [
                    'customer_id' => $quotation->customer_id,
                    'subject' => $insurer.' quotation email',
                    'status' => 'open',
                    'assigned_user_id' => $user?->id,
                ],
            );

            if (filled($message->from_address)) {
                $conversation->participants()->firstOrCreate(
                    ['address' => strtolower((string) $message->from_address), 'role' => 'from'],
                    ['participant_type' => 'external', 'name' => $message->from_name],
                );
            }

            $email = $conversation->emails()->create([
                'insurer_shortlist_item_id' => $shortlist?->id,
                'insurer_matrix_entry_id' => $entry->id,
                'initiated_by' => $user?->id,
                'direction' => 'inbound',
                'from_address' => $message->from_address,
                'to_addresses' => $message->to_addresses ?? [],
                'cc_addresses' => $message->cc_addresses ?? [],
                'subject' => $message->subject,
                'body' => $message->body_text,
                'status' => InsurerEmailStatus::Received->value,
                'method' => 'microsoft_graph',
                'provider_message_id' => $message->graph_message_id,
                'error' => null,
                'sent_at' => $message->received_at,
                'content_hash' => hash('sha256', $message->graph_message_id),
            ]);

            $task = $this->task($quotation, $submission, $message, $insurer, $manual, $verified);
            $message->fill([
                'quotation_id' => $quotation->id,
                'insurer_matrix_entry_id' => $entry->id,
                'underwriter_submission_id' => $submission?->id,
                'insurer_shortlist_item_id' => $shortlist?->id,
                'email_message_id' => $email->id,
                'task_id' => $task->id,
                'linked_by' => $user?->id,
                'linked_at' => now(),
                'manual_reason' => $reason,
                'sender_verified' => $verified,
                'match_status' => $manual ? 'manual' : 'linked',
                'match_basis' => $manual ? 'manual' : ($message->match_basis ?: 'subject'),
                'review_note' => $manual
                    ? 'Manually linked — Sender not verified. '.$reason
                    : ($verified
                        ? 'Sender verified. Linked from the subject and a recognised insurer sender. The quotation price was not changed.'
                        : 'Sender unverified — Review required. Filed from the subject. The sender was not added as an insurer contact.'),
            ])->save();

            if (! $manual && $submission instanceof UnderwriterSubmission && in_array($submission->status, [UnderwriterSubmissionStatus::Draft, UnderwriterSubmissionStatus::AwaitingResponse, UnderwriterSubmissionStatus::InformationRequested], true)) {
                $submission->status = UnderwriterSubmissionStatus::ResponseReceived;
                $submission->save();
            }

            $description = match (true) {
                $manual => $insurer.' email manually linked to '.$quotation->reference.'. Manually linked — Sender not verified.',
                $verified => $insurer.' response received for '.$quotation->reference.'. Awaiting review. The quotation price was not changed.',
                default => $insurer.' email filed on '.$quotation->reference.'. Sender unverified — Review required. The quotation price was not changed.',
            };
            $this->activity->record($quotation, 'mailbox.reply_linked', $description, $quotation->customer_id, [
                'mailbox_message_id' => $message->id,
                'sender' => $message->from_address,
                'manual' => $manual,
                'linked_by' => $user?->id,
                'reason' => $reason,
                'graph_message_id' => $message->graph_message_id,
            ]);

            return $email;
        });

        $message->setRelation('emailMessage', $email);

        if ($verified || $manual) {
            $this->storeFiles($connection, $message, $mailboxes);
        }
    }

    private function noteClassification(MailboxMessage $message): void
    {
        $message->loadMissing(['responseExtraction', 'task', 'quotation', 'entry']);
        $task = $message->task;
        $type = $message->responseExtraction?->response_type;

        if (! $task instanceof Task || $type !== 'information_requested' || in_array($task->status->value, ['completed', 'cancelled'], true)) {
            return;
        }

        $insurer = $message->entry?->displayName() ?: 'Insurer';
        $reference = $message->quotation?->reference ?: 'the quotation';
        $task->title = $insurer.' needs more information — '.$reference;
        $task->description = trim((string) $task->description."\nThe underwriter asked for more information. No quotation price was added.");
        $task->save();
    }

    private function task(Quotation $quotation, ?UnderwriterSubmission $submission, MailboxMessage $message, string $insurer, bool $manual, bool $verified): \App\Models\Task
    {
        $team = Team::withoutGlobalScopes()->where('brand_id', $quotation->brand_id)->orderBy('code')->first();
        $agentId = $submission?->assigned_user_id ?: $quotation->created_by;
        $agent = is_string($agentId) ? User::query()->find($agentId) : null;

        if (! $agent instanceof User || $agent->status !== 'active' || ! $agent->canAccessBrand($quotation->brand_id)) {
            $agent = null;
        }

        $title = match (true) {
            $manual => 'Unverified sender — Review required — '.$insurer.' — '.$quotation->reference,
            $verified => $insurer.' response received — '.$quotation->reference,
            default => 'Unverified sender — '.$insurer.' response — '.$quotation->reference,
        };
        $intro = match (true) {
            $manual => 'Sender not recognised — check the original email before accepting.',
            $verified => 'Response received — Awaiting review. The quotation price was not changed.',
            default => 'Sender not recognised — check the original email before accepting.',
        };

        return $this->tasks->create([
                'title' => $title,
                'description' => trim(implode("\n", array_filter([
                    $intro,
                    'From: '.($message->from_address ?: 'No address'),
                    'Received: '.($message->received_at?->timezone((string) config('eolas.display_timezone', 'Europe/London'))->format('d/m/Y H:i') ?: 'Not recorded'),
                    'Open the stored email: '.route('integrations.microsoft.message', $message, false),
                ]))),
                'priority' => TaskPriority::Normal,
                'quotation_id' => $quotation->id,
                'customer_id' => $quotation->customer_id,
                'team_id' => $team?->id,
                'assigned_user_id' => $agent?->id,
                'due_at' => now()->addDay(),
            ], $quotation->customer);
    }

    private function storeFiles(MicrosoftMailboxConnection $connection, MailboxMessage $message, Microsoft365MailboxService $mailboxes): void
    {
        $message->load(['attachments', 'quotation']);

        foreach ($message->attachments as $attachment) {
            if ($attachment->is_inline || filled($attachment->document_id)) {
                continue;
            }

            try {
                $this->storeFile($connection, $message, $attachment, $mailboxes);
            } catch (MicrosoftGraphException $exception) {
                $attachment->download_error = $exception->getMessage();
                $attachment->save();
            }
        }
    }

    private function storeFile(MicrosoftMailboxConnection $connection, MailboxMessage $message, MailboxAttachment $attachment, Microsoft365MailboxService $mailboxes): void
    {
        $name = $this->filename((string) $attachment->name);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $type = strtolower((string) $attachment->content_type);

        if (! $this->allowed($extension, $type)) {
            $attachment->download_error = 'This attachment type is not stored.';
            $attachment->save();

            return;
        }

        if (is_int($attachment->size) && $attachment->size > self::MaxBytes) {
            $attachment->download_error = 'This attachment is larger than 20 MB.';
            $attachment->save();

            return;
        }

        $payload = $mailboxes->fileAttachment($connection, $message->graph_message_id, $attachment->graph_attachment_id);
        $encoded = $payload['contentBytes'] ?? null;

        if (! is_string($encoded) || $encoded === '') {
            $attachment->download_error = 'Microsoft Graph did not return the attachment.';
            $attachment->save();

            return;
        }

        $bytes = base64_decode($encoded, true);

        if (! is_string($bytes) || strlen($bytes) === 0 || strlen($bytes) > self::MaxBytes) {
            $attachment->download_error = 'The attachment could not be stored.';
            $attachment->save();

            return;
        }

        $path = 'documents/'.$message->brand_id.'/mailbox/'.$message->id.'/'.Str::ulid().'.'.$extension;
        Storage::disk('local')->put($path, $bytes);
        $quotation = $message->quotation;
        $document = Document::query()->create([
            'brand_id' => $message->brand_id,
            'customer_id' => $quotation?->customer_id,
            'quotation_id' => $quotation?->id,
            'uploaded_by' => $message->linked_by,
            'name' => $name,
            'disk' => 'local',
            'path' => $path,
            'mime' => $type !== '' ? $type : 'application/octet-stream',
            'size' => strlen($bytes),
        ]);
        $attachment->document_id = $document->id;
        $attachment->download_error = null;
        $attachment->downloaded_at = now();
        $attachment->save();

        $email = $message->emailMessage;

        if ($email instanceof EmailMessage) {
            $snapshot = $email->document_snapshot ?? [];
            $snapshot[] = ['id' => $document->id, 'name' => $document->name];
            $email->document_ids = array_values(array_unique([...(array) $email->document_ids, $document->id]));
            $email->document_snapshot = $snapshot;
            $email->save();
        }
    }

    private function submissionFor(Quotation $quotation, InsurerMatrixEntry $entry): ?UnderwriterSubmission
    {
        $names = $this->names($entry);

        return UnderwriterSubmission::withoutGlobalScopes()
            ->where('quotation_id', $quotation->id)
            ->where('brand_id', $quotation->brand_id)
            ->with('organisation')
            ->get()
            ->first(fn (UnderwriterSubmission $submission): bool => in_array(strtolower((string) $submission->organisation?->name), $names, true));
    }

    private function entryForSubmission(Quotation $quotation, UnderwriterSubmission $submission): ?InsurerMatrixEntry
    {
        $submission->loadMissing('organisation');
        $name = strtolower(trim((string) $submission->organisation?->name));

        if ($name === '') {
            return null;
        }

        return InsurerMatrixEntry::withoutGlobalScopes()
            ->where('brand_id', $quotation->brand_id)
            ->where('product_code', 'private_car')
            ->get()
            ->first(function (InsurerMatrixEntry $entry) use ($name): bool {
                return in_array($name, $this->names($entry), true);
            });
    }

    /**
     * @return list<string>
     */
    private function names(InsurerMatrixEntry $entry): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (string $name): string => strtolower(trim($name)),
            [$entry->name, (string) $entry->insurer_label, $entry->displayName()],
        ))));
    }

    private function filename(string $name): string
    {
        $name = trim(str_replace(['\\', '/'], '', $name));
        $name = $name !== '' ? $name : 'attachment';

        return mb_substr($name, 0, 180);
    }

    private function allowed(string $extension, string $type): bool
    {
        $types = [
            'pdf' => ['application/pdf', 'application/octet-stream', ''],
            'eml' => ['message/rfc822', 'application/octet-stream', ''],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/octet-stream', ''],
            'jpg' => ['image/jpeg', 'application/octet-stream', ''],
            'jpeg' => ['image/jpeg', 'application/octet-stream', ''],
            'png' => ['image/png', 'application/octet-stream', ''],
            'gif' => ['image/gif', 'application/octet-stream', ''],
            'webp' => ['image/webp', 'application/octet-stream', ''],
        ];

        return isset($types[$extension]) && in_array($type, $types[$extension], true);
    }
}

<?php

namespace App\Services\Microsoft;

use App\Enums\RecordStatus;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteRecipient;
use App\Models\InsurerShortlistItem;
use App\Models\MailboxMessage;
use App\Models\MicrosoftMailboxConnection;
use App\Models\Quotation;
use App\Models\UnderwriterSubmission;
use Illuminate\Support\Collection;

class MailboxMessageMatcher
{
    public function classify(MicrosoftMailboxConnection $connection, MailboxMessage $message): void
    {
        if (filled($message->email_message_id) || in_array($message->match_status, ['linked', 'manual'], true)) {
            return;
        }

        $message->match_status = 'unmatched';
        $message->match_basis = null;
        $message->sender_verified = null;
        $message->review_note = null;
        $message->suggested_quotation_id = null;
        $message->suggested_insurer_matrix_entry_id = null;

        $parsed = $this->subject((string) $message->subject);
        $sender = $this->address($message->from_address);

        if ($parsed !== null) {
            $this->matchSubject($connection, $message, $parsed, $sender);

            return;
        }

        $thread = $this->thread($connection, $message);

        if ($thread['status'] === 'ambiguous') {
            $message->match_status = 'ambiguous';
            $message->review_note = 'The conversation points at more than one quotation.';
            $message->save();

            return;
        }

        if ($thread['status'] === 'suggested' && $thread['entry'] instanceof InsurerMatrixEntry && $thread['quotation'] instanceof Quotation) {
            if ($this->senderKnown($thread['entry'], $thread['quotation'], $sender) || $sender === $thread['sender']) {
                $message->match_status = 'suggested';
                $message->match_basis = 'thread';
                $message->sender_verified = true;
                $message->suggested_quotation_id = $thread['quotation']->id;
                $message->suggested_insurer_matrix_entry_id = $thread['entry']->id;
                $message->review_note = 'Suggested from the existing mailbox conversation and sender. Nothing was applied to the quotation.';
                $message->save();

                return;
            }
        }

        $message->review_note = 'No quotation reference and insurer code were found in the subject.';
        $message->save();
    }

    /**
     * @param  array{reference: string, code: string}  $parsed
     */
    private function matchSubject(MicrosoftMailboxConnection $connection, MailboxMessage $message, array $parsed, ?string $sender): void
    {
        $quotation = Quotation::withoutGlobalScopes()
            ->with(['brand', 'product'])
            ->where('brand_id', $connection->brand_id)
            ->where('reference', $parsed['reference'])
            ->first();
        $entry = InsurerMatrixEntry::withoutGlobalScopes()
            ->where('brand_id', $connection->brand_id)
            ->where('product_code', 'private_car')
            ->where('email_code', $parsed['code'])
            ->first();

        if (! $quotation instanceof Quotation || ! $entry instanceof InsurerMatrixEntry || $quotation->brand?->code !== 'HBR' || $quotation->product?->code !== 'private_car') {
            $message->review_note = 'The subject names a quotation or insurer code that is not on this All Sport Private Car brand.';
            $message->save();

            return;
        }

        $enquiries = $this->enquiries($quotation, $entry);

        if ($enquiries->count() !== 1) {
            $message->match_status = $enquiries->count() > 1 ? 'ambiguous' : 'unmatched';
            $message->review_note = $enquiries->count() > 1
                ? 'The subject names '.$entry->displayName().' and '.$quotation->reference.', but more than one enquiry matches.'
                : 'The subject names '.$entry->displayName().' and '.$quotation->reference.', but there is no matching enquiry.';
            $message->save();

            return;
        }

        $known = $this->senderKnown($entry, $quotation, $sender);
        $message->match_status = 'suggested';
        $message->match_basis = $known ? 'subject_and_sender' : 'subject';
        $message->sender_verified = $known;
        $message->suggested_quotation_id = $quotation->id;
        $message->suggested_insurer_matrix_entry_id = $entry->id;
        $message->review_note = $known
            ? 'Suggested from the subject and a recognised insurer sender. The quotation price was not changed.'
            : 'The subject matches '.$entry->displayName().' and '.$quotation->reference.'. Sender unverified — Review required.';
        $message->save();
    }

    /**
     * @return Collection<int, UnderwriterSubmission>
     */
    private function enquiries(Quotation $quotation, InsurerMatrixEntry $entry): Collection
    {
        $names = array_values(array_unique(array_filter(array_map(
            fn (string $name): string => strtolower(trim($name)),
            [$entry->name, (string) $entry->insurer_label, $entry->displayName()],
        ))));

        return UnderwriterSubmission::withoutGlobalScopes()
            ->where('quotation_id', $quotation->id)
            ->where('brand_id', $quotation->brand_id)
            ->with('organisation')
            ->get()
            ->filter(fn (UnderwriterSubmission $submission): bool => in_array(strtolower((string) $submission->organisation?->name), $names, true))
            ->values();
    }

    /**
     * @return array{reference: string, code: string}|null
     */
    public function subject(string $subject): ?array
    {
        if (preg_match('/Private\s+Car\s+Quotation\s+Request\s*[-–—:]?\s*\b([A-Za-z]{3})\b\s*[-–—:]?\s*\b(QTE-[A-Za-z]+-\d+)\b/iu', $subject, $match) !== 1) {
            return null;
        }

        return [
            'code' => strtoupper($match[1]),
            'reference' => strtoupper($match[2]),
        ];
    }

    /**
     * @return array{status: string, quotation: ?Quotation, entry: ?InsurerMatrixEntry, sender: ?string}
     */
    private function thread(MicrosoftMailboxConnection $connection, MailboxMessage $message): array
    {
        $empty = ['status' => 'none', 'quotation' => null, 'entry' => null, 'sender' => null];
        $conversation = trim((string) $message->graph_conversation_id);

        if ($conversation === '') {
            return $empty;
        }

        $related = MailboxMessage::withoutGlobalScopes()
            ->where('microsoft_mailbox_connection_id', $connection->id)
            ->where('graph_conversation_id', $conversation)
            ->where('id', '!=', $message->id)
            ->whereIn('match_status', ['suggested', 'linked', 'manual'])
            ->get();

        if ($related->isEmpty()) {
            return $empty;
        }

        $quotations = $related->map(fn (MailboxMessage $relatedMessage): ?string => $relatedMessage->quotation_id ?: $relatedMessage->suggested_quotation_id)->filter()->unique();
        $entries = $related->map(fn (MailboxMessage $relatedMessage): ?string => $relatedMessage->insurer_matrix_entry_id ?: $relatedMessage->suggested_insurer_matrix_entry_id)->filter()->unique();

        if ($quotations->count() !== 1 || $entries->count() !== 1) {
            return ['status' => 'ambiguous', 'quotation' => null, 'entry' => null, 'sender' => null];
        }

        $verified = $related->first(fn (MailboxMessage $relatedMessage): bool => $relatedMessage->match_status === 'linked');

        return [
            'status' => 'suggested',
            'quotation' => Quotation::withoutGlobalScopes()->find($quotations->first()),
            'entry' => InsurerMatrixEntry::withoutGlobalScopes()->find($entries->first()),
            'sender' => $verified instanceof MailboxMessage ? $this->address($verified->from_address) : null,
        ];
    }

    private function senderKnown(InsurerMatrixEntry $entry, Quotation $quotation, ?string $sender): bool
    {
        if ($sender === null) {
            return false;
        }

        $known = [];
        $known = array_merge($known, $this->emails((string) $entry->contact_emails));
        $recipients = InsurerQuoteRecipient::withoutGlobalScopes()
            ->where('insurer_matrix_entry_id', $entry->id)
            ->where('status', RecordStatus::Active->value)
            ->pluck('email');

        foreach ($recipients as $email) {
            $known = array_merge($known, $this->emails((string) $email));
        }

        $drafts = InsurerShortlistItem::withoutGlobalScopes()
            ->where('quotation_id', $quotation->id)
            ->where('insurer_matrix_entry_id', $entry->id)
            ->get(['draft_to', 'draft_cc']);

        foreach ($drafts as $draft) {
            $known = array_merge($known, $this->emails((string) $draft->draft_to), $this->emails((string) $draft->draft_cc));
        }

        $names = array_values(array_unique(array_filter(array_map(
            fn (string $name): string => strtolower(trim($name)),
            [$entry->name, (string) $entry->insurer_label, $entry->displayName()],
        ))));
        $submissions = UnderwriterSubmission::withoutGlobalScopes()
            ->where('quotation_id', $quotation->id)
            ->where('brand_id', $entry->brand_id)
            ->with('organisation')
            ->get();

        foreach ($submissions as $submission) {
            if (! in_array(strtolower((string) $submission->organisation?->name), $names, true)) {
                continue;
            }

            $known = array_merge($known, $this->emails((string) $submission->recipient_email));
        }

        return in_array($sender, array_values(array_unique($known)), true);
    }

    /**
     * @return list<string>
     */
    private function emails(string $value): array
    {
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $value, $matches);

        return array_map(fn (string $email): string => strtolower($email), $matches[0]);
    }

    private function address(?string $email): ?string
    {
        $email = strtolower(trim((string) $email));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }
}

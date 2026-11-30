<?php

namespace App\Services\Underwriting;

use App\Enums\RecordStatus;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerShortlistItem;
use App\Models\Quotation;
use App\Models\User;

class InsurerShortlist
{
    public function __construct(
        private InsurerAppetiteEvaluator $appetite,
        private UnderwriterEmailDraft $drafts,
        private InsurerEmailDispatch $dispatch,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function present(Quotation $quotation, string $tab = 'send', ?User $agent = null): ?array
    {
        if ($quotation->brand?->code !== 'HBR' || $quotation->product?->code !== 'private_car') {
            return null;
        }

        $entries = InsurerMatrixEntry::query()
            ->where('product_code', 'private_car')
            ->where('status', RecordStatus::Active)
            ->orderBy('name')
            ->get();

        foreach ($entries as $entry) {
            InsurerShortlistItem::query()->firstOrCreate(
                [
                    'quotation_id' => $quotation->id,
                    'insurer_matrix_entry_id' => $entry->id,
                ],
                [
                    'brand_id' => $quotation->brand_id,
                    'placement' => 'send_list',
                ],
            );
        }

        $appetite = collect($this->appetite->forQuotation($quotation))->keyBy('entry_id');
        $items = InsurerShortlistItem::query()
            ->where('quotation_id', $quotation->id)
            ->whereIn('insurer_matrix_entry_id', $entries->pluck('id'))
            ->with([
                'preparedBy',
                'emails',
                'entry.quoteRecipients' => fn ($query) => $query->where('status', RecordStatus::Active),
            ])
            ->get()
            ->sortBy(fn (InsurerShortlistItem $item): string => $item->entry?->name ?? '')
            ->values();
        $template = $agent instanceof User ? $this->drafts->allSport($quotation, $agent) : null;
        $delivery = $this->dispatch->available();
        $rows = $items->map(function (InsurerShortlistItem $item) use ($appetite, $template, $quotation): array {
            $status = $appetite->get($item->insurer_matrix_entry_id, []);
            $quoteEmails = $item->entry?->quoteRecipients?->pluck('email')->filter()->values()->all() ?? [];
            $validEmails = array_values(array_filter(
                $quoteEmails,
                fn (mixed $email): bool => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
            ));
            $saved = $item->hasDraft();
            $subject = $saved ? (string) $item->draft_subject : $this->drafts->quotationSubject($quotation, $item->entry);
            $body = $saved ? (string) $item->draft_body : (string) ($template['body'] ?? '');

            return [
                'id' => $item->id,
                'placement' => $item->placement,
                'name' => $item->entry?->displayName() ?? 'Insurer',
                'email' => filled($item->entry?->contact_emails) ? (string) $item->entry->contact_emails : '',
                'quote_emails' => $quoteEmails,
                'headline' => (string) ($status['headline'] ?? 'Appetite not fully checked'),
                'status' => (string) ($status['status'] ?? 'not_checked'),
                'warnings' => is_array($status['warnings'] ?? null) ? $status['warnings'] : [],
                'unchecked' => is_array($status['unchecked'] ?? null) ? $status['unchecked'] : [],
                'reason' => $item->removal_reason,
                'has_draft' => $saved,
                'to' => $saved ? (string) $item->draft_to : implode(', ', $validEmails),
                'cc' => (string) $item->draft_cc,
                'subject' => $subject,
                'body' => $body,
                'draft_status' => (string) ($item->draft_status ?? 'draft'),
                'stale' => $saved && filled($item->draft_risk_hash) && $template !== null && $item->draft_risk_hash !== $template['risk_hash'],
                'edited' => $saved && $template !== null && ($body !== $template['body'] || $subject !== $template['subject']),
                'missing_recipient' => $validEmails === [],
                'prepared_by' => $item->preparedBy?->name,
                'prepared_at' => $item->draft_prepared_at ? uk_datetime($item->draft_prepared_at) : null,
                'edited_at' => $item->draft_edited_at ? uk_datetime($item->draft_edited_at) : null,
                'scheme_id' => $item->insurer_matrix_entry_id,
                'document_count' => count($item->draft_document_ids ?? []),
                'communication_status' => $this->dispatch->label($item),
            ];
        });

        return [
            'tab' => $tab === 'unused' ? 'unused' : 'send',
            'template' => $template,
            'selected_document_count' => $quotation->documents()->count(),
            'send_enabled' => $delivery['enabled'],
            'send_reason' => $delivery['reason'],
            'send' => $rows->where('placement', 'send_list')->values()->all(),
            'unused' => $rows->where('placement', 'not_used')->values()->all(),
        ];
    }
}

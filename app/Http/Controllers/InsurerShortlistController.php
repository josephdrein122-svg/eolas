<?php

namespace App\Http\Controllers;

use App\Enums\InsurerEmailStatus;
use App\Enums\RecordStatus;
use App\Models\InsurerShortlistItem;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Underwriting\InsurerEmailDispatch;
use App\Services\Underwriting\UnderwriterEmailDraft;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InsurerShortlistController extends Controller
{
    public function move(Request $request, Quotation $quotation, InsurerShortlistItem $item): RedirectResponse
    {
        $this->authorize('view', $quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        abort_unless($quotation->brand?->code === 'HBR' && $quotation->product?->code === 'private_car', 404);
        abort_unless($item->quotation_id === $quotation->id, 404);

        $validated = $request->validate([
            'placement' => ['required', Rule::in(['send_list', 'not_used'])],
            'removal_reason' => ['nullable', 'string', 'max:500'],
        ]);
        $item->placement = $validated['placement'];

        if ($validated['placement'] === 'not_used') {
            $item->removal_reason = $validated['removal_reason'] ?? null;
        }

        $item->save();

        return redirect()->route('quotations.show', [
            'quotation' => $quotation,
            'placement' => 'enquiries',
            'shortlist' => $item->placement === 'not_used' ? 'unused' : 'send',
        ])->with('status', $item->placement === 'not_used'
            ? 'Insurer removed from the send list. The insurer record was kept.'
            : 'Insurer restored to the send list.');
    }

    public function saveDraft(Request $request, Quotation $quotation, InsurerShortlistItem $item, UnderwriterEmailDraft $drafts): RedirectResponse
    {
        $this->guard($request, $quotation, $item);
        $validated = $request->validate([
            'to' => ['required', 'string', 'max:1000'],
            'cc' => ['nullable', 'string', 'max:1000'],
            'subject' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:20000'],
        ]);
        $template = $drafts->allSport($quotation, $request->user());

        if ($item->draft_prepared_at === null) {
            $item->draft_prepared_at = now();
            $item->draft_prepared_by = $request->user()->id;
            $item->draft_risk_hash = $template['risk_hash'];
        }

        $item->fill([
            'draft_to' => $this->recipients($validated['to'], 'to', true),
            'draft_cc' => $this->recipients($validated['cc'] ?? null, 'cc', false),
            'draft_subject' => $validated['subject'],
            'draft_body' => $validated['body'],
            'draft_status' => 'draft',
            'draft_edited_at' => now(),
            'draft_document_ids' => $this->referencedDocuments($quotation, $item),
        ])->save();

        return $this->saved($quotation, $item, 'Email draft saved. Nothing was sent.');
    }

    public function resetDraft(Request $request, Quotation $quotation, InsurerShortlistItem $item, UnderwriterEmailDraft $drafts): RedirectResponse
    {
        $this->guard($request, $quotation, $item);
        $template = $drafts->allSport($quotation, $request->user(), $item->entry);
        $this->stamp($item, $request, $template['risk_hash']);
        $item->fill([
            'draft_to' => implode(', ', $this->configuredRecipients($item)),
            'draft_cc' => null,
            'draft_subject' => $template['subject'],
            'draft_body' => $template['body'],
            'draft_status' => 'draft',
            'draft_edited_at' => now(),
            'draft_document_ids' => $this->referencedDocuments($quotation, $item),
        ])->save();

        return $this->saved($quotation, $item, 'Email draft reset to the standard template. Nothing was sent.');
    }

    public function refreshDraft(Request $request, Quotation $quotation, InsurerShortlistItem $item, UnderwriterEmailDraft $drafts): RedirectResponse
    {
        $this->guard($request, $quotation, $item);
        $template = $drafts->allSport($quotation, $request->user(), $item->entry);
        $this->stamp($item, $request, $template['risk_hash']);

        if (! filled($item->draft_to)) {
            $item->draft_to = implode(', ', $this->configuredRecipients($item));
        }

        $item->fill([
            'draft_subject' => $template['subject'],
            'draft_body' => $template['body'],
            'draft_status' => 'draft',
            'draft_edited_at' => now(),
            'draft_document_ids' => $this->referencedDocuments($quotation, $item),
        ])->save();

        return $this->saved($quotation, $item, 'Email draft refreshed from the quotation. Nothing was sent.');
    }

    public function openDraft(Request $request, Quotation $quotation, InsurerShortlistItem $item, InsurerEmailDispatch $dispatch): RedirectResponse
    {
        $this->guard($request, $quotation, $item);
        $dispatch->handoff($quotation, $item, $this->agent($request));
        $link = $dispatch->mailto($item->fresh() ?? $item);
        $redirect = $this->saved($quotation, $item, 'Opened in email client. This does not confirm the message was sent. Attachments must be added manually.');

        if ($link['too_long']) {
            return $redirect->with('mailto_too_long', true);
        }

        return $redirect->with('mailto_url', $link['url']);
    }

    public function sendDraft(Request $request, Quotation $quotation, InsurerShortlistItem $item, InsurerEmailDispatch $dispatch): RedirectResponse
    {
        $this->guard($request, $quotation, $item);
        $message = $dispatch->send($quotation, $item, $this->agent($request));

        if ($message->status === InsurerEmailStatus::Failed->value) {
            return $this->saved($quotation, $item, 'The mail service did not accept the email.')
                ->withErrors(['send' => (string) $message->error]);
        }

        $status = $message->status === InsurerEmailStatus::TestSubmitted->value
            ? 'Test submitted. The application mailer recorded the email and did not deliver it.'
            : 'The mail service accepted this email for submission. Delivery is not confirmed.';

        return $this->saved($quotation, $item, $status);
    }

    private function guard(Request $request, Quotation $quotation, InsurerShortlistItem $item): void
    {
        $this->authorize('view', $quotation);
        abort_unless($request->user()?->hasPermission('quotes.create') === true, 403);
        abort_unless($quotation->brand?->code === 'HBR' && $quotation->product?->code === 'private_car', 404);
        abort_unless($item->quotation_id === $quotation->id, 404);
    }

    private function stamp(InsurerShortlistItem $item, Request $request, string $riskHash): void
    {
        $item->draft_risk_hash = $riskHash;

        if ($item->draft_prepared_at === null) {
            $item->draft_prepared_at = now();
            $item->draft_prepared_by = $request->user()->id;
        }
    }

    private function recipients(?string $value, string $field, bool $required): ?string
    {
        $addresses = array_values(array_filter(array_map(
            trim(...),
            preg_split('/[\s,;]+/', trim((string) $value)) ?: [],
        ), fn (string $address): bool => $address !== ''));

        if ($addresses === []) {
            if ($required) {
                throw ValidationException::withMessages([
                    $field => 'Enter a valid email address.',
                ]);
            }

            return null;
        }

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw ValidationException::withMessages([
                    $field => 'Enter a valid email address.',
                ]);
            }
        }

        return implode(', ', $addresses);
    }

    /**
     * @return list<string>
     */
    private function configuredRecipients(InsurerShortlistItem $item): array
    {
        $item->loadMissing(['entry.quoteRecipients' => fn ($query) => $query->where('status', RecordStatus::Active)]);

        return array_values(array_filter(
            $item->entry?->quoteRecipients?->pluck('email')->all() ?? [],
            fn (mixed $email): bool => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        ));
    }

    /**
     * @return list<string>
     */
    private function referencedDocuments(Quotation $quotation, InsurerShortlistItem $item): array
    {
        return $quotation->documents()
            ->where('insurer_matrix_entry_id', $item->insurer_matrix_entry_id)
            ->pluck('id')
            ->all();
    }

    private function agent(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function saved(Quotation $quotation, InsurerShortlistItem $item, string $message): RedirectResponse
    {
        return redirect()->route('quotations.show', [
            'quotation' => $quotation,
            'placement' => 'enquiries',
            'shortlist' => $item->placement === 'not_used' ? 'unused' : 'send',
            'draft' => $item->id,
        ])->with('status', $message);
    }
}

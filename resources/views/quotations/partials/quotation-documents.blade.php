<section class="placement-documents">
    @include('documents.partials.desk', [
        'intro' => 'Upload, view and manage documents for this quotation.',
        'action' => route('documents.store'),
        'hidden' => ['customer_id' => $quotation->customer_id, 'quotation_id' => $quotation->id],
        'documents' => $quoteFiles ?? collect(),
        'requirements' => ($saleDocuments['requirements'] ?? null) instanceof \Illuminate\Support\Collection ? $saleDocuments['requirements'] : collect(),
        'due' => isset($saleDocuments['due_on']) ? 'Chase '.(isset($saleDocuments['task']) ? uk_date($saleDocuments['task']->due_at) : 'in 3 days').' if anything is still missing. Documents are due '.uk_date($saleDocuments['due_on']).'.' : null,
    ])
    <details class="doc-more">
        <summary>Quotation proposal and e-signature</summary>
    <header class="placement-documents-head">
        <div>
            <p class="quote-kicker">Documents</p>
            <h2>E-signature and quotation proposal</h2>
            <p>Review the proposal, statement of fact and insurer documents. Sending a pack emails the customer. Nothing is sent by opening this page.</p>
        </div>
    </header>
    @if (($esignPack ?? null) instanceof \App\Models\ESignPack && $esignPack->status === \App\Enums\ESignPackStatus::NeedsCorrection)
        <p role="status">{{ $esignPack->reference }} needs correction. The customer stopped signing this version. Update the quotation and prepare a new pack version. This version cannot be signed.</p>
    @endif
    @if (is_array($insurerConfirmation ?? null))
        @include('quotations.partials.insurer-confirmation')
    @endif
    @if (is_array($insurerDocuments ?? null))
        @include('quotations.partials.insurer-documents')
    @else
        <article class="quote-panel">
            <p>No insurer document checklist is available for this quotation.</p>
        </article>
    @endif
    </details>
</section>

@php
    $esignStatus = ($esignPack ?? null) instanceof \App\Models\ESignPack ? $esignPack->statusLabel() : 'Not requested';
@endphp
<article class="quote-panel doc-panel" id="insurer-documents">
    <header class="panel-head">
        <div>
            <h2>Insurer documents</h2>
            <p>E-signature: {{ $esignStatus }}</p>
        </div>
    </header>
    @if (($esignPack ?? null) instanceof \App\Models\ESignPack && $esignPack->status === \App\Enums\ESignPackStatus::Signed)
        <p><strong>Signed pack {{ $esignPack->reference }} · version {{ $esignPack->version_number }}</strong></p>
        <p>Signed by {{ $esignPack->signatory_name }} · {{ uk_datetime($esignPack->signed_at) }}.</p>
        <p><a href="{{ route('documents.download', $esignPack->signed_document_id) }}">Signed Insurance Proposal Acceptance</a></p>
        <p>The original Statement of Fact, proposal letter and IPIDs stay stored on this quotation. The signed PDF and signature evidence cannot be replaced.</p>
    @endif
    <p class="hint">Tick the documents to keep with this quotation. Other active documents are left unattached. Nothing is emailed.</p>
    <p><button class="btn btn-primary" type="button" data-open="esign-request">Send Quotation for Acceptance</button></p>
    @include('quotations.partials.esign-request')
    @if ($insurerDocuments['issued']->isNotEmpty())
        <p><strong>Stored on this quotation</strong></p>
        <ul class="doc-list">
            @foreach ($insurerDocuments['issued'] as $document)
                <li><a href="{{ route('documents.download', $document) }}">{{ $document->name }}</a></li>
            @endforeach
        </ul>
    @endif
    @if ($insurerDocuments['schemes']->isEmpty())
        <p class="doc-empty">No active insurer documents are available for All Sport Private Car.</p>
    @elseif (auth()->user()?->hasPermission('quotes.create') === true)
        <form method="post" action="{{ route('quotations.insurer-documents.store', $quotation) }}">
            @csrf
            @foreach ($insurerDocuments['schemes'] as $entry)
                <fieldset class="doc-scheme">
                    <legend>{{ $entry->displayName() }}</legend>
                    @foreach ($entry->schemeDocuments as $document)
                        <label class="check-row">
                            <input type="checkbox" name="document_ids[]" value="{{ $document->id }}" @checked(in_array($document->id, (array) old('document_ids', []), true))>
                            <span>{{ $document->name }} · {{ $document->categoryLabel() }} · {{ filled($document->version) ? 'version '.$document->version : 'No version recorded' }}</span>
                        </label>
                    @endforeach
                </fieldset>
            @endforeach
            <button class="btn" type="submit">Save selected documents</button>
        </form>
    @else
        @foreach ($insurerDocuments['schemes'] as $entry)
            <p><strong>{{ $entry->displayName() }}</strong></p>
            @foreach ($entry->schemeDocuments as $document)
                <p>{{ $document->name }} · {{ $document->categoryLabel() }} · {{ filled($document->version) ? 'version '.$document->version : 'No version recorded' }}</p>
            @endforeach
        @endforeach
    @endif
</article>

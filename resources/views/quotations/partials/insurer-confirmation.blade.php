@php
    $confirmation = $insurerConfirmation['confirmation'] ?? null;
    $recorded = $insurerConfirmation['recorded'] ?? null;
    $returned = $insurerConfirmation['returned'] ?? null;
    $canConfirm = auth()->user()?->hasPermission('quotes.create') === true;
    $value = function (string $field, mixed $saved) {
        $previous = old($field);

        return $previous !== null ? $previous : $saved;
    };
@endphp
<article class="quote-panel confirm-panel" id="insurer-confirmation">
    <header class="panel-head">
        <div>
            <h2>{{ $confirmation ? 'Insurer Quote Confirmed' : 'Confirm insurer quotation' }}</h2>
            <p>Record the quotation the insurer provided. A stored rate, estimate or unverified price is not a confirmation. Cover is not bound.</p>
        </div>
        @if ($confirmation)
            <span class="status-pill is-selected">Confirmed</span>
        @endif
    </header>
    @if ($confirmation)
        <dl class="confirm-facts">
            <div><dt>Insurer</dt><dd>{{ $confirmation->insurer_name }}</dd></div>
            <div><dt>Customer premium</dt><dd>{{ money((string) $confirmation->customer_premium) }}</dd></div>
            <div><dt>Confirmed by</dt><dd>{{ $confirmation->confirmedBy?->name ?: 'an agent' }}</dd></div>
            <div><dt>Confirmed</dt><dd>{{ uk_datetime($confirmation->confirmed_at) }}</dd></div>
            <div><dt>Insurer premium</dt><dd>{{ money((string) $confirmation->insurer_premium) }}</dd></div>
            <div><dt>IPT</dt><dd>{{ money((string) $confirmation->ipt) }}</dd></div>
            <div><dt>Insurer fees</dt><dd>{{ money((string) $confirmation->insurer_fees) }}</dd></div>
            <div><dt>Cover start</dt><dd>{{ uk_date($confirmation->cover_start_date) }}</dd></div>
            <div><dt>Insurer reference</dt><dd>{{ $confirmation->insurer_reference ?: 'Not recorded' }}</dd></div>
            <div><dt>Excess</dt><dd>{{ $confirmation->excess !== null ? money((string) $confirmation->excess) : 'Not recorded' }}</dd></div>
        </dl>
        <p class="confirm-terms">{{ $confirmation->terms }}</p>
        @if ($confirmation->document_id)
            <p class="confirm-file"><a href="{{ route('documents.download', $confirmation->document_id) }}">Insurer quotation confirmation</a></p>
        @endif
    @endif
    @if (! $confirmation && is_array($recorded))
        <p class="hint">Recorded price: {{ $recorded['premium'] }} for {{ $recorded['insurer'] }}. This is not an insurer confirmation.</p>
    @endif
    @if (! $confirmation && is_array($returned))
        <p class="hint">Returned quotation: insurer premium {{ $returned['insurer_premium'] }}, IPT {{ $returned['ipt'] }}, insurer fees {{ $returned['insurer_fees'] }}, customer total {{ $returned['customer_total'] }}. Record the terms below to confirm it.</p>
    @endif
    @if ($canConfirm)
        <form class="confirm-form" method="post" action="{{ route('quotations.insurer-confirmation.store', $quotation) }}" enctype="multipart/form-data">
            @csrf
            <div class="confirm-grid">
            <div class="field">
                <label for="confirmation-insurer">Insurer</label>
                <select id="confirmation-insurer" name="insurer_matrix_entry_id" required>
                    <option value="">Select the insurer</option>
                    @foreach ($insurerConfirmation['entries'] as $entry)
                        <option value="{{ $entry->id }}" @selected((string) $value('insurer_matrix_entry_id', $confirmation?->insurer_matrix_entry_id) === $entry->id)>{{ $entry->displayName() }}</option>
                    @endforeach
                </select>
            </div>
            @if (is_array($returned))
                <label class="check-row">
                    <input type="checkbox" name="insurer_quote_option_id" value="{{ $returned['option_id'] }}" @checked(old('insurer_quote_option_id', $confirmation?->insurer_quote_option_id) === $returned['option_id'])>
                    <span>Reference this returned quotation</span>
                </label>
            @endif
            <div class="field">
                <label for="confirmation-reference">Insurer quotation reference</label>
                <input id="confirmation-reference" name="insurer_reference" value="{{ $value('insurer_reference', $confirmation?->insurer_reference) }}" maxlength="80">
            </div>
            <div class="field">
                <label for="confirmation-insurer-premium">Insurer premium</label>
                <input id="confirmation-insurer-premium" name="insurer_premium" value="{{ $value('insurer_premium', $confirmation?->insurer_premium) }}" inputmode="decimal" required>
            </div>
            <div class="field">
                <label for="confirmation-ipt">Insurance premium tax</label>
                <input id="confirmation-ipt" name="ipt" value="{{ $value('ipt', $confirmation?->ipt) }}" inputmode="decimal">
            </div>
            <div class="field">
                <label for="confirmation-fees">Insurer fees</label>
                <input id="confirmation-fees" name="insurer_fees" value="{{ $value('insurer_fees', $confirmation?->insurer_fees) }}" inputmode="decimal">
            </div>
            <div class="field">
                <label for="confirmation-customer-premium">Customer premium</label>
                <input id="confirmation-customer-premium" name="customer_premium" value="{{ $value('customer_premium', $confirmation?->customer_premium) }}" inputmode="decimal" required>
            </div>
            <div class="field">
                <label for="confirmation-start">Cover start date</label>
                <input id="confirmation-start" name="cover_start_date" type="date" value="{{ $value('cover_start_date', $confirmation?->cover_start_date?->toDateString()) }}" required>
            </div>
            <div class="field">
                <label for="confirmation-excess">Excess</label>
                <input id="confirmation-excess" name="excess" value="{{ $value('excess', $confirmation?->excess) }}" inputmode="decimal">
            </div>
            <div class="field is-wide">
                <label for="confirmation-terms">Terms</label>
                <textarea id="confirmation-terms" name="terms" rows="4" maxlength="2000" required>{{ $value('terms', $confirmation?->terms) }}</textarea>
            </div>
            @if (($insurerConfirmation['documents'] ?? collect())->isNotEmpty())
                <div class="field">
                    <label for="confirmation-document">Quotation document</label>
                    <select id="confirmation-document" name="document_id">
                        <option value="">No stored document</option>
                        @foreach ($insurerConfirmation['documents'] as $document)
                            <option value="{{ $document->id }}" @selected((string) $value('document_id', $confirmation?->document_id) === $document->id)>{{ $document->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div class="field">
                <label for="confirmation-file">Insurer quotation file</label>
                <input id="confirmation-file" name="confirmation_file" type="file" accept="application/pdf">
            </div>
            </div>
            <div class="confirm-actions">
                <label class="check-row">
                    <input type="checkbox" name="agent_confirmation" value="1" @checked(old('agent_confirmation'))>
                    <span>I confirm the insurer has provided this quotation on the terms recorded here.</span>
                </label>
                <button class="btn btn-primary" type="submit">Mark Insurer Quote Confirmed</button>
            </div>
        </form>
    @endif
</article>

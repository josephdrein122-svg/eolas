@php
    $requestForm = is_array($esignRequest ?? null) ? $esignRequest : null;
    $canPrepare = auth()->user()?->hasPermission('quotes.create') === true;
    $recipient = old('recipient_email', ($requestForm['recipient_email'] ?? '') !== '' ? $requestForm['recipient_email'] : ($requestForm['customer_email'] ?? ''));
    $subject = old('email_subject', $requestForm['subject'] ?? '');
    $body = old('email_body', $requestForm['body'] ?? '');
@endphp
<div @class(['modal', 'open' => session('esign_open') || $errors->has('recipient_email') || $errors->has('email_body') || $errors->has('email_subject') || $errors->has('offered_customer_premium') || $errors->has('proposed_cover_start') || $errors->has('send')]) id="esign-request">
    <div class="modal-backdrop" data-close></div>
    <div class="modal-card modal-wide" role="dialog" aria-modal="true" aria-labelledby="esign-request-title">
        <div class="ops-card-head">
            <h2 id="esign-request-title">Send Quotation for Acceptance</h2>
            <button class="btn" type="button" data-close>Cancel</button>
        </div>
        @if ($requestForm === null)
            <p>This quotation does not have an e-signature request.</p>
        @else
            <div class="esign-summary">
                <p><span>Customer</span><strong>{{ $requestForm['customer_name'] }}</strong></p>
                <p><span>Quotation</span><strong>{{ $requestForm['quotation_reference'] }}</strong></p>
                @if (($requestForm['address'] ?? '') !== '')
                    <p><span>Address</span><strong>{{ $requestForm['address'] }}</strong></p>
                @endif
                @if (($requestForm['make'] ?? '') !== '')
                    <p><span>Vehicle make</span><strong>{{ $requestForm['make'] }}</strong></p>
                @endif
                <p><span>Insurer</span><strong>{{ ($requestForm['insurer'] ?? '') !== '' ? $requestForm['insurer'] : 'Not selected' }}</strong></p>
                @if (($requestForm['quotation_acceptance'] ?? false) === true)
                    <p><span>Selected annual premium</span><strong>{{ ($requestForm['selected_premium'] ?? '') !== '' ? $requestForm['selected_premium'] : 'Not recorded' }}</strong></p>
                    <p><span>Quoted premium offered to the customer</span><strong>{{ $requestForm['customer_premium'] ?? 'Not recorded' }}</strong></p>
                    <p><span>Excess</span><strong>{{ ($requestForm['excess'] ?? '') !== '' ? $requestForm['excess'] : 'Not recorded' }}</strong></p>
                    <p><span>Insurer quotation reference</span><strong>{{ ($requestForm['insurer_reference'] ?? '') !== '' ? $requestForm['insurer_reference'] : 'Not recorded' }}</strong></p>
                @else
                    <p><span>Customer premium</span><strong>{{ $requestForm['customer_premium'] ?? 'not confirmed' }}</strong></p>
                @endif
                <p><span>Proposed cover start date</span><strong>{{ $requestForm['cover_start'] ?? 'Not recorded' }}</strong></p>
                <p><span>Customer acceptance</span><strong>{{ ($requestForm['ready'] ?? false) ? 'Ready for customer acceptance' : 'Not ready for customer acceptance' }}</strong></p>
            </div>
            @if (($requestForm['acceptance_missing'] ?? []) !== [])
                <ul class="esign-docs">
                    @foreach ($requestForm['acceptance_missing'] as $requirement)
                        <li>{{ $requirement }}</li>
                    @endforeach
                </ul>
            @endif
            @if (($requestForm['missing'] ?? []) !== [])
                <p class="hint">Still to complete before a customer request: {{ implode(', ', $requestForm['missing']) }}.</p>
            @endif
            <h3>Documents</h3>
            <ul class="esign-docs">
                @foreach ($requestForm['documents'] as $document)
                    <li>{{ $document }}</li>
                @endforeach
            </ul>
            @if ($requestForm['test_ipid'] === true)
                <p class="hint">The IPID on this pack is for review. Signing does not mean the insurer has accepted the proposal. <x-info-tip>Check the document name before the pack is sent to the customer.</x-info-tip></p>
            @else
                <p class="hint">A genuine insurer IPID is required before this request can be sent to a customer.</p>
            @endif
            @if (($requestForm['downloads'] ?? collect())->isNotEmpty())
                <ul class="esign-docs">
                    @foreach ($requestForm['downloads'] as $document)
                        <li><a href="{{ route('documents.download', $document) }}">{{ $document->name }}</a></li>
                    @endforeach
                </ul>
            @endif
            @if ($canPrepare)
                <form method="post" action="{{ route('quotations.esign.request', $quotation) }}" data-esign-form>
                    @csrf
                    @if (($requestForm['customer_premium_required'] ?? false) === true)
                        <div class="field">
                            <label for="esign-customer-premium">Premium offered to the customer</label>
                            <input id="esign-customer-premium" name="offered_customer_premium" value="{{ old('offered_customer_premium') }}" required inputmode="decimal" maxlength="12">
                        </div>
                        <p class="hint">The selected figure is the insurer premium. Record the price offered to the customer before this quotation can be sent for acceptance.</p>
                    @endif
                    @if (($requestForm['quotation_acceptance'] ?? false) === true && ($requestForm['cover_start'] ?? '') === 'Not recorded')
                        <div class="field">
                            <label for="esign-cover-start">Proposed cover start date</label>
                            <input id="esign-cover-start" name="proposed_cover_start" type="date" value="{{ old('proposed_cover_start') }}">
                        </div>
                        <p class="hint">Leave this blank when a cover start date has not been chosen. Signing does not set the policy inception date.</p>
                    @endif
                    <div class="field">
                        <label for="esign-recipient">Recipient email</label>
                        <input id="esign-recipient" name="recipient_email" type="email" value="{{ $recipient }}" required maxlength="180">
                    </div>
                    <div class="field">
                        <label for="esign-subject">Email subject</label>
                        <input id="esign-subject" name="email_subject" value="{{ $subject }}" required maxlength="180">
                    </div>
                    <div class="field">
                        <label for="esign-body">Email</label>
                        <textarea id="esign-body" name="email_body" rows="8" required maxlength="8000">{{ $body }}</textarea>
                    </div>
                    <details class="esign-preview">
                        <summary class="btn">Preview Email</summary>
                        <div>
                            <p data-esign-preview-subject>{{ $subject }}</p>
                            <pre data-esign-preview-body>{{ $body }}</pre>
                        </div>
                    </details>
                    <p class="hint">{{ $requestForm['public_signing_reason'] }}@if ($requestForm['public_signing_url']) The configured signing address is {{ $requestForm['public_signing_url'] }}.@endif</p>
                    @if (filled($requestForm['local_test_warning'] ?? null))
                        <p class="hint">{{ $requestForm['local_test_warning'] }}</p>
                    @endif
                    @if (filled($requestForm['mail_send_message'] ?? null))
                        <p class="hint">{{ $requestForm['mail_send_message'] }}</p>
                    @endif
                    @if ($errors->has('send'))
                        <p>{{ $errors->first('send') }}</p>
                    @endif
                    <div class="esign-actions">
                        <button class="btn btn-primary" type="submit" name="delivery" value="customer">Send Quotation for Acceptance</button>
                        @if (($requestForm['test_delivery_available'] ?? false) === true && auth()->user()?->hasPermission('integrations.manage') === true)
                            <button class="btn" type="submit" name="delivery" value="graph_test">Send preview copy</button>
                        @endif
                        <button class="btn" type="button" data-close>Cancel</button>
                    </div>
                    @if (($requestForm['test_delivery_available'] ?? false) === true && auth()->user()?->hasPermission('integrations.manage') === true)
                        <p class="hint">Send preview copy emails {{ $requestForm['test_recipient'] }}. It does not accept the quotation. <x-info-tip>Put that address in Recipient email. No policy-setup task is created.</x-info-tip></p>
                    @endif
                </form>
            @else
                <p>You can review this request. Preparing it needs quotation access.</p>
            @endif
            <p><a href="{{ route('quotations.esign.show', $quotation) }}">Advanced pack</a></p>
        @endif
    </div>
</div>

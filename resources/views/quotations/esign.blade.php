@extends('layouts.app')
@section('content')
    @if (session('status'))
        <p class="quote-save" role="status">{{ session('status') }}</p>
    @endif
    <p><a href="{{ route('quotations.show', $quotation) }}">Back to quotation</a></p>
    <h1>Prepare E-Sign Pack <x-info-tip>Preparing the pack does not email the customer. Cover starts only when the policy is issued.</x-info-tip></h1>
    <p>{{ $pack['customer_name'] }} · {{ $pack['customer_email'] }}</p>
    <p>Customer reference {{ $pack['customer_reference'] }} · Quotation {{ $pack['quotation_reference'] }}</p>
    <p><a href="#pack-preview">Preview Pack</a></p>
    @if (session('signing_url'))
        <section>
            <h2>Secure signing link</h2>
            <p>Nothing was emailed. Opening this link shows the documents. It is not independent proof of the signer's legal identity.</p>
            <p><input readonly value="{{ session('signing_url') }}" aria-label="Secure signing link"></p>
            <p><button type="button" data-copy="{{ session('signing_url') }}">Copy link</button></p>
        </section>
    @endif
    @error('send')
        <p>{{ $message }}</p>
    @enderror

    @if ($pack['missing'] !== [])
        <section>
            <h2>Items to complete</h2>
            <p>The pack is incomplete. Complete these recorded answers before treating the statement as ready.</p>
            <ul>
                @foreach ($pack['missing'] as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
        </section>
    @else
        <p>The recorded answers are present. Choose at least one active IPID before the pack is complete.</p>
    @endif

    <section id="pack-preview">
        <h2>Quotation / Proposal Letter</h2>
        @foreach ($pack['letter'] as $line)
            <p>{{ $line }}</p>
        @endforeach

        <h2>Statement of Fact</h2>
        @foreach ($pack['statement'] as $line)
            <p>{{ $line }}</p>
        @endforeach

        <h2>Declaration</h2>
        @if (! $pack['declaration_approved'])
            <p>This declaration is not approved for production use. Compliance approval is required before a customer is asked to sign it.</p>
        @endif
        @foreach (preg_split("/\n{2,}/", $pack['declaration']) ?: [] as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
        <p>No signature is collected on this draft. A later signature must cover this declaration and the documents in the saved pack version.</p>
    </section>

    @if ($canPrepare)
        <form method="post" action="{{ route('quotations.esign.store', $quotation) }}">
            @csrf
            <h2>IPID documents</h2>
            <p>Tick the IPID documents to keep with the next draft. Other documents stay unattached.</p>
            @if ($pack['ipids']->isEmpty())
                <p>No active IPID is available for the selected insurer, brand and product. The pack stays incomplete until one is chosen.</p>
            @else
                @foreach ($pack['ipids'] as $ipid)
                    <label class="check-row">
                        <input type="checkbox" name="ipid_ids[]" value="{{ $ipid['id'] }}" @checked(in_array($ipid['id'], (array) old('ipid_ids', []), true))>
                        {{ $ipid['insurer'] }} · {{ $ipid['name'] }} · {{ filled($ipid['version']) ? 'version '.$ipid['version'] : 'No version recorded' }}
                    </label>
                @endforeach
            @endif
            @error('ipid_ids')
                <p>{{ $message }}</p>
            @enderror
            @if ($pack['sample_allowed'])
                <label class="check-row">
                    <input type="checkbox" name="include_sample" value="1" @checked(old('include_sample'))>
                    Attach the sample IPID <x-info-tip>Use this only while a genuine insurer IPID is not on the pack.</x-info-tip>
                </label>
            @endif
            @error('include_sample')
                <p>{{ $message }}</p>
            @enderror
            <button class="btn" type="submit">Save Draft Pack</button>
        </form>
    @else
        <h2>IPID documents</h2>
        @forelse ($pack['ipids'] as $ipid)
            <p>{{ $ipid['insurer'] }} · {{ $ipid['name'] }} · {{ filled($ipid['version']) ? 'version '.$ipid['version'] : 'No version recorded' }}</p>
        @empty
            <p>No active IPID is available for the selected insurer, brand and product.</p>
        @endforelse
    @endif

    <h2>Saved draft packs</h2>
    @forelse ($pack['packs'] as $saved)
        <article>
            <h3>{{ $saved['pack']->reference }} · {{ $saved['pack']->statusLabel() }} · version {{ $saved['pack']->version_number }}</h3>
            <p>Saved {{ uk_datetime($saved['pack']->created_at) }}@if ($saved['pack']->preparer) by {{ $saved['pack']->preparer->name }}@endif.</p>
            <p>E-signature: {{ $saved['pack']->statusLabel() }}@if ($saved['pack']->signed_at) · signed by {{ $saved['pack']->signatory_name }} · {{ uk_datetime($saved['pack']->signed_at) }}@endif. Version {{ $saved['pack']->version_number }}.</p>
            @if ($saved['pack']->status === \App\Enums\ESignPackStatus::NeedsCorrection)
                <p>{{ $saved['pack']->reference }} needs correction. Update the quotation and prepare a new pack version. This version cannot be signed.</p>
            @endif
            <p>{{ ($saved['pack']->snapshot['complete'] ?? false) ? 'Pack documents are complete.' : 'This draft pack is incomplete.' }}</p>
            @if ($saved['pack']->signatory_name)
                <p>Signed by {{ $saved['pack']->signatory_name }}. Acceptance method: {{ ($saved['pack']->evidence['verification_method'] ?? '') === 'sms_code' ? 'SMS code sent separately from the signing link' : 'Secure email link. Opening the link is not independent proof of the signer\'s legal identity' }}. This is a drawn electronic signature, not a qualified digital signature.</p>
                <p>Declaration hash {{ $saved['pack']->evidence['declaration_hash'] ?? '' }}.</p>
            @endif
            @if ($saved['pack']->correction_reason)
                <p>The customer asked for a review ({{ $saved['pack']->correction_reason === 'assisted_signature' ? 'an accessible signing method' : 'incorrect details' }}). This version was not signed.</p>
            @endif
            @php $option = $sendOptions[$saved['pack']->id] ?? null; @endphp
            @if (is_array($option))
                <p>Email status: {{ $option['email_status'] }}</p>
                @foreach ($option['reasons'] as $reason)
                    <p>{{ $reason }}</p>
                @endforeach
                @if ($canPrepare && $option['can_send'])
                    <form method="post" action="{{ route('quotations.esign.send', [$quotation, $saved['pack']]) }}">
                        @csrf
                        <p>Recorded customer email: {{ $option['recorded_email'] }}</p>
                        <p>This signing link will be sent to: {{ $option['recipient'] }}</p>
                        <p>{{ $option['note'] }}</p>
                        <label class="check-row">
                            <input type="checkbox" name="confirm_recipient" value="1">
                            I have checked this recipient.
                        </label>
                        <button class="btn" type="submit">Send Quotation for Acceptance</button>
                    </form>
                @endif
            @endif
            @php
                $savedSnapshot = is_array($saved['pack']->snapshot) ? $saved['pack']->snapshot : [];
                $genuineLink = ($savedSnapshot['complete'] ?? false) === true && ($savedSnapshot['sample'] ?? false) !== true;
                $localLink = ($pack['sample_allowed'] ?? false) === true && ($savedSnapshot['sample'] ?? false) === true && collect($savedSnapshot['ipids'] ?? [])->contains(fn (mixed $ipid): bool => is_array($ipid) && filled($ipid['document_id'] ?? null));
            @endphp
            @if (filled($savedSnapshot['declaration_version'] ?? null))
                <p>Declaration version {{ $savedSnapshot['declaration_version'] }}.</p>
            @endif
            @if ($canPrepare && ($genuineLink || $localLink) && in_array($saved['pack']->status, [\App\Enums\ESignPackStatus::Draft, \App\Enums\ESignPackStatus::ReadyForSigning, \App\Enums\ESignPackStatus::AwaitingSignature, \App\Enums\ESignPackStatus::Expired, \App\Enums\ESignPackStatus::Revoked], true))
                <form method="post" action="{{ route('quotations.esign.link', [$quotation, $saved['pack']]) }}">
                    @csrf
                    <button class="btn" type="submit">Issue signing link</button>
                </form>
            @endif
            @if ($canPrepare && $saved['pack']->status === \App\Enums\ESignPackStatus::AwaitingSignature)
                <form method="post" action="{{ route('quotations.esign.revoke', [$quotation, $saved['pack']]) }}">
                    @csrf
                    <button class="btn" type="submit" onclick="return confirm('Revoke this signing link?')">Revoke signing link</button>
                </form>
            @endif
            @if ($saved['stale'])
                <p>This document pack may be outdated. The quotation has changed since version {{ $saved['pack']->version_number }} was saved. The saved pack has not been changed. Save a draft again to keep a new version.</p>
            @endif
            @foreach ($saved['documents'] as $document)
                <p><a href="{{ route('documents.download', $document) }}">{{ $document->name }}</a></p>
            @endforeach
            @if ($saved['pack']->signed_document_id)
                <p><a href="{{ route('documents.download', $saved['pack']->signed_document_id) }}">Signed Insurance Proposal Acceptance</a></p>
            @endif
            @if ($saved['pack']->signature_document_id)
                <p><a href="{{ route('documents.download', $saved['pack']->signature_document_id) }}">Handwritten signature</a></p>
            @endif
        </article>
    @empty
        <p>No draft pack has been saved.</p>
    @endforelse

    @if (($esignRequests ?? []) !== [])
        <h2>Signing request history</h2>
        @foreach ($esignRequests as $attempt)
            <section>
                <p>{{ $attempt['status'] }} · {{ uk_datetime($attempt['at']) }}@if ($attempt['by']) · {{ $attempt['by'] }}@endif</p>
                <p>Pack {{ $attempt['pack_reference'] }} · version {{ $attempt['pack_version'] }}</p>
                <p>To: {{ $attempt['to'] }}. Recorded customer email: {{ $attempt['recorded_email'] }}</p>
                <p>Subject: {{ $attempt['subject'] }}</p>
                <p style="white-space: pre-wrap;">{{ $attempt['body'] }}</p>
                @if ($attempt['delivery_note'])
                    <p>{{ $attempt['delivery_note'] }}@if ($attempt['provider_message_id']) Provider message ID: {{ $attempt['provider_message_id'] }}.@endif</p>
                @endif
                @if (($attempt['can_resend'] ?? false) === true && $canPrepare)
                    <form method="post" action="{{ route('quotations.esign.resend', [$quotation, $attempt['pack_id']]) }}">
                        @csrf
                        <button class="btn" type="submit">Resend invitation</button>
                    </form>
                @endif
                @if ($attempt['error'])
                    <p>{{ $attempt['error'] }}</p>
                @endif
            </section>
        @endforeach
    @endif
@endsection

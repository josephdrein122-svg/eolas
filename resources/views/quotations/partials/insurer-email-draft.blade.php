@php
    $reopen = request('draft') === $row['id'] || (old('draft_item') === $row['id'] && $errors->any());
    $value = fn (string $field): string => old('draft_item') === $row['id'] ? (string) old($field, $row[$field] ?? '') : (string) ($row[$field] ?? '');
@endphp
<div @class(['modal', 'open' => $reopen]) id="insurer-draft-{{ $row['id'] }}">
    <div class="modal-backdrop" data-close></div>
    <div class="modal-card modal-wide">
        <div class="ops-card-head">
            <h2>{{ $row['has_draft'] ? 'Edit email' : 'Prepare email' }} — {{ $row['name'] }}</h2>
            <button class="btn" type="button" data-close>Close</button>
        </div>
        <p>{{ $row['name'] }} · quotation {{ $quotation->reference }} · scheme {{ $row['scheme_id'] }}</p>
        @if ($row['has_draft'])
            <p>Draft prepared</p>
        @endif
        @if ($row['prepared_by'])
            <p>Prepared by {{ $row['prepared_by'] }} · {{ $row['prepared_at'] }} · Last edited {{ $row['edited_at'] }}</p>
        @endif
        @if ($row['missing_recipient'])
            <p class="hint">No quote email address is configured for this scheme. You can add a recipient for this draft.</p>
        @endif
        @if ($row['stale'])
            <p>The quotation risk details have changed since this draft was saved. The draft has not been overwritten.</p>
        @endif
        <p>{{ $row['communication_status'] ?? 'No draft' }}</p>
        <p>{{ $shortlist['selected_document_count'] ?? 0 }} selected document(s) stay on this quotation. Open and send use the saved draft. An email client cannot attach them, so add those files manually. Send via Eòlas attaches only this insurer's saved copies.</p>
        @if (request('draft') === $row['id'] && session('mailto_url'))
            <p>Opened in email client. This does not confirm the message was sent.</p>
            <p><a class="btn" href="{{ session('mailto_url') }}">Continue in email client</a></p>
        @endif
        @if (request('draft') === $row['id'] && session('mailto_too_long'))
            <p>This email is too long to open reliably in an email client. It has not been shortened. Copy the full email and paste it into your mail programme. Attachments must be added manually.</p>
            <button class="btn" type="button" data-copy="draft-body-{{ $row['id'] }}">Copy email</button>
        @endif
        @if (old('draft_item') === $row['id'])
            @error('send')
                <p>{{ $message }}</p>
            @enderror
        @endif
        @if ($canMove)
            <form method="post" action="{{ route('quotations.shortlist.draft', [$quotation, $row['id']]) }}">
                @csrf
                <input type="hidden" name="draft_item" value="{{ $row['id'] }}">
                <div class="field">
                    <label for="draft-to-{{ $row['id'] }}">To</label>
                    <input id="draft-to-{{ $row['id'] }}" name="to" value="{{ $value('to') }}" maxlength="1000" required>
                </div>
                <div class="field">
                    <label for="draft-cc-{{ $row['id'] }}">CC</label>
                    <input id="draft-cc-{{ $row['id'] }}" name="cc" value="{{ $value('cc') }}" maxlength="1000">
                </div>
                <div class="field">
                    <label for="draft-subject-{{ $row['id'] }}">Subject</label>
                    <input id="draft-subject-{{ $row['id'] }}" name="subject" value="{{ $value('subject') }}" maxlength="180" required>
                </div>
                <div class="field">
                    <label for="draft-body-{{ $row['id'] }}">Email</label>
                    <textarea id="draft-body-{{ $row['id'] }}" name="body" rows="16" maxlength="20000" required>{{ $value('body') }}</textarea>
                </div>
                @if (old('draft_item') === $row['id'])
                    @foreach (['to', 'cc', 'subject', 'body'] as $field)
                        @error($field)
                            <p>{{ $message }}</p>
                        @enderror
                    @endforeach
                @endif
                <button class="btn btn-primary" type="submit">Save Draft</button>
            </form>
            <form method="post" action="{{ route('quotations.shortlist.draft.reset', [$quotation, $row['id']]) }}" @if ($row['edited']) onsubmit="return confirm('Replace this edited draft with the standard template?')" @endif>
                @csrf
                <button class="btn" type="submit">Reset to Standard Template</button>
            </form>
            @if ($row['has_draft'])
                <form method="post" action="{{ route('quotations.shortlist.draft.refresh', [$quotation, $row['id']]) }}" onsubmit="return confirm('Refresh this draft from the current quotation? The email body will be replaced.')">
                    @csrf
                    <button class="btn" type="submit">Refresh from quotation</button>
                </form>
                <form method="post" action="{{ route('quotations.shortlist.draft.open', [$quotation, $row['id']]) }}">
                    @csrf
                    <input type="hidden" name="draft_item" value="{{ $row['id'] }}">
                    <button class="btn" type="submit">Open in Email Client</button>
                </form>
                @if ($shortlist['send_enabled'] ?? false)
                    <form method="post" action="{{ route('quotations.shortlist.draft.send', [$quotation, $row['id']]) }}" onsubmit="return confirm('Submit this saved email through the application test mailer? Acceptance does not confirm delivery to the insurer.')">
                        @csrf
                        <input type="hidden" name="draft_item" value="{{ $row['id'] }}">
                        <button class="btn btn-primary" type="submit">Send via Eòlas</button>
                    </form>
                @else
                    <button class="btn" type="button" disabled>Send via Eòlas</button>
                @endif
                <p class="hint">{{ $shortlist['send_reason'] ?? '' }}</p>
            @endif
        @else
            <p class="hint">You can view this insurer, and preparing an email needs quotation access.</p>
        @endif
    </div>
</div>

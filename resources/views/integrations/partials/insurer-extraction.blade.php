@php
    $extraction = $message->responseExtraction;
    $options = $extraction?->options ?: [];
    $labels = [
        'quoted' => 'Quoted',
        'declined' => 'Declined',
        'referred' => 'Referred',
        'information_requested' => 'More information requested',
    ];
    $verified = $message->senderIsVerified() && ! $extraction?->unverified_sender;
    $first = $options[0] ?? [];
    $money = function (mixed $value): string {
        return filled($value) ? '£'.$value : 'Not stated';
    };
    $text = function (mixed $value): string {
        $value = trim((string) $value);

        return $value !== '' ? $value : 'Not stated';
    };
    $decision = $extraction?->response_type;
    $historical = (bool) $extraction?->historical;
    $iptLabel = function (array $option) use ($money): string {
        if (($option['ipt_treatment'] ?? null) === 'included' && blank($option['ipt_amount'] ?? null)) {
            return 'Included';
        }

        return filled($option['ipt_amount'] ?? null) ? $money($option['ipt_amount']) : 'Not stated';
    };
    $coverSelected = \App\Support\MotorCoverType::normalise(old('cover_type', $first['cover_type'] ?? null));
    $historicalReference = $historical ? trim((string) (($extraction?->original_options[0]['insurer_reference'] ?? null) ?: ($first['insurer_reference'] ?? ''))) : '';
    $referenceValue = old('underwriter_reference', $historical ? '' : ($first['insurer_reference'] ?? ''));
    $showForm = $message->quotation && $message->underwriterSubmission && ($extraction === null || $extraction->status === \App\Enums\InsurerExtractionStatus::PendingReview);
@endphp

<section class="card card-pad reply-decision">
    <div class="reply-kicker">Insurer response</div>
    @if (! $verified && ($extraction === null || $extraction->status === \App\Enums\InsurerExtractionStatus::PendingReview))
        <p class="reply-note">Sender not recognised — check the original email before accepting.</p>
    @endif

    @if (! $extractionReady && ! $extraction)
        <p class="reply-note">Insurer response extraction is not set up. <a href="{{ route('settings.ai') }}">Settings → AI</a></p>
        <p>No quotation figures have been created.</p>
    @elseif (! $extraction)
        <p>No firm offer was extracted. Nothing has been added to the quotation.</p>
        @if ($extractionReady)
            <form method="post" action="{{ route('integrations.microsoft.extract', $message) }}">
                @csrf
                <button class="btn" type="submit">Read this email</button>
            </form>
        @endif
    @elseif ($extraction->status !== \App\Enums\InsurerExtractionStatus::PendingReview)
        <p>{{ $extraction->status->label() }}@if ($extraction->decision) as {{ $labels[$extraction->decision] ?? $extraction->decision }}@endif @if ($extraction->decider) by {{ $extraction->decider->name }}@endif @if ($extraction->decided_at) · {{ uk_datetime($extraction->decided_at) }}@endif.</p>
        @if ($extraction->verification_evidence)
            <p>Checked with the insurer: {{ $extraction->verification_evidence }}</p>
        @endif
        @if ($extraction->decision_note)
            <p>{{ $extraction->decision_note }}</p>
        @endif
        @if ($extraction->status === \App\Enums\InsurerExtractionStatus::Rejected)
            <p>No insurer quotation was created.</p>
        @endif
    @else
        <p>Pending review. Check the reading, correct anything that is wrong, then approve it. Approving does not select the insurer or bind cover.</p>
        @if (filled($first['insurer_premium'] ?? null) || filled($first['total_excess'] ?? null))
            <p>
                @if (filled($first['insurer_premium'] ?? null))
                    Annual premium {{ $money($first['insurer_premium']) }}
                @endif
                @if (filled($first['total_excess'] ?? null))
                    · Total excess {{ $money($first['total_excess']) }}
                @endif
            </p>
        @endif
        @if ($historical)
            <p class="reply-historical">Historical conversation — Not a verified current insurer offer</p>
            <p><strong>Quoted / Accepted proposed terms</strong></p>
        @elseif ($decision !== null)
            <p><strong>{{ $labels[$decision] ?? 'Not stated' }}</strong>@if ($extraction->basis === 'accepted_proposal') / Accepted proposed terms @elseif ($extraction->basis === 'explicit_premium') · Explicit premium from the underwriter @endif</p>
        @endif
        @if ($extraction->explanation)
            <p>{{ $extraction->explanation }}</p>
        @endif
    @endif

    @if ($showForm)
        <form class="reply-actions" method="post" action="{{ route('integrations.microsoft.manual', $message) }}" enctype="multipart/form-data">
            @csrf
            <p>The fields start from the reading. Change any figure before you approve it. This uses the enquiry's record response.</p>
            @if ($errors->any())
                <div role="alert">
                    @foreach ($errors->all() as $error)
                        <p class="reply-note">{{ $error }}</p>
                    @endforeach
                </div>
            @endif
            <div class="field">
                <label>Response</label>
                <select name="status" required>
                    @foreach (['quoted' => 'Quoted', 'declined' => 'Declined', 'referred' => 'Referred', 'information_requested' => 'More information requested'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('status', $decision ?: 'quoted') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="agg-grid">
                <div class="field">
                    <label>Annual premium</label>
                    <input name="premium" inputmode="decimal" value="{{ old('premium', $first['insurer_premium'] ?? '') }}">
                    @if ($errors->has('premium'))<p class="reply-note">{{ $errors->first('premium') }}</p>@endif
                </div>
                <div class="field">
                    <label>IPT</label>
                    <select name="ipt_treatment">
                        <option value="">Not stated</option>
                        <option value="included" @selected(old('ipt_treatment', $first['ipt_treatment'] ?? '') === 'included')>Included</option>
                        <option value="excluded" @selected(old('ipt_treatment', $first['ipt_treatment'] ?? '') === 'excluded')>Excluded</option>
                    </select>
                </div>
                <div class="field">
                    <label>Cover type</label>
                    <select name="cover_type">
                        <option value="">Choose cover type</option>
                        @foreach (\App\Support\MotorCoverType::options() as $value => $label)
                            <option value="{{ $value }}" @selected($coverSelected === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @if ($errors->has('cover_type'))<p class="reply-note">{{ $errors->first('cover_type') }}</p>@endif
                </div>
                <div class="field"><label>Compulsory excess</label><input name="compulsory_excess" inputmode="decimal" value="{{ old('compulsory_excess', $first['compulsory_excess'] ?? '') }}"></div>
                <div class="field"><label>Voluntary excess</label><input name="voluntary_excess" inputmode="decimal" value="{{ old('voluntary_excess', $first['voluntary_excess'] ?? '') }}"></div>
                <div class="field"><label>Total excess</label><input name="total_excess" inputmode="decimal" value="{{ old('total_excess', $first['total_excess'] ?? '') }}"></div>
                <div class="field">
                    <label>Reference</label>
                    <input name="underwriter_reference" maxlength="80" value="{{ $referenceValue }}">
                    @if ($historicalReference !== '')
                        <p class="hint">Historical reference {{ $historicalReference }}. It is not used as the current insurer quotation reference.</p>
                    @endif
                </div>
            </div>
            <div class="field"><label>Conditions</label><textarea name="conditions" rows="2">{{ old('conditions', $first['conditions'] ?? '') }}</textarea></div>
            <div class="field"><label>Exclusions</label><textarea name="exclusions" rows="2">{{ old('exclusions', $first['exclusions'] ?? '') }}</textarea></div>
            <div class="field"><label>Notes</label><textarea name="notes" rows="2">{{ old('notes', $extraction?->review_notes) }}</textarea></div>
            <label class="file-picker">
                <x-icon name="paperclip" width="16" height="16" />
                <span><strong>Choose file</strong><small>Optional. PDF, email, image, or text document</small></span>
                <input type="file" name="document" accept=".pdf,.eml,.png,.jpg,.jpeg,.webp,.txt,.doc,.docx">
            </label>
            <label class="reply-check">
                <input type="checkbox" name="terms_checked" value="1" @checked(old('terms_checked'))>
                I checked this response against the email before saving it.
            </label>
            @if ($historical)
                <label class="reply-check">
                    <input type="checkbox" name="current_offer_verified" value="1" @checked(old('current_offer_verified'))>
                    I checked this offer with the insurer. The premium, excess, cover and terms are still valid for this quotation.
                </label>
                <p class="hint">Your name and the time are recorded when you approve. A historical email stays a draft until you confirm the current offer.</p>
            @elseif (! $verified)
                <label class="reply-check">
                    <input type="checkbox" name="insurer_verified" value="1" @checked(old('insurer_verified'))>
                    I confirmed these terms with the insurer, or through an established insurer contact.
                </label>
                <p class="hint">Your name and the time are recorded when you approve.</p>
            @endif
            <div class="reply-buttons">
                <button class="btn btn-primary" type="submit" name="intent" value="approve">Approve &amp; Save Response</button>
                @if ($extraction?->status === \App\Enums\InsurerExtractionStatus::PendingReview)
                    <button class="btn" type="submit" name="intent" value="draft">Save draft</button>
                @endif
            </div>
        </form>
        @if ($extraction && $extractionReady)
            <form method="post" action="{{ route('integrations.microsoft.reread', $message) }}">
                @csrf
                <button class="btn" type="submit">Read again</button>
            </form>
        @endif
    @endif

    @if ($extraction?->status === \App\Enums\InsurerExtractionStatus::PendingReview)
        <details class="reply-adjust">
            <summary>Dismiss reading</summary>
            <form method="post" action="{{ route('integrations.microsoft.reject', $message) }}">
                @csrf
                <label>Reason
                    <textarea name="reason" rows="2" placeholder="This email is not an insurer response."></textarea>
                </label>
                <button class="btn" type="submit">Dismiss reading</button>
            </form>
        </details>
    @endif
</section>

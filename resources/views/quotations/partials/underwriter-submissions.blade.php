<section class="card card-pad">
    <h2><x-icon name="file" /> Risk presentation</h2>
    <p>{{ $quotation->reference }} · {{ $assessment['customer'] }}</p>
    @if ($assessment['missing'] !== [])
        <div class="banner">These details are not recorded. A draft can still be prepared, and each gap is shown as “Not recorded”. It cannot be marked as sent until the gaps are filled. Nothing is guessed.</div>
        <ul>
            @foreach ($assessment['missing'] as $item)
                <li>{{ $item }}</li>
            @endforeach
        </ul>
    @else
        <p>The recorded risk has the details needed for a draft. Check it before anyone sends it outside Eòlas.</p>
    @endif
    <dl class="quote-figures">
        <div><dt>Vehicle</dt><dd>{{ collect([$assessment['lines']['Make'], $assessment['lines']['Model']])->reject(fn (string $part): bool => $part === 'Not recorded')->implode(' ') ?: 'Not recorded' }}</dd></div>
        <div><dt>Registration</dt><dd>{{ $assessment['lines']['Registration'] }}</dd></div>
        <div><dt>Occupation</dt><dd>{{ $assessment['lines']['Occupation'] }}</dd></div>
        <div><dt>Sporting profession</dt><dd>{{ $assessment['lines']['Sporting profession'] }}</dd></div>
        @if ($quotation->brand?->code === 'HBR')
            <div><dt>Team / club</dt><dd>{{ $assessment['lines']['Team / club'] ?? 'Not recorded' }}</dd></div>
        @endif
        <div><dt>Convictions</dt><dd>{{ $assessment['lines']['Any driving-related convictions in the past five years?'] ?? ($assessment['lines']['Driving convictions'] ?? 'Not recorded') }}</dd></div>
        <div><dt>Claims</dt><dd>{{ $assessment['lines']['Any accidents, claims or losses in the past five years?'] ?? ($assessment['lines']['Claims'] ?? 'Not recorded') }}</dd></div>
        <div><dt>Cover</dt><dd>{{ $assessment['lines']['Cover'] }}</dd></div>
        <div><dt>Inception</dt><dd>{{ $assessment['lines']['Policy start date'] }}</dd></div>
    </dl>
</section>

@if (auth()->user()->hasPermission('quotes.create'))
    <form class="card card-pad" method="post" action="{{ route('quotations.submissions.store', $quotation) }}">
        @csrf
        <h2>Choose underwriters</h2>
        <p>Each selected contact gets a separate draft. Eòlas does not send it.</p>
        @if ($underwriterContacts->isEmpty())
            <p>No active Private Car underwriter is recorded.</p>
            @if (auth()->user()->hasPermission('underwriters.view'))
                <p><a href="{{ route('underwriters.index') }}">Open the underwriter directory</a></p>
            @endif
        @else
            <div class="field">
                <label for="contact_ids">Underwriters</label>
                <select id="contact_ids" name="contact_ids[]" multiple required>
                    @foreach ($underwriterContacts as $contact)
                        <option value="{{ $contact->id }}" @selected(in_array($contact->id, old('contact_ids', []), true))>{{ $contact->organisation?->name }} — {{ $contact->name }}</option>
                    @endforeach
                </select>
            </div>
            @if ($errors->any())
                <div class="banner">{{ $errors->first() }}</div>
            @endif
            <button class="btn btn-primary" type="submit">Prepare drafts</button>
        @endif
    </form>
@endif

@forelse ($submissions as $submission)
    @php
        $appetite = $submission->organisation?->appetites->first(fn ($item) => $item->product?->code === 'private_car');
    @endphp
    <section class="card card-pad">
        <h2>{{ $submission->organisation?->name }} <span class="badge {{ $submission->status->badge() }}">{{ $submission->status->label() }}</span></h2>
        <p>{{ ($submission->delivery_evidence ?? 'draft') === 'agent_confirmed' ? 'Sent — agent confirmed. Eòlas did not send the email.' : (($submission->delivery_evidence ?? 'draft') === 'provider_confirmed' ? 'Sent — provider confirmed.' : 'Draft prepared. The email has not been sent.') }}</p>
        <p>{{ $submission->contact?->name }} · {{ $submission->contact?->email }}</p>
        @if ($appetite)
            <p>Private Car appetite: {{ $appetite->risk_appetite ?: 'Not recorded' }}. Sporting occupations: {{ $appetite->sporting_occupations ?: 'Not recorded' }}. Preferred method: {{ $appetite->preferred_submission_method ?: 'Not recorded' }}.</p>
            @if ($appetite->special_instructions)
                <p>Internal instructions: {{ $appetite->special_instructions }}</p>
            @endif
        @endif
        <p>Quotation version {{ $submission->version?->version_number ?? 'not recorded' }}.</p>
        @if (auth()->user()->hasPermission('quotes.create') && $submission->submitted_on === null)
            <form method="post" action="{{ route('quotations.submissions.update', [$quotation, $submission]) }}">
                @csrf
                @method('PUT')
                <div class="field">
                    <label for="subject-{{ $submission->id }}">Subject</label>
                    <input id="subject-{{ $submission->id }}" name="subject" value="{{ old('subject', $submission->subject) }}" maxlength="180" required>
                </div>
                <div class="field">
                    <label for="draft-{{ $submission->id }}">Email</label>
                    <textarea id="draft-{{ $submission->id }}" name="body" rows="14" required>{{ old('body', $submission->body) }}</textarea>
                </div>
                <button class="btn" type="submit">Save draft</button>
            </form>
        @else
            <div class="field">
                <label for="draft-{{ $submission->id }}">{{ $submission->subject }}</label>
                <textarea id="draft-{{ $submission->id }}" rows="14" readonly>{{ $submission->body }}</textarea>
            </div>
        @endif
        <div class="form-actions">
            <button class="btn" type="button" data-copy="draft-{{ $submission->id }}">Copy email</button>
            <a class="btn" href="{{ route('quotations.submissions.export', [$quotation, $submission]) }}">Export</a>
        </div>
        @if (auth()->user()->hasPermission('quotes.create') && $submission->submitted_on === null)
            @if ($assessment['sample'] || $submission->missing !== [])
                <p>{{ $assessment['sample'] ? 'Do not send this quotation to an underwriter.' : 'Fill the missing risk details before recording a send date.' }}</p>
            @endif
            <form method="post" action="{{ route('quotations.submissions.sent', [$quotation, $submission]) }}">
                @csrf
                <div class="field">
                    <label for="submitted-{{ $submission->id }}">Date sent manually</label>
                    <input id="submitted-{{ $submission->id }}" type="date" name="submitted_on" value="{{ old('submitted_on', now()->toDateString()) }}" required>
                </div>
                <button class="btn btn-primary" type="submit">Record as sent</button>
            </form>
        @elseif ($submission->submitted_on)
            <p>Recorded as sent {{ uk_date($submission->submitted_on) }}. Eòlas did not send it.@if ($submission->status->isOpen()) Waiting {{ $submission->daysWaiting() }} days. Assigned to {{ $submission->assignee?->name ?? 'Unassigned' }}.@endif</p>
        @endif
        @if (auth()->user()->hasPermission('quotes.create') && $submission->status->isOpen())
            <form method="post" action="{{ route('quotations.submissions.follow-up', [$quotation, $submission]) }}">
                @csrf
                <div class="field">
                    <label for="follow-{{ $submission->id }}">Follow-up date</label>
                    <input id="follow-{{ $submission->id }}" type="date" name="follow_up_on" value="{{ old('follow_up_on', $submission->follow_up_on?->toDateString()) }}" required>
                </div>
                <button class="btn" type="submit">Create follow-up</button>
            </form>
            @if ($submission->follow_up_on)
                <p>Follow-up due {{ uk_date($submission->follow_up_on) }}.</p>
            @endif
        @endif
    </section>
@empty
    <section class="card card-pad"><p>No submission has been prepared.</p></section>
@endforelse
@if ($submissions instanceof \Illuminate\Contracts\Pagination\Paginator)
    {{ $submissions->links() }}
@endif

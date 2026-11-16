<section class="card card-pad">
    <h2>Customer summary</h2>
    <p>Choose the terms that fit the recorded requirement. The lowest price is not selected automatically, and this summary is not sent.</p>
    @php
        $choices = $submissions->flatMap(fn ($submission) => $submission->responses)->filter(fn ($response) => in_array($response->status->value, ['quoted', 'accepted'], true));
    @endphp
    @if ($choices->isEmpty())
        <p>No quoted or accepted terms are stored yet.</p>
    @elseif (auth()->user()->hasPermission('quotes.create'))
        <form method="post" action="{{ route('quotations.summaries.store', $quotation) }}">
            @csrf
            <div class="field">
                <label for="underwriter_response_id">Terms</label>
                <select id="underwriter_response_id" name="underwriter_response_id" required>
                    <option value="">Choose stored terms</option>
                    @foreach ($choices as $response)
                        <option value="{{ $response->id }}">{{ $response->submission?->organisation?->name }} · {{ $response->sequence === 1 ? 'Original' : 'Revision '.$response->sequence }} · {{ money($response->totalPayable()) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="explanation">Why these terms suit the recorded requirement</label>
                <textarea id="explanation" name="explanation" rows="4" required minlength="20">{{ old('explanation') }}</textarea>
            </div>
            @if ($errors->any())
                <div class="banner">{{ $errors->first() }}</div>
            @endif
            <button class="btn btn-primary" type="submit">Save customer summary</button>
        </form>
    @endif
</section>

@forelse ($summaries as $summary)
    <section class="card card-pad">
        <h2>{{ $summary->response?->submission?->organisation?->name }}</h2>
        <p>{{ $summary->explanation }}</p>
        <dl class="quote-figures">
            <div><dt>Insurer price</dt><dd>{{ money($summary->response?->insurerTotal()) }}</dd></div>
            <div><dt>Broker fee</dt><dd>{{ money($summary->response?->broker_fee) }}</dd></div>
            <div><dt>Total payable</dt><dd>{{ money($summary->response?->totalPayable()) }}</dd></div>
            <div><dt>Cover</dt><dd>{{ $summary->response?->cover_type ?: 'Not recorded' }}</dd></div>
            <div><dt>Valid until</dt><dd>{{ $summary->response?->valid_until ? uk_date($summary->response->valid_until) : 'Not recorded' }}</dd></div>
        </dl>
        <p>Conditions recorded on the response: {{ $summary->response?->conditions ?: 'Not recorded' }}</p>
        <p>Exclusions recorded on the response: {{ $summary->response?->exclusions ?: 'Not recorded' }}</p>
    </section>
@empty
@endforelse

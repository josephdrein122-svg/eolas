<section class="card">
    <div class="card-pad">
        <h2>Extracted quotations</h2>
        <p>Each row is an extracted observation. It is not a confirmed historical price until a reviewer verifies it. Historical test data keeps the original correspondence date.</p>
    </div>
    <table>
        <thead><tr><th>Date</th><th>Underwriter</th><th>Outcome</th><th>Premium</th><th>Status</th><th></th></tr></thead>
        <tbody>
            @forelse ($observations as $row)
                <tr>
                    <td>{{ $row->quoted_on ? uk_date($row->quoted_on) : 'Not recorded' }}</td>
                    <td>{{ $row->organisation?->name ?: ($row->insurer_name ?: 'Not recorded') }}</td>
                    <td>{{ $row->outcome }}</td>
                    <td>{{ $row->premium === null ? 'Not recorded' : money($row->premium) }}</td>
                    <td>{{ str_replace('_', ' ', (string) $row->confirmation) }}</td>
                    <td><a href="{{ route('email-intelligence.index', ['section' => 'quotations', 'observation' => $row->id]) }}">Inspect</a></td>
                </tr>
            @empty
                <tr><td colspan="6">No extracted quotation is stored.</td></tr>
            @endforelse
        </tbody>
    </table>
    @if (method_exists($observations, 'links'))
        <div class="card-pad">{{ $observations->links() }}</div>
    @endif
</section>

@if ($observation)
    @php
        $email = $observation->email;
        $risk = is_array($observation->quote?->risk) ? $observation->quote->risk : [];
        $ipt = $observation->ipt;
    @endphp
    <section class="card card-pad">
        <h2>Extracted quotation</h2>
        @if ($observation->confirmation !== 'verified')
            <p class="sourcing-note">Provisional evidence. This extraction is awaiting review and is not a confirmed historical price.</p>
        @endif
        @if (($risk['historical_test'] ?? false) === true)
            <p class="sourcing-note">Historical test data. The original correspondence date is unchanged.</p>
        @endif
        <p>Underwriter: {{ $observation->organisation?->name ?: ($observation->insurer_name ?: 'Not recorded') }}</p>
        <p>Original quotation date: {{ $observation->quoted_on ? uk_date($observation->quoted_on) : 'Not recorded' }}</p>
        <p>Quoted premium: {{ $observation->premium === null ? 'Not recorded' : money($observation->premium) }}</p>
        <p>IPT: {{ $ipt === null ? 'Not stated' : 'Recorded separately as '.money($ipt) }}</p>
        <p>Compulsory excess: {{ $observation->compulsory_excess === null ? 'Not recorded' : money($observation->compulsory_excess) }}</p>
        <p>Voluntary excess: {{ $observation->voluntary_excess === null ? 'Not recorded' : money($observation->voluntary_excess) }}</p>
        <p>Vehicle: {{ $risk['vehicle'] ?? 'Not recorded' }}</p>
        <p>Vehicle value: {{ isset($risk['vehicle_value']) ? money((string) $risk['vehicle_value']) : 'Not recorded' }}</p>
        <p>Sporting profession: {{ $risk['sporting_profession'] ?? 'Not recorded' }}</p>
        <p>Driver age: {{ $risk['driver_age'] ?? 'Not recorded' }}</p>
        <p>Driving experience: {{ isset($risk['driving_experience']) ? $risk['driving_experience'].' years' : 'Not recorded' }}</p>
        <p>No-claims bonus: {{ isset($risk['ncb_years']) ? $risk['ncb_years'].' years' : 'Not recorded' }}</p>
        <p>Claims: {{ $risk['claims'] ?? 'Not recorded' }}</p>
        <p>Convictions: {{ $risk['convictions'] ?? 'Not recorded' }}</p>
        <p>Annual mileage: {{ $risk['annual_mileage'] ?? 'Not recorded' }}</p>
        <p>Business use: {{ $risk['business_use'] ?? 'Not recorded' }}</p>
        <p>Cover: {{ $observation->cover_type ?: ($risk['cover_type'] ?? 'Not recorded') }}</p>
        <p>Risk location: {{ $risk['location_area'] ?? 'Not recorded' }}</p>
        <p>Underwriting exclusions: {{ $observation->exclusions ?: 'Not recorded' }}</p>
        <h3>Email thread</h3>
        <ul>
            @foreach ($thread as $message)
                <li>{{ $message->sent_at ? uk_datetime($message->sent_at) : 'Date not recorded' }} — {{ $message->subject }}</li>
            @endforeach
        </ul>
        @if ($email)
            <h3>Source correspondence</h3>
            <pre class="evidence">{{ $email->body }}</pre>
            @if ($email->attachments)
                <h3>Source attachment</h3>
                <ul>
                    @foreach ($email->attachments as $attachment)
                        <li>{{ $attachment['name'] ?? 'Attachment' }}</li>
                    @endforeach
                </ul>
            @endif
        @endif
        @if (is_array($observation->source_evidence) && $observation->source_evidence !== [])
            <h3>PDF evidence</h3>
            <ul>
                @foreach ($observation->source_evidence as $item)
                    <li>
                        {{ $item['attachment'] ?? 'PDF' }}
                        @if (($item['scanned'] ?? false) === true)
                            — scanned, needs separate review
                        @elseif (($item['kind'] ?? '') !== '')
                            — {{ $item['kind'] }} {{ isset($item['amount']) ? money((string) $item['amount']) : '' }}
                            @if (isset($item['page']))
                                , text section {{ $item['page'] }}
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        <h3>Previous and revised quotations</h3>
        <ul>
            @foreach ($observation->quote?->responses ?? [] as $related)
                <li>{{ $related->quoted_on ? uk_date($related->quoted_on) : 'Not recorded' }} — {{ $related->outcome }} — {{ $related->premium === null ? 'No premium' : money($related->premium) }} — {{ str_replace('_', ' ', (string) $related->confirmation) }}</li>
            @endforeach
        </ul>
        @if ($canReview && $observation->confirmation !== 'verified')
            <form method="post" action="{{ route('email-intelligence.observations.verify', $observation) }}">
                @csrf
                <button class="btn" type="submit">Verify quotation</button>
            </form>
            <form method="post" action="{{ route('email-intelligence.observations.review', $observation) }}">
                @csrf
                <button class="btn btn-secondary" type="submit">Mark for further review</button>
            </form>
            <form method="post" action="{{ route('email-intelligence.observations.reject', $observation) }}">
                @csrf
                <button class="btn btn-danger" type="submit">Reject observation</button>
            </form>
        @endif
        @if ($canReview)
            <h3>Edit extracted details</h3>
            <form method="post" action="{{ route('email-intelligence.observations.edit', $observation) }}">
                @csrf
                <div class="form-grid">
                    <label class="field">Premium<input name="premium" value="{{ old('premium', $observation->premium) }}"></label>
                    <label class="field">Compulsory excess<input name="compulsory_excess" value="{{ old('compulsory_excess', $observation->compulsory_excess) }}"></label>
                    <label class="field">Voluntary excess<input name="voluntary_excess" value="{{ old('voluntary_excess', $observation->voluntary_excess) }}"></label>
                    <label class="field">Cover<input name="cover_type" value="{{ old('cover_type', $observation->cover_type) }}"></label>
                    <label class="field">Sporting profession<input name="sporting_profession" value="{{ old('sporting_profession', $risk['sporting_profession'] ?? '') }}"></label>
                    <label class="field">Outcome
                        <select name="outcome">
                            @foreach (['quoted', 'revised', 'declined', 'referred'] as $outcome)
                                <option value="{{ $outcome }}" @selected(old('outcome', $observation->outcome) === $outcome)>{{ $outcome }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="field">Exclusions<input name="exclusions" value="{{ old('exclusions', $observation->exclusions) }}"></label>
                </div>
                <div class="form-actions"><button class="btn btn-secondary" type="submit">Save extracted details</button></div>
            </form>
            <p class="sourcing-note">The original email date and message are not changed. The edit is written to the audit history.</p>
        @endif
    </section>
@endif

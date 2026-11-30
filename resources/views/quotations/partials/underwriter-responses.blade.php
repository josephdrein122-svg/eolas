<section class="card card-pad">
    <h2>Compare stored responses</h2>
    <p>The lowest price is not selected. Compare the cover, excesses, conditions and exclusions with the recorded requirement: {{ $profile->display('cover_type', $catalogue) }}.</p>
</section>

@php
    $latest = $submissions->map(fn ($submission) => $submission->responses->sortByDesc('sequence')->first())->filter();
@endphp

<section class="card">
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Underwriter</th>
                    <th>Status</th>
                    <th>Insurer price</th>
                    <th>Broker fee</th>
                    <th>Total payable</th>
                    <th>Cover</th>
                    <th>Excesses</th>
                    <th>Conditions</th>
                    <th>Exclusions</th>
                    <th>Valid until</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($latest as $response)
                    @php
                        $requested = $profile->display('cover_type', $catalogue);
                        $offered = $response->cover_type ? \App\Support\MotorCoverType::label($response->cover_type) : 'Not recorded';
                        $differs = $offered !== 'Not recorded' && strcasecmp($offered, $requested) !== 0 && strcasecmp($offered, (string) ($profile->values['cover_type'] ?? '')) !== 0;
                    @endphp
                    <tr>
                        <td>{{ $response->submission?->organisation?->name }}<div class="muted">{{ $response->underwriter_name ?: $response->submission?->contact?->name }}</div></td>
                        <td><span class="badge {{ $response->status->badge() }}">{{ $response->status->label() }}</span></td>
                        <td>{{ money($response->insurerTotal()) }}</td>
                        <td>{{ money($response->broker_fee) }}</td>
                        <td>{{ money($response->totalPayable()) }}</td>
                        <td>{{ $offered }}@if ($differs)<div class="muted">Cover differs from the recorded requirement.</div>@endif</td>
                        <td>Compulsory {{ money($response->compulsory_excess) }} · Voluntary {{ money($response->voluntary_excess) }}</td>
                        <td>{{ $response->conditions ?: 'Not recorded' }}</td>
                        <td>{{ $response->exclusions ?: 'Not recorded' }}</td>
                        <td>{{ $response->valid_until ? uk_date($response->valid_until) : 'Not recorded' }}</td>
                    </tr>
                @empty
                    <tr><td class="empty" colspan="10">No underwriter response is stored. Terms are entered from a reply, not from an average.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>

@foreach ($submissions as $submission)
    <section class="card card-pad">
        <h3>{{ $submission->organisation?->name }}</h3>
        @forelse ($submission->responses as $response)
            <article class="card card-pad">
                <p><span class="badge {{ $response->status->badge() }}">{{ $response->sequence === 1 ? 'Original' : 'Revision '.$response->sequence }}</span> {{ $response->status->label() }}</p>
                <dl class="quote-figures">
                    <div><dt>Insurer</dt><dd>{{ $response->insurer_name ?: 'Not recorded' }}</dd></div>
                    <div><dt>Underwriter</dt><dd>{{ $response->underwriter_name ?: 'Not recorded' }}</dd></div>
                    <div><dt>Premium</dt><dd>{{ money($response->premium) }}</dd></div>
                    <div><dt>IPT</dt><dd>{{ money($response->ipt) }}</dd></div>
                    <div><dt>Insurer fees</dt><dd>{{ money($response->insurer_fee) }}</dd></div>
                    <div><dt>Broker fee</dt><dd>{{ money($response->broker_fee) }}</dd></div>
                    <div><dt>Total payable</dt><dd>{{ money($response->totalPayable()) }}</dd></div>
                    <div><dt>Reference</dt><dd>{{ $response->underwriter_reference ?: 'Not recorded' }}</dd></div>
                </dl>
                <p>Conditions: {{ $response->conditions ?: 'Not recorded' }}</p>
                <p>Exclusions: {{ $response->exclusions ?: 'Not recorded' }}</p>
                @if ($response->notes)
                    <p>{{ $response->notes }}</p>
                @endif
            </article>
        @empty
            <p>No response is stored for this submission.</p>
        @endforelse
        @if (auth()->user()->hasPermission('quotes.create') && $submission->submitted_on)
            <button class="btn" type="button" data-open="response-{{ $submission->id }}">Record a response</button>
            <div class="modal" id="response-{{ $submission->id }}">
                <div class="modal-backdrop" data-close></div>
                <div class="modal-card modal-wide" role="dialog" aria-modal="true" aria-labelledby="response-title-{{ $submission->id }}">
                    <div class="ops-card-head"><h2 id="response-title-{{ $submission->id }}">Record response</h2><button class="btn" type="button" data-close>Close</button></div>
                    <p>This adds a new response. An earlier response stays as it was.</p>
                    <form method="post" action="{{ route('quotations.submissions.responses', [$quotation, $submission]) }}">
                        @csrf
                        <div class="form-grid">
                            <div class="field"><label>Status</label>
                                <select name="status" required>
                                    @foreach (['awaiting_response' => 'Awaiting response', 'information_requested' => 'More information requested', 'referred' => 'Referred', 'quoted' => 'Quoted', 'declined' => 'Declined', 'expired' => 'Expired', 'accepted' => 'Accepted', 'withdrawn' => 'Withdrawn'] as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field"><label>Insurer</label><input name="insurer_name" maxlength="160"></div>
                            <div class="field"><label>Underwriter</label><input name="underwriter_name" maxlength="160"></div>
                            <div class="field"><label>Premium</label><input name="premium" inputmode="decimal"></div>
                            <div class="field"><label>IPT</label><input name="ipt" inputmode="decimal"></div>
                            <div class="field"><label>Insurer fees</label><input name="insurer_fee" inputmode="decimal"></div>
                            <div class="field"><label>Broker fee</label><input name="broker_fee" inputmode="decimal"></div>
                            <div class="field"><label>Compulsory excess</label><input name="compulsory_excess" inputmode="decimal"></div>
                            <div class="field"><label>Voluntary excess</label><input name="voluntary_excess" inputmode="decimal"></div>
                            <div class="field"><label>Cover</label><input name="cover_type" maxlength="80"></div>
                            <div class="field"><label>Valid until</label><input name="valid_until" type="date"></div>
                            <div class="field"><label>Underwriter reference</label><input name="underwriter_reference" maxlength="80"></div>
                        </div>
                        <div class="field"><label>Conditions</label><textarea name="conditions" rows="3"></textarea></div>
                        <div class="field"><label>Exclusions</label><textarea name="exclusions" rows="3"></textarea></div>
                        <div class="field"><label>Notes</label><textarea name="notes" rows="2"></textarea></div>
                        <button class="btn btn-primary" type="submit">Save response</button>
                    </form>
                </div>
            </div>
        @endif
    </section>
@endforeach

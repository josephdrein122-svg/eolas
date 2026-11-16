<article class="quote-panel">
    <h2>Insurer quotations</h2>
    <p class="sourcing-note">Open GI prices stay as they were received. Compare the Market and direct underwriter prices are stored separately. A lower price is not selected automatically.</p>
    @if (($sourcing['comparison'] ?? []) === [])
        <p>No prices are stored on this quotation yet.</p>
    @else
        <p class="sourcing-note"><a href="{{ route('quotations.show', $quotation) }}">Recorded order</a> · <a href="{{ route('quotations.show', ['quotation' => $quotation, 'compare' => 'premium']) }}">Sort by annual premium</a></p>
        <table class="sourcing-table">
            <thead>
                <tr><th>Source</th><th>Insurer</th><th>Annual premium</th><th>Excess</th><th>Fees</th><th>Status</th></tr>
            </thead>
            <tbody>
                @foreach ($sourcing['comparison'] as $row)
                    <tr>
                        <td>{{ $row['source'] }}</td>
                        <td>{{ $row['insurer'] }}</td>
                        <td>{{ money((string) $row['premium']) }}</td>
                        <td>{{ $row['excess'] !== null ? money((string) $row['excess']) : 'Not recorded' }}</td>
                        <td>{{ $row['fees'] !== null && (float) $row['fees'] > 0 ? money((string) $row['fees']) : 'None recorded' }}</td>
                        <td>{{ $row['status'] }}@if ($row['cover'] !== '')<br><span class="sourcing-note">{{ $row['cover'] }}</span>@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="sourcing-note">Annual premium, fees and excess are shown separately. Prices with different cover or fees are not treated as the same quotation.</p>
    @endif
</article>

<article class="quote-panel">
    <h2>External quotations — CTM</h2>
    <p class="sourcing-note">Source: Compare the Market — manually recorded. These prices were typed by an agent. They are not API-verified insurer prices.</p>
    <div class="sourcing-grid">
        @foreach ($sourcing['external'] as $quote)
            <section class="sourcing-card">
                <h3>{{ $quote->insurer_name }}</h3>
                <p><strong>Source: Compare the Market — manually recorded</strong></p>
                <p>{{ money((string) $quote->annual_premium) }} annual premium, including IPT where the agent entered that figure.</p>
                <p>Excess: compulsory {{ $quote->compulsory_excess !== null ? money((string) $quote->compulsory_excess) : 'not recorded' }}, voluntary {{ $quote->voluntary_excess !== null ? money((string) $quote->voluntary_excess) : 'not recorded' }}, total {{ $quote->total_excess !== null ? money((string) $quote->total_excess) : 'not recorded' }}.</p>
                <p>Cover {{ $quote->cover_type ?: 'not recorded' }}. Reference {{ $quote->quote_reference ?: 'not supplied' }}.</p>
                <p>Quoted {{ $quote->quoted_on ? uk_date($quote->quoted_on) : 'date not recorded' }}. Valid until {{ $quote->valid_until ? uk_date($quote->valid_until) : 'not recorded' }}.</p>
                @if ($quote->quote_version_id && $quote->quote_version_id !== ($sourcing['latest_version_id'] ?? null))
                    <p class="banner">The risk has changed since this price was recorded. It may no longer apply.</p>
                @endif
                <p>{{ $quote->exclusions ?: 'No exclusions were recorded.' }}</p>
                <p class="sourcing-note">Recorded by {{ $quote->recorder?->name ?: 'an agent' }}.</p>
                @if (auth()->user()?->hasPermission('quotes.create'))
                    <details>
                        <summary>Replace this quotation</summary>
                        <form method="post" action="{{ route('quotations.external-quotes.update', [$quotation, $quote]) }}">
                            @csrf
                            @method('PUT')
                            @include('quotations.partials.external-quote-fields', ['quote' => $quote])
                            <button class="btn" type="submit">Save replacement</button>
                        </form>
                    </details>
                @endif
            </section>
        @endforeach
    </div>
    @if (auth()->user()?->hasPermission('quotes.create') && $sourcing['external']->count() < 3)
        <details>
            <summary class="btn">Record a Compare the Market quotation</summary>
            <form method="post" action="{{ route('quotations.external-quotes.store', $quotation) }}">
                @csrf
                <div class="field">
                    <label for="ctm-slot">Entry</label>
                    <select id="ctm-slot" name="slot" required>
                        @foreach ([1, 2, 3] as $slot)
                            @if (! $sourcing['external']->contains(fn ($quote) => (int) $quote->slot === $slot))
                                <option value="{{ $slot }}">Quotation {{ $slot }}</option>
                            @endif
                        @endforeach
                    </select>
                </div>
                @include('quotations.partials.external-quote-fields', ['quote' => null])
                <button class="btn btn-primary" type="submit">Save quotation</button>
            </form>
        </details>
    @endif
</article>

<article class="quote-panel">
    <h2>Direct underwriter enquiries</h2>
    @if (($sourcing['panel'] ?? false) !== true)
        <p>Underwriter drafts are not used on this product journey.</p>
    @elseif (auth()->user()?->hasPermission('quotes.create'))
        <details>
            <summary class="btn">Send to Underwriter</summary>
            <form method="post" action="{{ route('quotations.submissions.store', $quotation) }}">
                @csrf
                <p>Preparing a draft does not send it and does not mark it as sent.</p>
                <div class="field">
                    <label for="underwriter-contact">Underwriter</label>
                    <select id="underwriter-contact" name="contact_ids[]" required>
                        <option value="">Choose a directory contact</option>
                        @foreach ($sourcing['contacts'] as $contact)
                            <option value="{{ $contact->id }}">{{ $contact->organisation?->name }} — {{ $contact->name }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="btn btn-primary" type="submit">Prepare email draft</button>
            </form>
        </details>
    @endif

    @forelse ($sourcing['submissions'] as $submission)
        @php
            $latestResponse = $submission->responses->last();
            $mailto = 'mailto:'.rawurlencode((string) $submission->contact?->email).'?subject='.rawurlencode((string) $submission->subject).'&body='.rawurlencode((string) $submission->body);
        @endphp
        <section class="sourcing-card">
            <h3>{{ $submission->organisation?->name }} <span class="badge {{ $submission->status->badge() }}">{{ $submission->status->label() }}</span></h3>
            <p>Sent {{ $submission->submitted_on ? uk_date($submission->submitted_on) : 'not confirmed' }}. Agent {{ $submission->assignee?->name ?: 'not assigned' }}.</p>
            <p>Recipient {{ $submission->contact?->name ?: 'not recorded' }} {{ $submission->contact?->email ? '· '.$submission->contact->email : '' }}</p>
            <p>Latest price {{ $latestResponse && $latestResponse->premium !== null ? money((string) $latestResponse->premium) : 'No price recorded' }}. Excess {{ $latestResponse?->total_excess !== null ? money((string) $latestResponse->total_excess) : ($latestResponse?->compulsory_excess !== null ? money((string) $latestResponse->compulsory_excess) : 'Not recorded') }}.</p>
            @if ($submission->submitted_on === null)
                <p>This is a draft. Opening it in your email application does not mark it as sent.</p>
                <p><a class="btn" href="{{ $mailto }}">Open email draft</a></p>
                @if (auth()->user()?->hasPermission('quotes.create'))
                    <form method="post" action="{{ route('quotations.submissions.update', [$quotation, $submission]) }}">
                        @csrf
                        @method('PUT')
                        <div class="field">
                            <label for="subject-{{ $submission->id }}">Subject</label>
                            <input id="subject-{{ $submission->id }}" name="subject" value="{{ $submission->subject }}" maxlength="180" required>
                        </div>
                        <div class="field">
                            <label for="body-{{ $submission->id }}">Email</label>
                            <textarea id="body-{{ $submission->id }}" name="body" rows="8" required>{{ $submission->body }}</textarea>
                        </div>
                        <button class="btn" type="submit">Save draft</button>
                    </form>
                    <form method="post" action="{{ route('quotations.submissions.sent', [$quotation, $submission]) }}">
                        @csrf
                        <input type="hidden" name="submitted_on" value="{{ now()->toDateString() }}">
                        <label><input type="checkbox" name="confirm_sent" value="1" required> Sent to Underwriter</label>
                        <button class="btn" type="submit">Confirm it was sent</button>
                    </form>
                @endif
            @elseif (auth()->user()?->hasPermission('quotes.create') && $submission->responses->isEmpty() && $submission->status->value !== 'closed_without_response')
                <form method="post" action="{{ route('quotations.submissions.responses', [$quotation, $submission]) }}">
                    @csrf
                    <label><input type="checkbox" name="response_received" value="1" required> Response from Underwriter</label>
                    <div class="field">
                        <label for="response-type-{{ $submission->id }}">Response</label>
                        <select id="response-type-{{ $submission->id }}" name="status" required>
                            <option value="quoted">Responded — Quoted</option>
                            <option value="declined">Responded — Declined</option>
                            <option value="referred">Responded — Referred</option>
                            <option value="information_requested">More information requested</option>
                        </select>
                    </div>
                    <div class="field"><label>Insurer</label><input name="insurer_name" value="{{ $submission->organisation?->name }}" maxlength="160"></div>
                    <div class="field"><label>Annual premium</label><input name="premium" inputmode="decimal"></div>
                    <div class="field"><label>Premium before IPT</label><input name="premium_before_ipt" inputmode="decimal"></div>
                    <div class="field"><label>IPT</label><input name="ipt" inputmode="decimal"></div>
                    <div class="field"><label>Compulsory excess</label><input name="compulsory_excess" inputmode="decimal"></div>
                    <div class="field"><label>Voluntary excess</label><input name="voluntary_excess" inputmode="decimal"></div>
                    <div class="field"><label>Total excess</label><input name="total_excess" inputmode="decimal"></div>
                    <div class="field"><label>Cover</label><input name="cover_type" maxlength="80"></div>
                    <div class="field"><label>Exclusions</label><textarea name="exclusions" rows="2"></textarea></div>
                    <div class="field"><label>Conditions</label><textarea name="conditions" rows="2"></textarea></div>
                    <div class="field"><label>Underwriter reference</label><input name="underwriter_reference" maxlength="80"></div>
                    <div class="field"><label>Valid until</label><input type="date" name="valid_until"></div>
                    <div class="field"><label>Additional fees</label><input name="insurer_fee" inputmode="decimal"></div>
                    <div class="field"><label>Notes</label><textarea name="notes" rows="2"></textarea></div>
                    <button class="btn" type="submit">Save response</button>
                </form>
                <form method="post" action="{{ route('quotations.submissions.close', [$quotation, $submission]) }}">
                    @csrf
                    <div class="field"><label>Close without a response</label><input name="reason" required minlength="8" maxlength="500" placeholder="Reason"></div>
                    <button class="btn" type="submit">Close enquiry</button>
                </form>
            @endif
            @if ($submission->documents->isNotEmpty())
                <ul>
                    @foreach ($submission->documents as $document)
                        <li><a href="{{ route('quotations.submissions.documents.show', [$quotation, $submission, $document]) }}">{{ $document->original_name }}</a> <span class="sourcing-note">{{ uk_datetime($document->created_at) }} · {{ $document->uploader?->name ?: 'agent' }}</span></li>
                    @endforeach
                </ul>
            @endif
            @if (auth()->user()?->hasPermission('quotes.create'))
                <form method="post" action="{{ route('quotations.submissions.documents.store', [$quotation, $submission]) }}" enctype="multipart/form-data">
                    @csrf
                    <div class="field"><label>Correspondence</label><input type="file" name="document" required></div>
                    <button class="btn" type="submit">Store correspondence</button>
                </form>
            @endif
        </section>
    @empty
        <p>No underwriter enquiry is stored on this quotation.</p>
    @endforelse
</article>

<article class="quote-panel">
    <h2>Ask Eòlas</h2>
    <p>Which underwriters are most likely to provide a competitive quotation for this risk?</p>
    <p>{{ $sourcing['brief']['message'] }}</p>
    @if (($sourcing['brief']['historical_test'] ?? false) === true)
        <p class="sourcing-note">Historical test data. Imported correspondence is included in this comparison. The date on each record is the original correspondence date.</p>
    @endif
    @if (($sourcing['brief']['widened'] ?? false) === true)
        <p class="sourcing-note">The last six months did not contain enough comparisons, so the search used {{ $sourcing['brief']['months'] }} months. Older prices are historical observations.</p>
    @endif
    @forelse ($sourcing['brief']['rows'] as $row)
        <section class="sourcing-card">
            <h3>Potential underwriter: {{ $row['insurer'] }}</h3>
            <p>{{ $row['message'] }}</p>
            @if ($row['indicative'] !== null)
                <p>Indicative observed median: {{ money((string) $row['indicative']) }}. This is the median of stored prices, not a predicted premium.</p>
            @endif
            <p>Comparable priced quotations: {{ $row['count'] }}. Quoted {{ $row['quoted'] }}, declined {{ $row['declined'] }}, referred {{ $row['referred'] }}.</p>
            @if ($row['lowest'] !== null)
                <p>Lowest observed {{ money((string) $row['lowest']) }}. Highest observed {{ money((string) $row['highest']) }}. Median observed {{ money((string) $row['median']) }}.</p>
            @endif
            @if ($row['factors'] !== [])
                <p class="sourcing-note">Similarities: {{ implode(', ', $row['factors']) }}.</p>
            @endif
            @if ($row['differences'] !== [])
                <p class="sourcing-note">Differences: {{ implode(', ', $row['differences']) }}.</p>
            @endif
            <ul>
                @foreach ($row['references'] as $reference)
                    <li>
                        @if (! empty($reference['evidence']))
                            <a href="{{ $reference['evidence'] }}">{{ $reference['reference'] }}</a>
                        @elseif (($reference['quotation_id'] ?? '') !== '')
                            <a href="{{ route('quotations.show', $reference['quotation_id']) }}">{{ $reference['reference'] }}</a>
                        @else
                            {{ $reference['reference'] }}
                        @endif
                        — {{ $reference['source'] }}
                        — {{ $reference['premium'] !== null ? money((string) $reference['premium']) : $reference['outcome'] }}
                        @if ($reference['agent'] !== '')
                            <span class="sourcing-note">· recorded by {{ $reference['agent'] }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($row['contact_id'] && ($sourcing['panel'] ?? false) && auth()->user()?->hasPermission('quotes.create'))
                <form method="post" action="{{ route('quotations.submissions.store', $quotation) }}">
                    @csrf
                    <input type="hidden" name="contact_ids[]" value="{{ $row['contact_id'] }}">
                    <button class="btn" type="submit">Request quote from this underwriter</button>
                </form>
                <p class="sourcing-note">This prepares an editable draft. It does not contact the underwriter.</p>
            @endif
        </section>
    @empty
        <p>There is not enough stored evidence to suggest an underwriter.</p>
    @endforelse
    @if (($sourcing['brief']['historical_test'] ?? false) === true && ($sourcing['brief']['correspondence_gaps'] ?? []) !== [])
        <p class="sourcing-note">No historical correspondence in the test dataset for {{ implode(', ', $sourcing['brief']['correspondence_gaps']) }}.</p>
    @endif

    <h3>Recommended underwriters to approach</h3>
    <p class="sourcing-note">An unverified extract is provisional evidence. It is shown separately and it is not a confirmed historical price. A specific indicative premium is given only when there are at least five verified, genuinely comparable cases.</p>
    @forelse ($sourcing['brief']['recommendations'] ?? [] as $recommendation)
        <section class="sourcing-card">
            <h3>{{ $recommendation['insurer'] }}</h3>
            @if (($recommendation['historical_test'] ?? false) === true)
                <p class="sourcing-note">Historical test data. The original correspondence dates are unchanged.</p>
            @endif
            <p>Historical quotations: {{ $recommendation['quoted'] }}. Sufficiently comparable risks: {{ $recommendation['comparable'] }} ({{ $recommendation['strong'] }} strong, {{ $recommendation['partial'] }} partial). Known declines: {{ $recommendation['declined'] }}.</p>
            @if ($recommendation['indicative'] !== null)
                <p>Indicative premium from verified comparable cases: {{ money((string) $recommendation['indicative']) }}. Verified range {{ money((string) $recommendation['confirmed_low']) }} to {{ money((string) $recommendation['confirmed_high']) }}.</p>
            @else
                <p>No indicative premium. There are not enough verified comparable cases to estimate a price for this risk.</p>
            @endif
            @if (($recommendation['provisional_count'] ?? 0) > 0)
                <p class="sourcing-note">Provisional range {{ money((string) $recommendation['provisional_low']) }} to {{ money((string) $recommendation['provisional_high']) }} across {{ $recommendation['provisional_count'] }} unverified quotation{{ $recommendation['provisional_count'] === 1 ? '' : 's' }}. This is not a confirmed price.</p>
            @endif
            @if (($recommendation['sports'] ?? []) !== [])
                <p>Sporting profession experience:
                    @foreach ($recommendation['sports'] as $sport => $count)
                        {{ $count }} {{ $sport }}@if (! $loop->last), @endif
                    @endforeach
                </p>
            @endif
            <ul>
                @foreach ($recommendation['reasons'] as $reason)
                    <li>{{ $reason }}</li>
                @endforeach
            </ul>
            @if ($recommendation['limitations'] !== [])
                <p class="sourcing-note">Limitations: {{ implode(' ', $recommendation['limitations']) }}</p>
            @endif
            <details>
                <summary>Why is this underwriter recommended?</summary>
                @forelse ($recommendation['supports'] as $support)
                    <p>
                        {{ $support['confirmed'] ? 'Verified' : 'Provisional' }} premium {{ money((string) $support['premium']) }}.
                        Sport: {{ $support['sport'] }}.
                        Vehicle: {{ $support['vehicle'] !== '' ? $support['vehicle'] : 'Not recorded' }}.
                        Quote date: {{ $support['date'] !== '' ? $support['date'] : 'Not recorded' }}.
                        Excess: {{ $support['excess'] === null ? 'Not recorded' : money((string) $support['excess']) }}.
                        Comparison: {{ $support['strength'] }}.
                        @if ($support['differences'] !== [])
                            Differences: {{ implode(', ', $support['differences']) }}.
                        @endif
                        @if ($support['evidence'])
                            <a href="{{ $support['evidence'] }}">Source email</a>
                        @else
                            Source is available to a reviewer.
                        @endif
                        @if (($support['historical_test'] ?? false) === true)
                            <span class="sourcing-note">Historical test data.</span>
                        @endif
                    </p>
                @empty
                    <p>No quoted observation is stored for this underwriter.</p>
                @endforelse
            </details>
            @if ($recommendation['contact_id'] && ($sourcing['panel'] ?? false) && auth()->user()?->hasPermission('quotes.create'))
                <form method="post" action="{{ route('quotations.submissions.store', $quotation) }}">
                    @csrf
                    <input type="hidden" name="contact_ids[]" value="{{ $recommendation['contact_id'] }}">
                    <button class="btn" type="submit">Request quote</button>
                </form>
                <p class="sourcing-note">This prepares an editable draft for the stored contact. It does not send the email.</p>
            @elseif (auth()->user()?->hasPermission('underwriters.view'))
                <p><a href="{{ route('underwriters.index') }}">Add an underwriter contact</a></p>
                <p class="sourcing-note">No email contact is stored for this underwriter, so a draft cannot be prepared. Nothing is sent.</p>
            @endif
        </section>
    @empty
        <p>No imported correspondence is available for a recommendation.</p>
    @endforelse
</article>

<article class="quote-panel">
    <h2>Activity and tasks</h2>
    @forelse ($sourcing['tasks'] as $task)
        <p><a href="{{ route('tasks.show', $task) }}">{{ $task->title }}</a> <span class="sourcing-note">Due {{ $task->due_at ? uk_date($task->due_at) : 'no date' }} · {{ $task->assignee?->name ?: 'unassigned' }}</span></p>
    @empty
        <p>No outstanding follow-up is linked to this quotation.</p>
    @endforelse
</article>

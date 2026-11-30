<section class="card card-pad">
    <h2>All Sport Private Car sale</h2>
    <p>Each state below is the stored position of this quotation version. Clicking an unavailable action does not create a successful external result.</p>
    <div class="table-wrap"><table>
        <thead><tr><th>Step</th><th>State</th><th>Detail</th></tr></thead>
        <tbody>
        @foreach ($market['steps'] as $step)
            <tr>
                <td>{{ $step['name'] }}</td>
                <td>{{ $step['state'] }}</td>
                <td>{{ $step['detail'] }}</td>
            </tr>
        @endforeach
        </tbody>
    </table></div>

    <h2>Get Open GI rate</h2>
    @if (($quotation->latestVersion?->options?->isNotEmpty() ?? false) || \App\Models\MotorQuoteAttempt::query()->where('quotation_id', $quotation->id)->exists())
        <p>Insurer rating is already stored for this quotation. This page does not send another getQuote request.</p>
    @else
        <p>Unavailable. Motor getQuote is not authorised. No request is sent.</p>
    @endif

    <h2>Check CTM</h2>
    <p>Optional. Compare the Market integration is not connected. No aggregator quotation is retrieved.</p>
    @if (auth()->user()->hasPermission('quotes.create'))
        <form method="post" action="{{ route('quotations.market.aggregator', $quotation) }}">
            @csrf
            <button class="btn" type="submit">Check CTM</button>
        </form>
    @endif

    <h2>Send to Broker</h2>
    <p><strong>{{ $market['transfer']?->label() ?? 'Not started' }}</strong></p>
    @if (filled($quotation->provider_broker_reference))
        <p><strong>Prospect created in Open GI</strong></p>
        <p>Open GI prospect {{ $quotation->provider_broker_reference }}. This quotation is not sent again.</p>
    @else
        <p>Send to Open GI opens the confirmation. Confirming sends create-apm before payment. It does not bind cover.</p>
        @if (auth()->user()->hasPermission('quotes.create'))
            @include('quotations.partials.open-gi-action', ['label' => 'Send to Broker', 'class' => 'btn btn-primary'])
        @endif
    @endif
    @if ($market['exception'])
        <p>Manager exception — not a confirmed transfer. {{ $market['exception']->outcome['reason'] ?? '' }}</p>
    @elseif (auth()->user()->hasPermission('settings.manage'))
        <form method="post" action="{{ route('quotations.market.exception', $quotation) }}">
            @csrf
            <div class="field">
                <label for="exception_reason">Outage exception</label>
                <textarea id="exception_reason" name="reason" rows="3" minlength="20" maxlength="1000" required placeholder="Describe the transfer outage. This does not confirm an Open GI transfer."></textarea>
            </div>
            <button class="btn" type="submit">Record manager exception</button>
        </form>
    @endif

    <h2>Get Eòlas Opinion</h2>
    @if ($market['opinion_blocked'])
        <p>Not started. Get Eòlas Opinion stays closed until Send to Broker is confirmed, or a manager records an audited outage exception. An exception does not confirm the Open GI transfer.</p>
    @else
        @if (auth()->user()->hasPermission('quotes.create') && ! $market['opinion'])
            <form method="post" action="{{ route('quotations.market.opinion', $quotation) }}">
                @csrf
                <button class="btn" type="submit">Get Eòlas Opinion</button>
            </form>
        @endif
        @if ($market['opinion'])
            @php($opinion = $market['opinion']->outcome ?? [])
            <p>{{ $opinion['message'] ?? 'No opinion is stored.' }}</p>
            <p>{{ $opinion['selection'] ?? '' }}</p>
            <p>Date range: {{ $opinion['period_from'] ?? '—' }} to {{ $opinion['period_to'] ?? '—' }}. Comparable cases: {{ $opinion['comparable_quotations'] ?? 0 }}.</p>
            @foreach ($opinion['recommendations'] ?? [] as $recommendation)
                <article class="card card-pad">
                    <h2>{{ $recommendation['role'] === 'primary' ? 'Strongest historical evidence' : ($recommendation['role'] === 'alternative' ? 'Alternative historical evidence' : 'Limited historical observation') }}: {{ $recommendation['insurer'] }}</h2>
                    <p>Source: historical results. {{ ! empty($recommendation['limited']) ? 'Limited data — not a prediction.' : 'The sample meets the larger evidence threshold. It is still not an offer of terms.' }}</p>
                    <ul>
                        @foreach ($recommendation['reasons'] as $reason)
                            <li>{{ $reason }}</li>
                        @endforeach
                    </ul>
                    <p>Comparable risks: {{ $recommendation['cases'] }}. Quoted {{ $recommendation['quoted'] }}. Accepted {{ $recommendation['accepted'] }}. Declined {{ $recommendation['declined'] }}. Referred {{ $recommendation['referred'] }}.</p>
                    <p>Historical average quoted premium: {{ $recommendation['average_quoted_premium'] !== null ? money(\App\Support\Money::of($recommendation['average_quoted_premium'])) : 'Not calculated' }}. Historical average — not a live quote.</p>
                    <p>Historical average sold premium: {{ $recommendation['average_sold_premium'] !== null ? money(\App\Support\Money::of($recommendation['average_sold_premium'])) : 'Not calculated' }}.</p>
                    @if (! empty($recommendation['contact_id']) && auth()->user()->hasPermission('quotes.create'))
                        <form method="post" action="{{ route('quotations.submissions.store', $quotation) }}">
                            @csrf
                            <input type="hidden" name="contact_ids[]" value="{{ $recommendation['contact_id'] }}">
                            <button class="btn" type="submit">Email insurer</button>
                        </form>
                        <p>This prepares an editable draft. It does not send the email.</p>
                    @else
                        <p>No verified underwriter email is stored for this insurer, so a draft was not prepared.</p>
                    @endif
                </article>
            @endforeach
            @foreach ($opinion['guidance'] ?? [] as $guide)
                <p>Source: approved underwriting guidance. {{ $guide['insurer'] }}: {{ $guide['text'] }} No premium is attached to this guidance.</p>
            @endforeach
        @endif
    @endif

    <h2>Insurers approached</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>Insurer</th><th>Contact</th><th>Version</th><th>Email</th><th>Response</th><th>Premium</th></tr></thead>
        <tbody>
        @forelse ($submissions ?? [] as $submission)
            <tr>
                <td>{{ $submission->organisation?->name }}</td>
                <td>{{ $submission->contact?->name }}</td>
                <td>{{ $submission->version?->version_number ?? 'Not recorded' }}</td>
                <td>{{ ($submission->delivery_evidence ?? 'draft') === 'agent_confirmed' ? 'Sent — agent confirmed' : 'Draft prepared' }}</td>
                <td>{{ $submission->responses->last()?->status?->label() ?? 'Awaiting reply' }}</td>
                <td>{{ $submission->responses->last()?->premium !== null ? money($submission->responses->last()->premium) : '—' }}</td>
            </tr>
        @empty
            <tr><td colspan="6">No insurer has been approached from this quotation.</td></tr>
        @endforelse
        </tbody>
    </table></div>

    <h2>Record the insurer decision</h2>
    <p>Selected quotation and accepted sale are stored decisions. Payment completion is unavailable. Confirmed policy issuance is unavailable. No active policy is created.</p>
    @if ($market['sale'])
        <p>{{ $market['sale']->insurer_name }} · stage {{ $market['sale']->stage }} · payment {{ $market['sale']->payment_status }} · issuance {{ $market['sale']->issuance_status }}.</p>
    @endif
    @if (auth()->user()->hasPermission('quotes.create'))
        <form method="post" action="{{ route('quotations.market.sale', $quotation) }}">
            @csrf
            <div class="form-grid">
                <div class="field"><label for="sale_insurer">Insurer</label><input id="sale_insurer" name="insurer_name" required maxlength="160"></div>
                <div class="field"><label for="sale_source">Source</label>
                    <select id="sale_source" name="source" required>
                        <option value="manual">Manual underwriter response</option>
                        <option value="open_gi">Open GI</option>
                        <option value="aggregator">Aggregator</option>
                    </select>
                </div>
                <div class="field"><label for="sale_stage">Decision</label>
                    <select id="sale_stage" name="stage" required>
                        <option value="selected">Selected quotation</option>
                        <option value="accepted">Accepted sale</option>
                    </select>
                </div>
                <div class="field"><label for="sale_premium">Insurer premium</label><input id="sale_premium" name="insurer_premium" type="number" min="0" step="0.01"></div>
                <div class="field"><label for="sale_ipt">IPT</label><input id="sale_ipt" name="ipt" type="number" min="0" step="0.01"></div>
                <div class="field"><label for="sale_fee">Broker fee</label><input id="sale_fee" name="broker_fee" type="number" min="0" step="0.01"></div>
                <div class="field"><label for="sale_total">Total customer premium</label><input id="sale_total" name="total_customer_premium" type="number" min="0" step="0.01"></div>
            </div>
            <button class="btn" type="submit">Record insurer decision</button>
        </form>
    @endif
</section>

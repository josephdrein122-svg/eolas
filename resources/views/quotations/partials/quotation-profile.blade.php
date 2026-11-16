@php
    $storedSelections = $quotation->latestVersion?->proposal_data['motor_risk']['selections'] ?? [];
    $storedValues = $quotation->latestVersion?->proposal_data['motor_risk']['values'] ?? [];
    $labelFor = function (string $name) use ($storedSelections): string {
        $label = is_array($storedSelections[$name] ?? null) ? trim((string) ($storedSelections[$name]['label'] ?? '')) : '';

        return $label;
    };
    $vehicleName = trim($labelFor('make').' '.($storedValues['model'] ?? ($answers['vehicle']['model'] ?? '')));
    $receivedQuotes = ($quotation->latestVersion?->options?->isNotEmpty() ?? false) || filled($ratingAttempt);
    $riskCaptured = ! empty($sectionComplete['customer']) && ! empty($sectionComplete['vehicle']) && ! empty($sectionComplete['driver']);
    $policyIssued = $quotation->policy?->status?->value === 'live';
    $snapshot = is_array($quoteSelection?->snapshot ?? null) ? $quoteSelection->snapshot : [];
    $handoffKind = $quoteHandoff?->kind;
@endphp
<section class="profile-layout">
    <div class="profile-main">
        @if ($quoteSelection)
            <article class="quote-panel selected-quote">
                <p class="quote-kicker">Selected insurer</p>
                <h2>{{ $quoteSelection->insurer_name }}</h2>
                <p class="selected-premium">{{ money((string) $quoteSelection->annual_premium) }} <span>annual premium</span></p>
                <dl class="selected-facts">
                    @if (filled($snapshot['scheme'] ?? null) || filled($snapshot['scheme_id'] ?? null))
                        <div><dt>Scheme</dt><dd>{{ $snapshot['scheme'] ?? 'Scheme' }}@if (filled($snapshot['scheme_id'] ?? null)) / {{ $snapshot['scheme_id'] }}@endif</dd></div>
                    @endif
                    <div><dt>Excess</dt><dd>{{ $quoteSelection->excess !== null ? money((string) $quoteSelection->excess) : 'Not returned' }}</dd></div>
                    <div><dt>Status</dt><dd>{{ $quotation->workflowLabel() }}</dd></div>
                    <div><dt>Open GI reference</dt><dd>{{ filled($snapshot['quote_reference'] ?? null) ? $snapshot['quote_reference'] : 'Not returned' }}</dd></div>
                </dl>
                @if (! empty($selectionNeedsReview))
                    <p class="banner">This selection belongs to an earlier rating. Review the current insurer results before treating it as the current price.</p>
                @endif
                @if ($quoteHandoff && $handoffKind === 'selected_insurer')
                    <p><strong>{{ $quoteHandoff->label() }}.</strong> Open GI has not been contacted and has not accepted this quotation.</p>
                @endif
                <div class="selected-actions">
                    <a class="btn" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']) }}">View insurer details</a>
                    <a class="btn" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']) }}">Change selected quote</a>
                    <a class="btn" href="{{ route('quotations.purchase', $quotation) }}">Continue to purchase</a>
                    @if (! empty($simulateHandoff) && auth()->user()?->hasPermission('quotes.create'))
                        <form method="post" action="{{ route('quotations.handoff', $quotation) }}">
                            @csrf
                            <input type="hidden" name="kind" value="selected_insurer">
                            <input type="hidden" name="confirmed" value="1">
                            <button class="btn btn-primary" type="submit">Send to Broker</button>
                        </form>
                    @endif
                    @include('quotations.partials.ionad-code-button')
                </div>
                @if (($ionadCode['available'] ?? false) !== true)
                    <p class="hint">No Ionad code is stored for this quotation.</p>
                @elseif (($ionadCode['waiting'] ?? false) !== true)
                    <p class="hint">No Ionad code is waiting. A code is created only when you ask for one.</p>
                @endif
            </article>
        @elseif ($handoffKind === 'no_insurer')
            <article class="quote-panel selected-quote">
                <p class="quote-kicker">Broker quotation required</p>
                <h2>No insurer selected in Eòlas</h2>
                <p>The agent can continue obtaining quotations directly through the broker system.</p>
                <p><strong>{{ $quoteHandoff->label() }}.</strong> Open GI has not received this risk, and no insurer premium has been invented.</p>
                @if (filled($quoteHandoff->quote_reference))
                    <p>Open GI reference {{ $quoteHandoff->quote_reference }}</p>
                @else
                    <p>No Open GI quote reference is stored for this handoff.</p>
                @endif
                <div class="selected-actions">
                    <a class="btn" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']) }}">Review insurer results</a>
                    @include('quotations.partials.ionad-code-button')
                </div>
                @if (($ionadCode['waiting'] ?? false) !== true)
                    <p class="hint">No Ionad code is stored for this quotation.</p>
                @endif
            </article>
        @else
            <article class="quote-panel selected-quote">
                <p class="quote-kicker">Selected insurer</p>
                <h2>No insurer selected</h2>
                <p>Return to the insurer results to choose a price, or send the completed risk for broker quotation without choosing one.</p>
                <div class="selected-actions">
                    <a class="btn btn-primary" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']) }}">View insurer results</a>
                    @if (! empty($simulateHandoff) && auth()->user()?->hasPermission('quotes.create'))
                        <details class="handoff-confirm">
                            <summary class="btn">Send to Broker without insurer selection</summary>
                            <div>
                                <h2>Send quotation to broker without selecting an insurer?</h2>
                                <p>The completed risk will be prepared for transfer so you can continue obtaining quotations directly through the broker system. No insurer quotation will be selected in Eòlas.</p>
                                <form method="post" action="{{ route('quotations.handoff', $quotation) }}">
                                    @csrf
                                    <input type="hidden" name="kind" value="no_insurer">
                                    <a class="btn" href="{{ route('quotations.show', $quotation) }}">Cancel</a>
                                    <button class="btn btn-primary" type="submit" name="confirmed" value="1">Continue without insurer</button>
                                </form>
                            </div>
                        </details>
                    @endif
                </div>
            </article>
        @endif

        @if (is_array($sourcing ?? null))
            @include('quotations.partials.quotation-sourcing')
        @endif

        <div class="profile-cards">
            <article class="quote-panel">
                <h2>Customer</h2>
                <dl class="risk-summary">
                    <div><dt>Name</dt><dd>{{ $quotation->customer?->display_name ?? 'Not recorded' }}</dd></div>
                    <div><dt>Email</dt><dd>{{ $quotation->customer?->email ?: 'Not recorded' }}</dd></div>
                    <div><dt>Phone</dt><dd>{{ $quotation->customer?->phone ?: 'Not recorded' }}</dd></div>
                    <div><dt>Customer reference</dt><dd>{{ $quotation->customer?->reference ?? 'Not recorded' }}</dd></div>
                </dl>
                @if ($quotation->customer)
                    <a class="quote-text-button" href="{{ route('customers.show', $quotation->customer) }}">Open customer record</a>
                @endif
            </article>
            <article class="quote-panel">
                <h2>Risk</h2>
                <dl class="risk-summary">
                    <div><dt>Vehicle</dt><dd>{{ $vehicleName !== '' ? $vehicleName : 'Not recorded' }}</dd></div>
                    <div><dt>Registration</dt><dd>{{ $answers['vehicle']['registration'] ?? ($storedValues['registration'] ?? 'Not recorded') }}</dd></div>
                    <div><dt>Cover</dt><dd>{{ $labelFor('cover_type') ?: ($answers['cover']['cover_type'] ?? 'Not recorded') }}</dd></div>
                    <div><dt>Main driver</dt><dd>{{ $quotation->customer?->display_name ?? 'Not recorded' }}</dd></div>
                    <div><dt>No claims</dt><dd>{{ filled($answers['driver']['ncb_years'] ?? null) ? $answers['driver']['ncb_years'].' years' : 'Not recorded' }}</dd></div>
                    <div><dt>Cover start</dt><dd>{{ filled($answers['cover']['inception_date'] ?? null) ? $answers['cover']['inception_date'] : 'Not recorded' }}</dd></div>
                </dl>
                <a class="quote-text-button" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'vehicle']) }}">Edit risk</a>
            </article>
        </div>
    </div>
    <aside class="profile-side">
        <article class="quote-panel">
            <h2>Quotation progress</h2>
            <div class="profile-progress">
                <p><span>Risk details captured</span><strong>{{ $riskCaptured ? 'Complete' : 'In progress' }}</strong></p>
                <p><span>Insurer quotations received</span><strong>{{ $receivedQuotes ? 'Stored' : 'Not yet' }}</strong></p>
                <p><span>Insurer quote selected</span><strong>{{ $quoteSelection ? ($selectionNeedsReview ? 'Needs review' : 'Selected') : 'Not selected' }}</strong></p>
                <p><span>Broker handoff</span><strong>{{ $quoteHandoff ? $quoteHandoff->label() : 'Pending' }}</strong></p>
                @if ($quotation->workflow_state?->value === 'purchase_pending')
                    <p><span>Purchase</span><strong>Pending</strong></p>
                @endif
                @if ($policyIssued)
                    <p><span>Policy issued</span><strong>Confirmed</strong></p>
                @endif
            </div>
        </article>
        <article class="quote-panel">
            <h2>Activity</h2>
            @forelse ($recentActivities as $activity)
                <p class="profile-activity"><strong>{{ $activity->description }}</strong><span>{{ uk_datetime($activity->occurred_at) }}@if ($activity->causer?->name) · {{ $activity->causer->name }}@endif</span></p>
            @empty
                <p class="profile-activity"><strong>Quotation created</strong><span>{{ uk_datetime($quotation->created_at) }}</span></p>
            @endforelse
            <a class="quote-text-button" href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'activity']) }}">View history</a>
        </article>
    </aside>
</section>

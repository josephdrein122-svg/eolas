@php
    $storedSelections = $quotation->latestVersion?->proposal_data['motor_risk']['selections'] ?? [];
    $storedValues = $quotation->latestVersion?->proposal_data['motor_risk']['values'] ?? [];
    $labelFor = function (string $name) use ($storedSelections): string {
        $label = is_array($storedSelections[$name] ?? null) ? trim((string) ($storedSelections[$name]['label'] ?? '')) : '';

        return $label;
    };
    $productCode = $quotation->product?->code;
    $answerVehicle = is_array($answers['vehicle'] ?? null) ? $answers['vehicle'] : [];
    $answerCover = is_array($answers['cover'] ?? null) ? $answers['cover'] : [];
    $homeValues = is_array($quotation->latestVersion?->proposal_data['home_risk']['values'] ?? null)
        ? $quotation->latestVersion->proposal_data['home_risk']['values']
        : [];
    $vehicleName = trim($labelFor('make').' '.($storedValues['model'] ?? ($answerVehicle['model'] ?? '')));

    if ($vehicleName === '') {
        $vehicleName = trim((string) (($answerVehicle['make'] ?? '').' '.($answerVehicle['model'] ?? '')));
    }

    if ($productCode === 'home' && $vehicleName === '') {
        $vehicleName = trim((string) ($homeValues['risk_address'] ?? ''));
    }

    $coverLabel = $labelFor('cover_type');

    if ($coverLabel === '') {
        $coverLabel = trim((string) ($answerCover['cover_required'] ?? $answerCover['cover_type'] ?? ''));
    }

    $ncbYears = $answers['driver']['ncb_years'] ?? $answerCover['ncb_years'] ?? null;
    $coverStart = $answers['cover']['inception_date'] ?? $answerCover['inception_date'] ?? null;
    $registration = trim((string) ($answerVehicle['registration'] ?? ($storedValues['registration'] ?? '')));
    $riskSections = match ($productCode) {
        'taxi' => ['customer', 'vehicle', 'cover'],
        'home' => ['customer', 'property', 'cover'],
        default => ['customer', 'vehicle', 'driver'],
    };
    $sportingProfession = trim((string) ($storedValues['sporting_profession'] ?? ''));

    if (strtolower($sportingProfession) === 'other') {
        $sportingProfession = trim((string) ($storedValues['sporting_profession_other'] ?? ''));
        $sportingProfession = $sportingProfession !== '' ? $sportingProfession : 'Other';
    }

    $teamClub = trim((string) ($storedValues['team_club'] ?? ''));
    $receivedQuotes = (
        $quotation->latestVersion?->relationLoaded('options')
            ? $quotation->latestVersion->options->isNotEmpty()
            : (($quotation->latestVersion?->options_count ?? 0) > 0)
    ) || filled($ratingAttempt);
    $riskCaptured = collect($riskSections)->every(fn (string $key): bool => ! empty($sectionComplete[$key]));
    $policyIssued = $quotation->policy?->status?->value === 'live';
    $snapshot = is_array($quoteSelection?->snapshot ?? null) ? $quoteSelection->snapshot : [];
    $handoffKind = $quoteHandoff?->kind;
    $handoffSnapshot = is_array($quoteHandoff?->snapshot ?? null) ? $quoteHandoff->snapshot : [];
    $schemeLabel = filled($snapshot['scheme'] ?? null) ? (string) $snapshot['scheme'] : 'Not returned';

    if (filled($snapshot['scheme_id'] ?? null)) {
        $schemeLabel .= ' / '.$snapshot['scheme_id'];
    }

    $selectedStatus = $quotation->workflowLabel();
    $openGiState = $openGiTransferState ?? (is_array($openGiPreview ?? null) ? ($openGiPreview['transfer_state'] ?? null) : null);

    if (filled($quotation->purchased_broker_reference)) {
        $selectedStatus = 'Payment successful';
    } elseif ($openGiState === 'confirmed' || filled($quotation->provider_broker_reference)) {
        $selectedStatus = $quotation->workflowLabel();
    } elseif (in_array($openGiState, ['unknown', 'pending'], true)) {
        $selectedStatus = 'Transfer outcome unknown — requires reconciliation';
    } elseif (($handoffSnapshot['open_gi_accepted'] ?? false) === true) {
        $selectedStatus = 'Provider transfer confirmed';
    } elseif ($quoteHandoff && $quoteHandoff->mode === 'simulated') {
        $selectedStatus = $quoteHandoff->label();
    } elseif ($quoteHandoff && $quoteHandoff->status === 'awaiting_real_broker_transfer') {
        $selectedStatus = 'Awaiting broker transfer';
    }

    $draftRows = collect(is_array($shortlist ?? null) ? array_merge($shortlist['send'] ?? [], $shortlist['unused'] ?? []) : [])
        ->filter(fn (array $row): bool => ($row['has_draft'] ?? false) === true && ! str_contains(strtolower((string) ($row['communication_status'] ?? '')), 'sent'));
    $benchmarkPrices = collect(is_array($sourcing['brief']['rows'] ?? null) ? $sourcing['brief']['rows'] : [])
        ->merge(is_array($sourcing['brief']['recommendations'] ?? null) ? $sourcing['brief']['recommendations'] : [])
        ->pluck('indicative')
        ->filter(fn (mixed $price): bool => is_numeric($price))
        ->map(fn (mixed $price): float => (float) $price);
    $benchmark = $benchmarkPrices->isNotEmpty() ? $benchmarkPrices->median() : null;
    $selectedPremium = is_numeric($quoteSelection?->annual_premium ?? null) ? (float) $quoteSelection->annual_premium : null;
    $benchmarkGap = $benchmark !== null && $selectedPremium !== null ? $benchmark - $selectedPremium : null;
    $placementTab = ($quotation->brand?->code === 'HBR' && (request()->filled('shortlist') || request('placement') === 'enquiries')) ? 'enquiries' : 'quotes';
    $handoffPending = ! filled($quotation->provider_broker_reference) && ($handoffSnapshot['open_gi_accepted'] ?? false) !== true;
@endphp
<section class="placement">
    <style>
        .ionad-code-control {
    display: none;
}
.benchmark-gap {
    color: #047857;
    margin: 0;
    font-weight: 700;
    background: #0478571a;
    border: 1px solid #0478573d;
    border-radius: 25px;
    padding: 2px 2px;
    text-align: center;
}
  .btn-soft-blue {
      background: #F0F9FF;
      color: #0369A1;
      border-color: #BAE6FD;
      padding: 5px 10px; 
      font-size: 11.5px; 
      border-radius: 8px;
    }
    .btn-soft-blue:hover { background: #E0F2FE; }

.status-pill {
 text-align: center;
}
dl.rail-facts {
    margin-left: 1em !important;
    margin-right: 1em !important;
    margin-bottom: 2em !important;
}

.benchmark-header {
    display: flex;
    align-items: center;
    justify-content: end;
    gap: 12px;
    margin-bottom: 12px;
}
.broker-ref .btn {
    background: none !important;
    border: 1px solid #ffffff;
}
.is-pink {
    color: #be185d;
    background: #fdf2f8;
    border-color: #fbcfe8;
}

.benchmark-header .benchmark-kicker,
.benchmark-header .benchmark-gap {
    margin: 0;
}
.rail-facts div {
    display: flex !important;
}
.benchmark-gap {
   font-size: 0.7em;
}
.rail-person-name-and-code {
    line-height: 0.7em;
}
.activity-list li:after {
    left: -1em;
}
.progress-list li:before, .activity-list li:before {
    left: -0.7em;
}
    </style>
    @if ($draftRows->isNotEmpty())
        <p class="placement-banner" role="status">
            <span>{{ $draftRows->count() }} underwriter {{ $draftRows->count() === 1 ? 'draft' : 'drafts' }} prepared ({{ $draftRows->pluck('name')->implode(', ') }}). No email has been sent yet.</span>
            <a href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'overview', 'shortlist' => 1]) }}">Review drafts</a>
        </p>
    @elseif ($quoteSelection && empty($selectionNeedsReview))
        <p class="placement-banner is-info" role="status">{{ $quoteSelection->insurer_name }} is the selected quotation. Cover has not been bound.</p>
    @endif
    @include('quotations.partials.aggregator-comparison')
    @php
        $selectionReady = $quoteSelection && empty($selectionNeedsReview);
        $handoffDone = filled($quotation->provider_broker_reference) || ($handoffSnapshot['open_gi_accepted'] ?? false) === true;
    @endphp
    <ol class="placement-steps" aria-label="Quotation progress">
        <li @class(['is-done' => $riskCaptured, 'is-current' => ! $riskCaptured])>
            <span class="step-index" aria-hidden="true">{{ $riskCaptured ? '✓' : '1' }}</span>
            <span>
                <strong>Risk details captured</strong>
                <small>{{ $showRiskCount ? $filled.' / '.$total.' fields' : ($riskCaptured ? 'Completed' : 'In progress') }}</small>
            </span>
        </li>
        <li @class(['is-done' => $receivedQuotes, 'is-current' => $riskCaptured && ! $receivedQuotes])>
            <span class="step-index" aria-hidden="true">{{ $receivedQuotes ? '✓' : '2' }}</span>
            <span>
                <strong>Insurer quotations</strong>
                <small>{{ $receivedQuotes ? 'Quotations stored' : 'Not started' }}</small>
            </span>
        </li>
        <li @class(['is-done' => $selectionReady, 'is-current' => $receivedQuotes && ! $selectionReady])>
            <span class="step-index" aria-hidden="true">{{ $selectionReady ? '✓' : '3' }}</span>
            <span>
                <strong>Insurer quote selected</strong>
                <small>
                    @if ($quoteSelection)
                        {{ $quoteSelection->insurer_name }} {{ money((string) $quoteSelection->annual_premium) }}
                    @else
                        Not selected
                    @endif
                </small>
            </span>
        </li>
        <li @class(['is-done' => $handoffDone, 'is-current' => $quoteSelection && $handoffPending && ! $handoffDone])>
            <span class="step-index" aria-hidden="true">{{ $handoffDone ? '✓' : '4' }}</span>
            <span>
                <strong>Broker handoff — Open GI</strong>
                <small>{{ $handoffDone ? 'Prospect created' : 'Pending Open GI' }}</small>
            </span>
        </li>
    </ol>
    <div class="placement-grid">
    <div class="placement-main">
        <div class="placement-hero">
        @if ($quoteSelection)
            @php
                $selectedParts = collect(preg_split('/\s+/', trim((string) $quoteSelection->insurer_name)) ?: [])->filter(fn (string $part): bool => $part !== '')->values();
                $selectedFirst = (string) ($selectedParts->first() ?? '');
                $selectedInitials = strlen($selectedFirst) <= 4
                    ? strtoupper($selectedFirst)
                    : $selectedParts->take(2)->map(fn (string $part): string => strtoupper(substr($part, 0, 1)))->implode('');
            @endphp
            <article class="quote-panel selected-hero">
                <div class="hero-top">
                    <div class="selected-brand">
                        <span class="insurer-mark" aria-hidden="true">{{ $selectedInitials !== '' ? $selectedInitials : 'IN' }}</span>
                        <div>
                            <p class="quote-kicker">Selected insurer</p>
                            <h2>{{ $quoteSelection->insurer_name }}</h2>
                            <p class="hero-scheme">Scheme {{ $schemeLabel }} · {{ ($snapshot['source'] ?? '') === 'direct' ? 'Quote reference' : 'Open GI reference' }}
                                <span class="quote-code">
                                    @if (($snapshot['source'] ?? '') === 'direct')
                                        {{ filled($snapshot['quote_reference'] ?? null) ? $snapshot['quote_reference'] : 'Recorded by the agent' }}
                                    @else
                                        {{ filled($snapshot['quote_reference'] ?? null) ? $snapshot['quote_reference'] : 'Not returned' }}
                                    @endif
                                </span>
                            </p>
                        </div>
                    </div>
                    <span class="status-pill is-selected">{{ $selectedStatus }}</span>
                </div>
                <div class="hero-price-row">
                    <div>
                        <span>Annual premium</span>
                        <p class="selected-premium">{{ money((string) $quoteSelection->annual_premium) }}</p>
                    </div>
                    <div>
                        <span>Total excess</span>
                        <p class="hero-excess">{{ $quoteSelection->excess !== null ? money((string) $quoteSelection->excess) : 'Not returned' }}</p>
                    </div>
                    <div class="selected-links">
                        <a href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'results']) }}">View insurer details</a>
                        <a href="#insurer-quotations">Change selected quote</a>
                    </div>
                </div>
                @if (! empty($selectionNeedsReview))
                    <p class="hint">This selection belongs to an earlier rating. Review the current insurer results before treating it as the current price.</p>
                @endif
                <div class="selected-actions">
                    @if (! (filled($quotation->provider_broker_reference) && ! filled($quotation->purchased_broker_reference)) && (filled($quotation->operationalBrokerReference()) || $quoteHandoff))
                        @include('quotations.partials.broker-reference')
                    @endif
                    @include('quotations.partials.ionad-code-button')
                </div>
            </article>
        @elseif ($handoffKind === 'no_insurer')
            <article class="quote-panel selected-quote">
                <p class="quote-kicker">Broker quotation required</p>
                <h2>No insurer selected in Eòlas</h2>
                <p>The agent can continue obtaining quotations directly through the broker system.</p>
                <p><strong>{{ $quoteHandoff->label() }}.</strong> Open GI has not received this risk, and no insurer premium has been invented.</p>
                @include('quotations.partials.broker-reference')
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

        <article class="benchmark-card">
           <div class="benchmark-header">
        <p class="benchmark-kicker">Ask Eòlas</p>

        @if ($benchmarkGap !== null)
            <p class="benchmark-gap">
                {{ money(number_format(abs($benchmarkGap), 2, '.', '')) }}
                {{ $benchmarkGap >= 0 ? 'below' : 'above' }}
                historical observation
            </p>
        @endif
    </div>
           
            @if ($benchmark !== null)
                <p class="benchmark-price">{{ money(number_format($benchmark, 2, '.', '')) }}</p>
             
            @else
                <p class="benchmark-price">Not stored</p>
                <p>No verified comparable premium is stored for this risk.</p>
            @endif
            <p class="benchmark-note">Unverified historical observations are not a predicted premium.</p>
             <div style="display:flex;align-items:center;justify-content:end;padding-top:10px;border-top:1px solid #F1F5F9;">
            @if (request()->filled('analysis') || is_array($sourcing['brief']['rows'] ?? null))
                <button class="btn btn-sm btn-soft-blue" type="button" data-insight-open>View insight analysis</button>
            @else
                <a class="btn btn-sm btn-soft-blue" href="{{ request()->fullUrlWithQuery(['analysis' => 'comparable']) }}">View insight analysis</a>
            @endif
        </article>
        </div>
        @include('quotations.partials.placement-tools')
    </div>
    <aside class="placement-rail">
        <article class="quote-panel rail-snapshot">
            <div class="rail-person">
                <span class="quote-avatar" aria-hidden="true">{{ $summaryInitials !== '' ? $summaryInitials : '—' }}</span>
                <div class="rail-person-name-and-code">
                    <p class="rail-name">{{ $quotation->customer?->display_name ?? 'Not recorded' }}</p>
                    <p class="quote-code">{{ $quotation->customer?->reference ?? 'No customer reference' }}</p>
                </div>
                <a class="btn" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'customer']) }}">Edit risk</a>
            </div>
            <dl class="rail-facts">
                <div><dt>{{ $productCode === 'home' ? 'Property' : 'Vehicle' }}</dt><dd>{{ $vehicleName !== '' ? $vehicleName : 'Not recorded' }} <span class="quote-code">({{ $registration }})</span></dd></div>
                <div><dt>Cover</dt><dd>{{ $coverLabel !== '' ? $coverLabel : 'Not recorded' }}@if (filled($ncbYears)) · {{ $ncbYears }} years NCB @endif</dd></div>
                <div><dt>Cover start</dt><dd>{{ filled($coverStart) ? $coverStart : 'Not recorded' }}</dd></div>
                @if ($quotation->brand?->code === 'HBR')
                    <div><dt>Sport</dt><dd class="is-pink">{{ trim($sportingProfession.($teamClub !== '' ? ' · '.$teamClub : '')) !== '' ? trim($sportingProfession.($teamClub !== '' ? ' · '.$teamClub : '')) : 'Not recorded' }}</dd></div>
                @endif
            </dl>
            <p class="rail-contact" style="display:none;">
                @if ($quotation->customer?->email)
                    <a href="mailto:{{ $quotation->customer->email }}">{{ $quotation->customer->email }}</a>
                @else
                    Email not recorded
                @endif
                · {{ $quotation->customer?->phone ?: 'Phone not recorded' }}
            </p>
        </article>
        <article class="quote-panel rail-calculator">
            <h2>Customer quote</h2>
            @php
                $storedConfirmation = is_array($insurerConfirmation ?? null) ? ($insurerConfirmation['confirmation'] ?? null) : null;
            @endphp
            <dl class="rail-facts">
                <div>
                    <dt>Selected insurer</dt>
                    <dd>{{ $quoteSelection ? money((string) $quoteSelection->annual_premium) : 'Not selected' }}</dd>
                </div>
                @if ($storedConfirmation)
                    <div><dt>Insurer premium</dt><dd>{{ money((string) $storedConfirmation->insurer_premium) }}</dd></div>
                    <div><dt>IPT</dt><dd>{{ money((string) $storedConfirmation->ipt) }}</dd></div>
                    <div><dt>Insurer fees</dt><dd>{{ money((string) $storedConfirmation->insurer_fees) }}</dd></div>
                    <div><dt>Customer premium</dt><dd>{{ money((string) $storedConfirmation->customer_premium) }}</dd></div>
                @endif
            </dl>
            @if ($benchmark !== null && $selectedPremium !== null)
                <p class="rail-vs">Historical observation {{ money(number_format($benchmark, 2, '.', '')) }}. Selected price is {{ money(number_format(abs($benchmarkGap), 2, '.', '')) }} {{ $benchmarkGap >= 0 ? 'below' : 'above' }} it.</p>
            @endif
        </article>
        <article class="quote-panel">
            <h2>Documents and e-signature</h2>
            <p class="status-pill">{{ ($esignPack ?? null) instanceof \App\Models\ESignPack ? $esignPack->statusLabel() : 'Not requested' }}</p>
            <p>The proposal, statement of fact and signing pack are on the Documents tab.</p>
            <a class="btn" href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'documents']) }}">Open documents</a>
        </article>
        <article class="quote-panel">
            <h2>Quotation activity</h2>
            <ol class="activity-list">
                @forelse ($recentActivities->take(4) as $activity)
                    <li>
                        <strong>{{ $activity->description }}</strong>
                        <span>{{ uk_datetime($activity->occurred_at) }}
                            @if ($activity->causer?->name)
                                · {{ $activity->causer->name }}
                            @endif
                        </span>
                    </li>
                @empty
                    <li>
                        <strong>Quotation created</strong>
                        <span>{{ uk_datetime($quotation->created_at) }}</span>
                    </li>
                @endforelse
            </ol>
            <a class="quote-text-button" href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'activity']) }}">View full activity</a>
        </article>
    </aside>
    </div>
</section>

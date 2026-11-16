@if (is_array($motorDiagnostic ?? null) && ($motorDiagnostic['provider'] ?? '') === 'nvt')
    <section class="rating-readiness">
        @php
            $canRate = ($motorDiagnostic['can_rate'] ?? false) === true;
            $riskReady = ($motorDiagnostic['ready'] ?? false) === true;
            $ratingIssues = array_values(array_filter(
                [...($motorDiagnostic['missing'] ?? []), ...($motorDiagnostic['blockers'] ?? [])],
                fn (mixed $item): bool => is_string($item) && $item !== '',
            ));
        @endphp
        @if (($motorDiagnostic['provider'] ?? '') === 'nvt' && config('integrations.providers.nvt.private_car.test_preset') && app()->environment('local'))
            <form method="post" action="{{ route('quotations.agent.nvt-test-preset', $quotation) }}">
                @csrf
                <button class="btn" type="submit">NVT test data preset</button>
            </form>
            <p>Test data only. It fills example cover, driver and vehicle answers and does not replace the customer name or registration. It does not send a quotation.</p>
        @endif
        @unless (! empty($ratingInDock))
            @include('quotations.partials.rating-action')
        @endunless
        @if ($ratingIssues !== [])
            <p>Correct these before requesting insurer prices.</p>
            <ul>
                @foreach ($ratingIssues as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
        @endif
        @if (auth()->user()?->hasPermission('integrations.uat-rate'))
            <details class="quote-integration">
                <summary>Administrator record</summary>
                <h3>NVT Private Car</h3>
                <p>Get Quote uses NVT for {{ $quotation->brand?->name ?? 'this branch' }}. Saving the quotation does not send a request.</p>
                <p>Selected NVT settings: product {{ ($motorDiagnostic['product_code'] ?? '') !== '' ? $motorDiagnostic['product_code'] : 'not selected' }}, vehicle type {{ ($motorDiagnostic['vehicle_type'] ?? '') !== '' ? $motorDiagnostic['vehicle_type'] : 'not selected' }}, source {{ ($motorDiagnostic['source'] ?? '') !== '' ? $motorDiagnostic['source'] : 'not selected' }}, intermediary {{ ($motorDiagnostic['intermediary'] ?? '') !== '' ? $motorDiagnostic['intermediary'] : 'not selected' }}.</p>
                <ul class="rating-checklist">
                    @foreach (['customer' => 'Customer details', 'vehicle' => 'Vehicle details', 'address' => 'Address', 'driver' => 'Drivers', 'cover' => 'Cover'] as $key => $label)
                        <li @class(['is-complete' => ! empty($sectionComplete[$key]), 'is-open' => empty($sectionComplete[$key])])>{{ $label }}: {{ ! empty($sectionComplete[$key]) ? 'Complete' : 'Still needed' }}</li>
                    @endforeach
                    <li @class(['is-complete' => ($motorDiagnostic['blockers'] ?? []) === [], 'is-open' => ($motorDiagnostic['blockers'] ?? []) !== []])>NVT Private Car configuration: {{ ($motorDiagnostic['blockers'] ?? []) === [] ? 'The confirmed product settings are present.' : 'NVT still has to confirm the Private Car product.' }}</li>
                    <li @class(['is-complete' => $riskReady, 'is-open' => ! $riskReady])>Saved risk: {{ $riskReady ? 'Ready for one NVT request.' : 'Not ready for an NVT request.' }}</li>
                </ul>
                @foreach ($motorDiagnostic['uncertainties'] ?? [] as $item)
                    <p>{{ $item }}</p>
                @endforeach
                @if (($motorDiagnostic['unplaced'] ?? []) !== [])
                    <p>These saved details stay on the quotation. The confirmed request has no element for them: {{ implode(', ', $motorDiagnostic['unplaced']) }}.</p>
                @endif
                <p>{{ $filled }} of {{ $total }} required details are filled in. That count is the form. It is separate from the NVT product settings and any stored insurer result.</p>
                @unless (! empty($ratingCompact))
            @include('quotations.partials.vehicle-verification-summary')
        @endunless
            </details>
        @endif
    </section>
@elseif (is_array($motorGate ?? null))
    <section class="rating-readiness">
        @php
            $liveConnection = ($motorDiagnostic['environment'] ?? 'uat') === 'live';
            $connectionReady = true;
            foreach ($motorGate['blockers'] as $blocker) {
                if (str_contains($blocker, 'No RequestorID') || str_contains($blocker, 'No BrokerReference')) {
                    $connectionReady = false;
                }
            }
            $canRate = ($motorDiagnostic['can_rate'] ?? false) === true;
            $riskReady = ($motorDiagnostic['ready'] ?? false) === true;
            $ratingOpen = ($motorDiagnostic['open'] ?? false) === true;
            $withoutAbi = ($motorDiagnostic['without_abi'] ?? false) === true;
            $quoteReady = $canRate && $riskReady;
            $ratingIssues = array_values(array_filter(
                [...($motorDiagnostic['missing'] ?? []), ...($motorDiagnostic['blockers'] ?? [])],
                fn (mixed $item): bool => is_string($item) && $item !== '',
            ));
        @endphp
        @if ($ratingIssues !== [])
            <p>Correct these before requesting insurer prices.</p>
            <ul>
                @foreach ($ratingIssues as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
        @endif
        @unless (! empty($ratingInDock))
            @include('quotations.partials.rating-action')
        @endunless
        @unless (! empty($ratingCompact))
            @include('quotations.partials.vehicle-verification-summary')
        @endunless
        @if (auth()->user()?->hasPermission('integrations.uat-rate'))
            <details class="quote-integration">
                <summary>Administrator record</summary>
                <h3>{{ $liveConnection ? 'Open GI Live' : 'Open GI UAT — Diagnostic Rating' }}</h3>
                <p>{{ $liveConnection ? 'All Sport uses the Live Hosted eQuotes service. A Live quotation is not sent unless submission is authorised. Saving the quotation and previewing the XML do not contact an insurer.' : 'Get Quote sends one diagnostic request when this saved risk is valid. The result is labelled diagnostic and is not for sale. Saving the quotation does not send a request.' }}</p>
                <ul class="rating-checklist">
                    @foreach (['customer' => 'Customer details', 'vehicle' => 'Vehicle details', 'address' => 'Address', 'driver' => 'Drivers', 'cover' => 'Cover'] as $key => $label)
                        <li @class(['is-complete' => ! empty($sectionComplete[$key]), 'is-open' => empty($sectionComplete[$key])])>{{ $label }}: {{ ! empty($sectionComplete[$key]) ? 'Complete' : 'Still needed' }}</li>
                    @endforeach
                    <li @class(['is-complete' => $connectionReady, 'is-open' => ! $connectionReady])>Open GI connection: {{ $connectionReady ? 'Configured for the shared broker account.' : 'Not configured for this broker.' }}</li>
                    <li @class(['is-complete' => $riskReady, 'is-open' => ! $riskReady])>Saved risk: {{ $riskReady ? ($liveConnection ? 'Ready for a Live quotation.' : 'Ready for a diagnostic request.') : 'Not ready for a rating request.' }}</li>
                    <li @class(['is-complete' => ($motorDiagnostic['select_list'] ?? '') !== '' || ! $liveConnection])>Insurer panel: {{ $liveConnection ? ((($motorDiagnostic['select_list'] ?? '') !== '') ? 'SelectList '.$motorDiagnostic['select_list'].' is the Live panel. Lookup, vehicle specification and rating use this same Live service.' : 'The Live SelectList is not configured, so a Live quotation is not sent.') : ((($motorDiagnostic['select_list'] ?? '') !== '') ? 'The configured SelectList is included.' : 'SelectList is omitted for this UAT request. The verified Live SelectList is stored separately and is not used here. The result stays diagnostic.') }}</li>
                    <li @class(['is-complete' => ($motorDiagnostic['schema_valid'] ?? null) === true, 'is-open' => ($motorDiagnostic['schema_valid'] ?? null) !== true])>Provider XML: {{ ($motorDiagnostic['schema_valid'] ?? null) === true ? 'Valid against the Motor schema.' : 'Not valid yet. The reason is listed below.' }}</li>
                    <li @class(['is-complete' => $quoteReady, 'is-open' => ! $quoteReady])>Ready for insurer rating: {{ $quoteReady ? 'Yes. Get Quote is available.' : 'No.' }}</li>
                    <li @class(['is-complete' => ($motorDiagnostic['attempts'] ?? 0) > 0, 'is-open' => ($motorDiagnostic['attempts'] ?? 0) === 0])>Insurer rating requested: {{ ($motorDiagnostic['attempts'] ?? 0) > 0 ? $motorDiagnostic['attempts'].' stored '.($motorDiagnostic['attempts'] === 1 ? 'attempt' : 'attempts') : 'Not yet' }}</li>
                </ul>
                @if (($motorDiagnostic['attempts'] ?? 0) > 0)
                    <p>{{ $motorDiagnostic['attempts'] }} diagnostic {{ $motorDiagnostic['attempts'] === 1 ? 'attempt is' : 'attempts are' }} already stored on this version. Another Get Quote keeps those results and adds a new attempt.</p>
                @endif
                @foreach ($motorDiagnostic['uncertainties'] ?? [] as $item)
                    <p>{{ $item }}</p>
                @endforeach
                @if ($profile && filled($profile->values['industry'] ?? null))
                    <p>Industry is kept on the quotation. It is not sent. Employer's business is the separate business-type question.</p>
                @endif
                @if ($profile && filled($profile->values['usage'] ?? null))
                    <p>An earlier vehicle-usage answer is kept. The six usage questions are the answers that would be sent. They only block a rating request when they disagree with that earlier answer.</p>
                @endif
                <p>{{ $filled }} of {{ $total }} required details are filled in. That count is the form. It is not provider mapping, Open GI authorisation, or a stored insurer price.</p>
                <ul>
                    @foreach ($motorGate['blockers'] as $blocker)
                        <li>{{ $blocker }}</li>
                    @endforeach
                </ul>
            </details>
        @endif
    </section>
@endif

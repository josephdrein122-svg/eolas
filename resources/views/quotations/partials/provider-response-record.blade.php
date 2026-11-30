@if ($diagnosticResults && auth()->user()?->hasPermission('integrations.uat-rate'))
    <details>
        <summary>Provider response record</summary>
        @if (($privateCarProvider ?? 'open_gi') === 'nvt')
            <strong>NVT — Private Car</strong>
            <p>These results came from NVT. They are not a customer-ready All Sport offer and they are not for sale.</p>
        @else
            @php
                $diagnosticOptions = $quotation->latestVersion?->options ?? $results;
                $attemptRecords = [];
                foreach ($diagnosticOptions as $storedResult) {
                    if (($storedResult->response_data['diagnostic'] ?? false) !== true) {
                        continue;
                    }
                    $attemptKey = (string) ($storedResult->response_data['attempt_number'] ?? 'earlier');
                    $attemptRecords[$attemptKey] ??= $storedResult;
                }
            @endphp
            @foreach ($attemptRecords as $attemptResult)
                @php
                    $attemptEnvironment = $attemptResult->response_data['environment'] ?? null;
                    $attemptLabel = $attemptResult->response_data['label'] ?? null;
                    if (! is_string($attemptLabel) || $attemptLabel === '' || str_contains($attemptLabel, 'UAT')) {
                        $attemptLabel = $attemptEnvironment === 'live' ? 'Open GI Live' : 'Open GI';
                    }
                    $attemptEndpoint = $attemptResult->response_data['endpoint'] ?? null;
                    $submittedPostcodes = $attemptResult->response_data['submitted_postcodes'] ?? null;
                @endphp
                <strong>{{ $attemptLabel }}</strong>
                <p>Attempt {{ $attemptResult->response_data['attempt_number'] ?? 'not stored' }}. Environment: {{ $attemptEnvironment === 'live' ? 'Open GI Live' : ($attemptEnvironment === 'uat' ? 'Open GI' : (is_string($attemptEnvironment) && $attemptEnvironment !== '' ? $attemptEnvironment : 'not stored on this attempt')) }}. Endpoint: {{ is_string($attemptEndpoint) && $attemptEndpoint !== '' ? $attemptEndpoint : 'not stored on this attempt' }}. Recorded {{ uk_datetime($attemptResult->quoted_at) }}.</p>
                @if (filled($attemptResult->reason_code) || filled($attemptResult->reason_text))
                    <p>Provider {{ $attemptResult->reason_code ?: 'code not stored' }}: {{ $attemptResult->reason_text ?: 'message not stored' }}</p>
                @endif
                @if (is_array($submittedPostcodes) && $submittedPostcodes !== [])
                    <ul>
                        @foreach ($submittedPostcodes as $submittedPostcode)
                            @if (is_array($submittedPostcode) && filled($submittedPostcode['element'] ?? null))
                                <li>{{ $submittedPostcode['element'] }}: {{ $submittedPostcode['value'] ?? '' }}</li>
                            @endif
                        @endforeach
                    </ul>
                    @if (filled($attemptResult->response_data['submitted_postcodes_note'] ?? null))
                        <p>{{ $attemptResult->response_data['submitted_postcodes_note'] }}</p>
                    @endif
                @endif
            @endforeach
            <p>Each attempt keeps the environment stored with that response. These results are not a customer-ready offer and they are not for sale.</p>
        @endif
        @php
            $diagnosticReference = null;
            $diagnosticHttp = null;
            foreach ($diagnosticOptions ?? $results as $storedResult) {
                if (($storedResult->response_data['diagnostic'] ?? false) !== true) {
                    continue;
                }
                if ($diagnosticReference === null && filled($storedResult->external_reference)) {
                    $diagnosticReference = $storedResult->external_reference;
                }
                if ($diagnosticHttp === null && filled($storedResult->response_data['http_status'] ?? null)) {
                    $diagnosticHttp = $storedResult->response_data['http_status'];
                }
            }
        @endphp
        @if ($diagnosticReference)
            <p>{{ ($privateCarProvider ?? 'open_gi') === 'nvt' ? 'NVT' : 'Open GI' }} quote reference: {{ $diagnosticReference }}</p>
        @endif
        @if ($diagnosticHttp)
            <p>HTTP status: {{ $diagnosticHttp }}</p>
        @endif
        <ul>
            @php $diagnosticAttempt = null; @endphp
            @foreach ($diagnosticOptions ?? $results as $storedResult)
                @if (($storedResult->response_data['diagnostic'] ?? false) !== true)
                    @continue
                @endif
                @if (($storedResult->response_data['attempt_number'] ?? null) !== $diagnosticAttempt)
                    @php $diagnosticAttempt = $storedResult->response_data['attempt_number'] ?? null; @endphp
                    <li>{{ $diagnosticAttempt ? 'Rating attempt '.$diagnosticAttempt : 'Earlier rating' }}</li>
                @endif
                <li>
                    Sequence {{ $storedResult->response_data['sequence'] ?? 'not supplied' }}:
                    {{ $storedResult->response_data['insurer_name'] ?? ($storedResult->insurer?->name ?? 'Not recorded') }},
                    scheme {{ $storedResult->response_data['scheme'] ?? 'not supplied' }},
                    {{ $storedResult->outcome?->label() ?? 'Not recorded' }}
                    @php $storedPremium = is_numeric($storedResult->total) ? $storedResult->total : (is_numeric($storedResult->gross_premium) ? $storedResult->gross_premium : null); @endphp
                    @if (is_numeric($storedPremium))
                        — {{ money((string) $storedPremium) }}
                    @endif
                    @if (filled($storedResult->reason_text))
                        — {{ $storedResult->reason_text }}
                    @endif
                    @if (filled($storedResult->response_data['provider_marker'] ?? null))
                        — marker {{ $storedResult->response_data['provider_marker'] }}
                    @endif
                    @if (filled($storedResult->response_data['provider_fail'] ?? null))
                        — provider code {{ $storedResult->response_data['provider_fail'] }}
                    @endif
                    @if ($storedResult->outcome?->value !== 'quoted')
                        — no premium returned
                    @endif
                </li>
            @endforeach
        </ul>
    </details>
@endif

@if (is_array($openGiDiagnostics ?? null))
    <details class="quote-integration">
        <summary>Open GI request and response</summary>
        <p>These are the documents kept for rating. A reconstructed document is labelled and is not treated as the transmitted request. The standalone comparison uses a different historical risk. It is not applied to this quotation.</p>
        @forelse ($openGiDiagnostics['attempts'] as $diagnosticAttempt)
            <section class="quote-panel">
                <h3>Rating attempt {{ $diagnosticAttempt['number'] }}</h3>
                <dl class="quote-figures">
                    <div><dt>Recorded</dt><dd>{{ $diagnosticAttempt['at'] ?: 'Not stored' }}</dd></div>
                    <div><dt>Environment</dt><dd>{{ ($diagnosticAttempt['environment'] ?? '') === 'live' ? 'Open GI Live' : 'Open GI' }}</dd></div>
                    <div><dt>Endpoint</dt><dd>{{ $diagnosticAttempt['endpoint'] }}</dd></div>
                    <div><dt>Product</dt><dd>{{ $diagnosticAttempt['product'] }}</dd></div>
                    <div><dt>SelectList</dt><dd>{{ $diagnosticAttempt['select_list'] !== '' ? $diagnosticAttempt['select_list'] : 'Not stored' }}</dd></div>
                </dl>
                <p>
                    <a class="btn" href="{{ route('quotations.agent.open-gi-diagnostic', ['quotation' => $quotation, 'attempt' => $diagnosticAttempt['id']]) }}">Download report</a>
                    <a class="btn" href="{{ route('quotations.agent.open-gi-diagnostic', ['quotation' => $quotation, 'attempt' => $diagnosticAttempt['id'], 'redacted' => 1]) }}">Download redacted report</a>
                </p>
                <details open>
                    <summary>Outgoing Risk XML</summary>
                    <p>{{ $diagnosticAttempt['risk_note'] }}</p>
                    <button class="btn" type="button" data-copy-xml="open-gi-risk-{{ $diagnosticAttempt['id'] }}">Copy XML</button>
                    <textarea id="open-gi-risk-{{ $diagnosticAttempt['id'] }}" readonly rows="16">{{ $diagnosticAttempt['risk_xml'] }}</textarea>
                </details>
                <details>
                    <summary>Outgoing SOAP Request</summary>
                    <p>{{ $diagnosticAttempt['request_note'] }}</p>
                    @if ($diagnosticAttempt['soap_request'] !== '')
                        <button class="btn" type="button" data-copy-xml="open-gi-soap-request-{{ $diagnosticAttempt['id'] }}">Copy XML</button>
                        <textarea id="open-gi-soap-request-{{ $diagnosticAttempt['id'] }}" readonly rows="16">{{ $diagnosticAttempt['soap_request'] }}</textarea>
                    @else
                        <p>The SOAP envelope was not stored for this attempt. The getQuote request parameters are below.</p>
                    @endif
                    @if ($diagnosticAttempt['request_xml'] !== '')
                        <button class="btn" type="button" data-copy-xml="open-gi-request-{{ $diagnosticAttempt['id'] }}">Copy request XML</button>
                        <textarea id="open-gi-request-{{ $diagnosticAttempt['id'] }}" readonly rows="10">{{ $diagnosticAttempt['request_xml'] }}</textarea>
                    @endif
                </details>
                <details>
                    <summary>Incoming SOAP Response</summary>
                    <p>{{ $diagnosticAttempt['response_note'] }}</p>
                    @if ($diagnosticAttempt['soap_response'] !== '')
                        <button class="btn" type="button" data-copy-xml="open-gi-soap-response-{{ $diagnosticAttempt['id'] }}">Copy Response</button>
                        <textarea id="open-gi-soap-response-{{ $diagnosticAttempt['id'] }}" readonly rows="16">{{ $diagnosticAttempt['soap_response'] }}</textarea>
                    @elseif ($diagnosticAttempt['response_xml'] !== '')
                        <p>The SOAP envelope was not stored. This is the provider response body retained for the attempt.</p>
                        <button class="btn" type="button" data-copy-xml="open-gi-response-{{ $diagnosticAttempt['id'] }}">Copy Response</button>
                        <textarea id="open-gi-response-{{ $diagnosticAttempt['id'] }}" readonly rows="16">{{ $diagnosticAttempt['response_xml'] }}</textarea>
                    @else
                        <p>No provider response is stored for this attempt.</p>
                    @endif
                </details>
                <details>
                    <summary>Parsed Results</summary>
                    @if ($diagnosticAttempt['parsed'] === [])
                        <p>No insurer results were parsed from the stored response.</p>
                    @else
                        <div class="table-wrap">
                            <table>
                                <thead><tr><th>Insurer</th><th>Scheme</th><th>Scheme ID</th><th>Premium</th><th>IPT</th><th>Excess</th><th>Decision</th><th>Reason</th><th>Workings</th><th>Marker</th><th>Reference</th></tr></thead>
                                <tbody>
                                @foreach ($diagnosticAttempt['parsed'] as $parsedResult)
                                    <tr>
                                        <td>{{ $parsedResult['insurer'] ?: 'Not supplied' }}</td>
                                        <td>{{ $parsedResult['scheme'] ?: 'Not supplied' }}</td>
                                        <td>{{ $parsedResult['scheme_id'] ?: 'Not supplied' }}</td>
                                        <td>{{ $parsedResult['premium'] ?: 'Not returned' }}</td>
                                        <td>{{ $parsedResult['ipt'] ?: 'Not returned' }}</td>
                                        <td>{{ $parsedResult['total_excess'] ?: 'Not returned' }}</td>
                                        <td>{{ $parsedResult['decision'] ?: 'Not supplied' }}</td>
                                        <td>{{ $parsedResult['reason'] ?: 'Not supplied' }}</td>
                                        <td>{{ $parsedResult['workings'] ?: 'Not returned' }}</td>
                                        <td>{{ $parsedResult['marker'] ?: ($parsedResult['fail'] ? 'eFail '.$parsedResult['fail'] : 'Not supplied') }}</td>
                                        <td>{{ $parsedResult['reference'] ?: 'Not supplied' }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </details>
                <details>
                    <summary>Comparison with the successful standalone risk</summary>
                    <p>The standalone request returned an ABC Insurance premium for a different test risk. Highlighted rows differ from that request. They are not copied onto this quotation.</p>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>XML field</th><th>Successful standalone value</th><th>Eòlas submitted value</th><th>Difference</th></tr></thead>
                            <tbody>
                            @foreach ($diagnosticAttempt['comparison'] as $comparisonRow)
                                @if ($comparisonRow['status'] === 'same')
                                    @continue
                                @endif
                                <tr>
                                    <td>{{ $comparisonRow['path'] }}</td>
                                    <td>{{ $comparisonRow['standalone'] !== '' ? $comparisonRow['standalone'] : 'Not present' }}</td>
                                    <td>{{ $comparisonRow['submitted'] !== '' ? $comparisonRow['submitted'] : 'Not present' }}</td>
                                    <td>{{ $comparisonRow['status'] }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <details>
                        <summary>Unchanged fields</summary>
                        <div class="table-wrap">
                            <table>
                                <thead><tr><th>XML field</th><th>Value</th></tr></thead>
                                <tbody>
                                @foreach ($diagnosticAttempt['comparison'] as $comparisonRow)
                                    @if ($comparisonRow['status'] !== 'same')
                                        @continue
                                    @endif
                                    <tr>
                                        <td>{{ $comparisonRow['path'] }}</td>
                                        <td>{{ $comparisonRow['submitted'] }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                </details>
            </section>
        @empty
            <p>No Open GI rating attempt is stored for this quotation.</p>
        @endforelse
    </details>
@endif

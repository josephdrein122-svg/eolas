@if (is_array($openGiPreview ?? null) && auth()->user()?->hasPermission('quotes.create'))
    @php
        $state = $openGiPreview['transfer_state'] ?? null;
        $stateLabel = match ($state) {
            'confirmed' => 'Prospect created',
            'failed' => 'Not accepted',
            'pending', 'unknown' => 'Needs review',
            default => 'Not sent',
        };
        $catalogueLabels = [
            'implemented_verified' => 'Verified',
            'implemented_awaiting_uat' => 'Included when saved',
            'awaiting_enumeration' => 'Code not resolved',
            'awaiting_field_definition' => 'Field name not confirmed',
            'not_captured' => 'Not captured',
            'not_returned_by_nvt' => 'Not returned by NVT',
            'unsupported_or_readonly' => 'Not written',
        ];
    @endphp
    <article class="open-gi-record" id="open-gi-transfer">
        <header class="open-gi-record-head">
            <div>
                <p class="quote-kicker">Open GI</p>
                <h2>Prospect transfer</h2>
                <p>What was sent for this quotation, and what Open GI returned.</p>
            </div>
            <span @class(['status-pill', 'is-selected' => $state === 'confirmed'])>{{ $stateLabel }}</span>
        </header>

        <dl class="open-gi-facts">
            <div><dt>Customer</dt><dd>{{ $openGiPreview['customer'] }}</dd></div>
            <div><dt>Product</dt><dd>{{ $openGiPreview['product'] }}</dd></div>
            <div><dt>Registration</dt><dd>{{ $openGiPreview['registration'] ?? 'Not recorded' }}</dd></div>
            <div><dt>Insurer</dt><dd>{{ $openGiPreview['kind'] === 'selected_insurer' ? ($openGiPreview['insurer'] ?: 'Not recorded') : 'No insurer selected' }}</dd></div>
            <div><dt>Cover date</dt><dd>{{ $openGiPreview['cover_date'] ?? 'Not recorded' }}</dd></div>
            <div><dt>Branch</dt><dd>{{ filled($openGiPreview['recorded_branch'] ?? null) ? $openGiPreview['recorded_branch'] : ($openGiPreview['branch'] !== '' ? $openGiPreview['branch'] : 'Not authorised') }}</dd></div>
            <div><dt>Prospect</dt><dd>{{ filled($openGiPreview['broker_reference'] ?? null) ? $openGiPreview['broker_reference'] : 'Not created' }}</dd></div>
            <div><dt>Policy</dt><dd>{{ filled($openGiPreview['policy_reference'] ?? null) ? $openGiPreview['policy_reference'] : 'Not created' }}</dd></div>
        </dl>

        @if (($openGiPreview['can_transmit'] ?? false) !== true && ! filled($quotation->provider_broker_reference) && ! in_array($state, ['pending', 'unknown', 'confirmed'], true))
            <p class="open-gi-note">Transmission is not authorised. No Open GI request has been sent.</p>
        @endif

        @if (filled($openGiPreview['transfer_message'] ?? null))
            @php
                $returnLines = preg_split('/(?<=\.)\s+|(?=Open GI returned )|(?=The submitted )|(?=Open GI stored )/', (string) $openGiPreview['transfer_message']) ?: [];
                $returnLines = array_values(array_filter(array_map(trim(...), $returnLines), fn (string $line): bool => $line !== ''));
                $returnNotes = [];

                foreach ($returnLines as $returnLine) {
                    if ($returnNotes !== [] && str_starts_with($returnLine, 'Eòlas did not')) {
                        $returnNotes[array_key_last($returnNotes)] .= ' '.$returnLine;
                        continue;
                    }

                    $returnNotes[] = $returnLine;
                }
            @endphp
            <div @class(['open-gi-return', 'is-failed' => $state === 'failed']) role="status">
                <p>{{ $returnNotes[0] }}</p>
                @if (count($returnNotes) > 1)
                    <ul>
                        @foreach (array_slice($returnNotes, 1) as $returnNote)
                            <li>{{ $returnNote }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif

        @if (($openGiPreview['missing'] ?? []) !== [])
            <section class="open-gi-block">
                <h3>Left out</h3>
                <p>These details are not filled. You can still send this prospect. They will be left out.</p>
                <ul>
                    @foreach ($openGiPreview['missing'] as $item)
                        <li>{{ $item }}</li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if (($openGiPreview['unmapped'] ?? []) !== [])
            <section class="open-gi-block">
                <h3>Saved, not in the verified fields</h3>
                <ul>
                    @foreach ($openGiPreview['unmapped'] as $item)
                        <li>{{ $item }}</li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="open-gi-block">
            <h3>Transfers</h3>
            @if (($openGiPreview['history'] ?? []) === [])
                @if (filled($quotation->provider_broker_reference))
                    <p>Open GI prospect {{ $quotation->provider_broker_reference }} is stored on this quotation. @if (filled($quotation->provider_policy_reference)) Policy {{ $quotation->provider_policy_reference }}. @endif The transfer response is not attached to this view.</p>
                @else
                    <p>No Open GI response has been recorded for this quotation.</p>
                @endif
            @else
                @foreach ($openGiPreview['history'] as $attempt)
                    <article class="open-gi-attempt">
                        <header>
                            <strong>{{ $attempt['recorded_at'] }}</strong>
                            <span class="status-pill">{{ ucfirst((string) $attempt['state']) }}</span>
                        </header>
                        @if (filled($attempt['broker_reference'] ?? null))
                            <p>Prospect {{ $attempt['broker_reference'] }}@if (filled($quotation->provider_policy_reference)) · Policy {{ $quotation->provider_policy_reference }}@endif</p>
                        @endif
                        @if (filled($attempt['message']))
                            <p>{{ $attempt['message'] }}</p>
                        @endif
                        @if (($attempt['fields'] ?? []) !== [])
                            <div class="table-wrap"><table>
                                <thead><tr><th>Section</th><th>Field</th><th>Result</th></tr></thead>
                                <tbody>
                                @foreach ($attempt['fields'] as $field)
                                    <tr>
                                        <td>{{ $field['section'] }}</td>
                                        <td>{{ $field['tag'] }}</td>
                                        <td>{{ $field['result'] }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table></div>
                        @endif
                        @if (filled($attempt['request_xml'] ?? null))
                            <details>
                                <summary>Submitted XML</summary>
                                <pre class="evidence">{{ $attempt['request_xml'] }}</pre>
                            </details>
                        @endif
                        @if (filled($attempt['response_xml'] ?? null))
                            <details>
                                <summary>Open GI response</summary>
                                <pre class="evidence">{{ $attempt['response_xml'] }}</pre>
                            </details>
                        @endif
                    </article>
                @endforeach
            @endif
        </section>

        @php
            $codeRows = array_values(array_filter(
                $openGiPreview['expansion']['rows'] ?? [],
                fn (array $field): bool => ($field['mapping_status'] ?? '') !== '',
            ));
        @endphp
        @if ($codeRows !== [])
            <details class="open-gi-fold">
                <summary>Enumeration diagnostics</summary>
                <div class="table-wrap"><table>
                    <thead><tr><th>Field</th><th>Original</th><th>List</th><th>Matched</th><th>Code</th><th>Source</th><th>Status</th></tr></thead>
                    <tbody>
                    @foreach ($codeRows as $field)
                        <tr>
                            <td>{{ $field['frame'] }}/{{ $field['field'] }}</td>
                            <td>{{ $field['saved'] }}</td>
                            <td>{{ $field['table'] !== '' ? $field['table'] : 'None' }}</td>
                            <td>{{ $field['matched_description'] !== '' ? $field['matched_description'] : 'None' }}</td>
                            <td>{{ $field['value'] !== '' ? $field['value'] : 'Not submitted' }}</td>
                            <td>{{ $field['mapping_source'] }}</td>
                            <td>{{ $field['mapping_status'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                @foreach ($codeRows as $field)
                    @if (($field['options'] ?? []) !== [])
                        <p>Stored {{ $field['table'] }} options for {{ $field['frame'] }}/{{ $field['field'] }}</p>
                        <ul>
                            @foreach ($field['options'] as $option)
                                <li>{{ $option['code'] }} — {{ $option['description'] }}</li>
                            @endforeach
                        </ul>
                    @endif
                @endforeach
            </details>
        @endif

        @if (is_array($openGiPreview['expansion'] ?? null))
            <details class="open-gi-fold">
                <summary>Field mapping</summary>
                <p>{{ $openGiPreview['expansion']['relationship'] }}</p>
                <div class="table-wrap"><table>
                    <thead><tr><th>Field</th><th>Status</th><th>Saved</th><th>Sent</th><th>Why</th></tr></thead>
                    <tbody>
                    @foreach ($openGiPreview['expansion']['rows'] as $field)
                        <tr>
                            <td>{{ $field['frame'] }}/{{ $field['field'] }}</td>
                            <td>{{ $catalogueLabels[$field['bucket']] ?? $field['bucket'] }}</td>
                            <td>{{ $field['saved'] !== '' ? $field['saved'] : '—' }}</td>
                            <td>{{ $field['value'] !== '' ? $field['value'] : '—' }}</td>
                            <td>{{ $field['note'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </details>
        @endif

        @if (($openGiPreview['field_checks'] ?? []) !== [])
            <details class="open-gi-fold">
                <summary>Fields checked on the Open GI record</summary>
                <ul>
                    @foreach ($openGiPreview['field_checks'] as $check)
                        <li>{{ $check->frame }}/{{ $check->field }} submitted as {{ $check->submitted_value }}. {{ $check->verified_at !== null ? 'Checked on the Open GI record.' : 'Response '.$check->api_state.'.' }} {{ $check->note }}</li>
                    @endforeach
                </ul>
            </details>
        @endif
    </article>
@endif

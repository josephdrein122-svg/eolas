@if (is_array($openGiPreview['expansion'] ?? null) && auth()->user()?->hasPermission('quotes.create') === true)
    @php
        $storedPreview = session('open_gi_comprehensive');
        $uatPreview = is_array($storedPreview) && ($storedPreview['quotation_id'] ?? null) === $quotation->id
            ? $storedPreview
            : session('open_gi_uat');
        $latestComprehensive = collect($openGiPreview['history'] ?? [])->first(fn (array $row): bool => ($row['kind'] ?? null) === 'uat_probe');
        $canSendComprehensive = ! filled($quotation->provider_broker_reference)
            && ! in_array($openGiPreview['transfer_state'] ?? null, ['pending', 'unknown', 'confirmed'], true);
        $previewCurrent = is_array($uatPreview) && ($uatPreview['mapping_revision'] ?? null) === \App\Integrations\OpenGi\OpenGiExpandedMapping::MAPPING_REVISION;
        $catalogueLabels = [
            'implemented_verified' => 'Implemented and verified',
            'implemented_awaiting_uat' => 'Prepared for the comprehensive transfer',
            'awaiting_enumeration' => 'Awaiting an enumeration mapping',
            'awaiting_field_definition' => 'Awaiting an exact Open GI field definition',
            'not_captured' => 'Information not captured',
            'not_returned_by_nvt' => 'Information not returned by NVT',
            'unsupported_or_readonly' => 'Rejected or confirmed unsupported',
        ];
    @endphp
    <section @if (! empty($openGiUatAnchor)) id="open-gi-comprehensive" @endif class="open-gi-comprehensive">
        <h3>Send to Open GI</h3>
        <p>Uses the same Open GI endpoint, credentials and branch as the standard transfer. It creates a prospect only. It does not issue a policy, bind cover, take payment, or submit EDI. It includes the verified fields and every prepared PC, CF, NEGX and EC value that has a saved answer and a resolved code, including the selected insurer and quotation. Preview does not send a request.</p>
        @if (filled($quotation->provider_broker_reference))
            <p>This quotation already has Open GI prospect {{ $quotation->provider_broker_reference }}. Preview still works. A second transfer is refused, so that prospect is not changed.</p>
        @elseif (in_array($openGiPreview['transfer_state'] ?? null, ['pending', 'unknown'], true))
            <p>The last transfer outcome is uncertain. Reconcile the Open GI response before another attempt. Nothing further will be sent until that is resolved.</p>
        @endif
        @if ($errors->has('open_gi_uat'))
            <p role="alert">{{ $errors->first('open_gi_uat') }}</p>
        @elseif (is_array($latestComprehensive) && in_array($latestComprehensive['state'] ?? null, ['failed', 'unknown'], true))
            <p role="alert">{{ $latestComprehensive['message'] }}</p>
        @endif
        @foreach ($openGiPreview['field_checks'] ?? [] as $check)
            @if ($check->api_state === 'rejected')
                <p>{{ $check->frame }}/{{ $check->field }} submitted as {{ $check->submitted_value }}. {{ $check->note }}</p>
            @endif
        @endforeach
        <form method="post" action="{{ route('quotations.open-gi-uat-preview', $quotation) }}" data-open-gi-uat>
            @csrf
            <input type="hidden" name="comprehensive" value="1">
            @foreach (['CF/body' => 'CF/body vehicle body', 'NEGX/insurer' => 'NEGX/insurer selected insurer'] as $path => $label)
                <label><input type="checkbox" name="exclude[]" value="{{ $path }}"> Omit {{ $label }} from this preview</label>
            @endforeach
            <button class="btn btn-primary" type="submit">Preview Open GI transfer</button>
        </form>
        @if (is_array($uatPreview))
            @if (! $previewCurrent)
                <p role="alert">The comprehensive mappings have changed since this preview. Generate a new preview before sending. Nothing will be sent from this preview.</p>
            @endif
            <p>{{ $uatPreview['note'] ?? '' }}</p>
            @php
                $diagnostics = array_values(array_filter(
                    $openGiPreview['expansion']['rows'],
                    fn (array $field): bool => ($field['mapping_status'] ?? '') !== '',
                ));
            @endphp
            @if ($diagnostics !== [])
                <h4>Enumeration diagnostics</h4>
                <div class="table-wrap"><table>
                    <thead><tr><th>Field</th><th>Original value</th><th>Open GI value table</th><th>Matched description</th><th>Submitted code</th><th>Mapping source</th><th>Mapping status</th></tr></thead>
                    <tbody>
                    @foreach ($diagnostics as $field)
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
                @foreach ($diagnostics as $field)
                    @if (($field['options'] ?? []) !== [])
                        <details>
                            <summary>Stored {{ $field['table'] }} options for {{ $field['frame'] }}/{{ $field['field'] }}</summary>
                            <ul>
                            @foreach ($field['options'] as $option)
                                <li>{{ $option['code'] }} — {{ $option['description'] }}</li>
                            @endforeach
                            </ul>
                        </details>
                    @endif
                @endforeach
            @endif
            @if (($uatPreview['submitted'] ?? []) !== [])
                <div class="table-wrap"><table>
                    <thead><tr><th>Open GI field</th><th>Saved value</th><th>Submitted value</th><th>Enumeration</th></tr></thead>
                    <tbody>
                    @foreach ($uatPreview['submitted'] as $field)
                        <tr>
                            <td>{{ $field['path'] }}</td>
                            <td>{{ $field['saved'] }}</td>
                            <td>{{ $field['value'] }}</td>
                            <td>{{ $field['list'] !== '' ? $field['list'] : 'None' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
            <pre class="evidence">{{ $uatPreview['xml'] ?? '' }}</pre>
            @php
                $submittedPaths = collect($uatPreview['submitted'] ?? [])->pluck('path')->all();
            @endphp
            <details>
                <summary>Fields omitted from this preview</summary>
                <div class="table-wrap"><table>
                    <thead><tr><th>Field</th><th>Status</th><th>Why it was omitted</th></tr></thead>
                    <tbody>
                    @foreach ($openGiPreview['expansion']['rows'] as $field)
                        @if (! in_array($field['frame'].'/'.$field['field'], $submittedPaths, true))
                            <tr>
                                <td>{{ $field['frame'] }}/{{ $field['field'] }}</td>
                                <td>{{ $catalogueLabels[$field['bucket']] ?? $field['bucket'] }}</td>
                                <td>{{ $field['note'] }}</td>
                            </tr>
                        @endif
                    @endforeach
                    </tbody>
                </table></div>
            </details>
            @if ($canSendComprehensive && $previewCurrent)
                <form method="post" action="{{ route('quotations.open-gi-uat-transfer', $quotation) }}" data-open-gi-uat>
                    @csrf
                    <input type="hidden" name="comprehensive" value="1">
                    <input type="hidden" name="preview_id" value="{{ $uatPreview['preview_id'] ?? '' }}">
                    <label><input type="checkbox" name="confirmed" value="1"> I have checked this preview and want to send it</label>
                    <button class="btn btn-primary" type="submit">Send to Open GI</button>
                </form>
            @endif
        @endif
    </section>
@endif

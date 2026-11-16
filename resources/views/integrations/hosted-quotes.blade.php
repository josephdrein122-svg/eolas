@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>Hosted eQuotes</h1>
            <p>Open GI quotation service for {{ $brand?->name ?? 'this broker' }}. Open Interchange and create-brooms are separate and are not used here.</p>
        </div>
    </header>
    @if (session('status'))
        <div class="banner">{{ session('status') }}</div>
    @endif
    <section class="card card-pad">
        <h2>Configuration</h2>
        <dl class="answer-list">
            <div><dt>Environment</dt><dd>{{ $environment }}</dd></div>
            <div><dt>RequestorID</dt><dd>{{ $requestorConfigured ? 'Configured on the server' : 'Not configured' }}</dd></div>
            <div><dt>BrokerReference</dt><dd>{{ $brokerReferenceConfigured ? 'Configured on the server' : 'Not configured' }}</dd></div>
            <div><dt>External calls</dt><dd>{{ $externalCalls ? 'Authorised' : 'Not authorised' }}</dd></div>
            <div><dt>Home rating</dt><dd>Off</dd></div>
        </dl>
        <h2>Outstanding</h2>
        @foreach ($blockers as $blocker)
            <p>{{ $blocker }}</p>
        @endforeach
        <h2>Home schema still required</h2>
        @foreach ($schemaGaps as $gap)
            <p>{{ $gap }}</p>
        @endforeach
        @if (auth()->user()->hasPermission('integrations.manage'))
            <form method="post" action="{{ route('integrations.hosted-quotes.refresh') }}">
                @csrf
                <button class="btn btn-primary" type="submit">Refresh from recorded fixtures</button>
            </form>
            <form method="post" action="{{ route('integrations.hosted-quotes.motor-list-names') }}">
                @csrf
                <button class="btn" type="submit">Authorised Motor list-name test</button>
            </form>
            @if ($listPreview)
                <h2>First lookup preview</h2>
                <p class="hint">This is the confirmed getList document for UQR08. It has not been sent. BrokerReference, StyleID and Country are not in the list-name sample, so they are not included.</p>
                <dl class="answer-list">
                    <div><dt>SOAP operation</dt><dd>{{ $listPreview['operation'] }}</dd></div>
                    <div><dt>SOAP parameter</dt><dd>{{ $listPreview['parameter'] }}</dd></div>
                    <div><dt>Environment</dt><dd>{{ $listPreview['environment'] }}</dd></div>
                    <div><dt>Endpoint</dt><dd>{{ $listPreview['endpoint'] !== '' ? $listPreview['endpoint'] : 'Not configured' }}</dd></div>
                    <div><dt>Product</dt><dd>{{ $listPreview['product'] }}</dd></div>
                    <div><dt>List name</dt><dd>{{ $listPreview['list_name'] }}</dd></div>
                    <div><dt>RequestorID</dt><dd>{{ $listPreview['requestor_configured'] ? ($sharedAccount ? 'Configured on the shared account' : 'Configured for this brokerage') : 'Not configured' }}. The value is not shown.</dd></div>
                    <div><dt>Enumeration retrieval</dt><dd>{{ $listPreview['enumeration_authorised'] ? 'Authorised' : 'Not authorised' }}</dd></div>
                    <div><dt>External calls</dt><dd>{{ $listPreview['external_calls_authorised'] ? 'Authorised' : 'Not authorised' }}</dd></div>
                </dl>
                <pre>{{ $listPreview['request_document'] }}</pre>
            @endif
            <form method="post" action="{{ route('integrations.hosted-quotes.motor-enumerations') }}">
                @csrf
                <div class="field">
                    <label for="motor-list-name">One Motor list</label>
                    <select id="motor-list-name" name="list_name" required>
                        @foreach ($motorLists as $list)
                            <option value="{{ $list['vt_name'] }}" @selected($list['vt_name'] === 'UQR08')>{{ $list['vt_name'] }} — {{ $list['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="btn" type="submit">Retrieve this list</button>
            </form>
            <p class="hint">One authorised UAT retrieval uses getList by list name. The request document is RequestorID, Product and ListName. Product is Motor. This action does not rate a quotation, and it does not submit to NVT.</p>
            <ul class="hint">
                <li>HOSTED_QUOTES_ENUMERATION_RETRIEVAL is {{ $enumerationRetrieval ? 'on' : 'off' }}. It is the line of that name in the server environment, read by config/integrations.php. The default is off.</li>
                <li>HOSTED_QUOTES_EXTERNAL_CALLS is {{ $externalCalls ? 'on' : 'off' }}. It is the line of that name in the server environment, also read by config/integrations.php.</li>
                <li>{{ $requestorSetting ?? 'RequestorID' }} is {{ $requestorConfigured ? ($sharedAccount ? 'configured on the shared Riviera group account' : 'configured for this brokerage') : 'not configured' }}. The value is not shown.</li>
            </ul>
            <p class="hint">Both switches and this broker’s RequestorID have to be ready, and then this button has to be used, before one list is requested. The other lists are not requested with it. This page does not send a request while both switches are off. The automated tests force both switches off.</p>
        @endif
    </section>
    <section class="card" style="margin-top:16px">
        <div class="card-pad">
            <h2>Prepared Motor list retrievals</h2>
            <p class="hint">Each row can later be granted as one single-use UAT getList for this broker, Motor, and that exact list. Nothing in this table is requested from this page.</p>
        </div>
        <div class="table-wrap"><table>
            <thead><tr><th>List</th><th>Description</th><th>Genuine values</th><th>Last successful refresh</th><th>Status</th><th>Open GI error</th><th>Refresh</th></tr></thead>
            <tbody>
            @forelse ($retrievalQueue as $list)
                <tr>
                    <td>{{ $list['vt_name'] }}</td>
                    <td>{{ $list['label'] }}</td>
                    <td>{{ $list['count'] }}</td>
                    <td>{{ $list['refreshed_at'] ?? '—' }}</td>
                    <td>{{ $list['status'] }}</td>
                    <td>{{ $list['error'] ?? '—' }}</td>
                    <td>
                        @if ($canManage)
                            <form method="post" action="{{ route('integrations.hosted-quotes.motor-enumerations') }}">
                                @csrf
                                <input type="hidden" name="list_name" value="{{ $list['vt_name'] }}">
                                <button class="btn" type="submit">Refresh {{ $list['vt_name'] }}</button>
                            </form>
                        @else
                            —
                        @endif
                    </td>
                </tr>
                @if ($list['retrieved'] && $list['values'] !== [])
                    <tr>
                        <td colspan="7">
                            <details>
                                <summary>View all {{ $list['count'] }} genuine {{ $list['vt_name'] }} values</summary>
                                <table>
                                    <thead><tr><th>ABI code</th><th>ABI description</th><th>VT</th><th>VT code</th><th>VT description</th></tr></thead>
                                    <tbody>
                                    @foreach ($list['values'] as $value)
                                        <tr>
                                            <td>{{ $value['abi_code'] !== '' ? $value['abi_code'] : '—' }}</td>
                                            <td>{{ $value['abi_description'] !== '' ? $value['abi_description'] : '—' }}</td>
                                            <td>{{ $value['vt'] }}</td>
                                            <td>{{ $value['vt_code'] }}</td>
                                            <td>{{ $value['vt_description'] }}</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </details>
                        </td>
                    </tr>
                @endif
            @empty
                <tr><td colspan="7">No broker is selected.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @if ($pendingPreviews !== [])
            <div class="card-pad">
                <h2>Six prepared requests</h2>
                <p class="hint">Each document is the getList for this broker, UAT, Motor and that exact list. The retrieval table above shows whether it has been retrieved. A refresh button does not send a request while retrieval is unauthorised.</p>
                @foreach ($pendingPreviews as $preview)
                    @php($retrieved = (bool) (collect($retrievalQueue)->firstWhere('vt_name', $preview['list_name'])['retrieved'] ?? false))
                    <details>
                        <summary>{{ $preview['list_name'] }} getList — {{ $retrieved ? 'retrieved' : 'not sent' }}</summary>
                        <dl class="answer-list">
                            <div><dt>Operation</dt><dd>{{ $preview['operation'] }}</dd></div>
                            <div><dt>Product</dt><dd>{{ $preview['product'] }}</dd></div>
                            <div><dt>Environment</dt><dd>{{ $preview['environment'] }}</dd></div>
                            <div><dt>Sent</dt><dd>{{ $retrieved ? 'Retrieved' : 'Not sent' }}</dd></div>
                        </dl>
                        <pre>{{ $preview['request_document'] }}</pre>
                    </details>
                @endforeach
            </div>
        @endif
    </section>
    @if ($motorReadiness)
        <section class="card card-pad" style="margin-top:16px">
            <h2>Motor rating readiness for {{ $brand?->name ?? 'this broker' }}</h2>
            <p><strong>{{ $motorReadiness['offline'] }}</strong></p>
            <p><strong>{{ $motorReadiness['uat'] }}</strong></p>
            <dl class="answer-list">
                @foreach ($motorReadiness['items'] as $item)
                    <div>
                        <dt>{{ $item['label'] }}</dt>
                        <dd>{{ $item['state'] }}. {{ $item['detail'] }}</dd>
                    </div>
                @endforeach
            </dl>
            <h2>Verified mappings</h2>
            <ul class="hint">
                @foreach ($motorReadiness['verified'] as $mapping)
                    <li>{{ $mapping }}</li>
                @endforeach
            </ul>
            <h2>Unverified mappings</h2>
            <ul class="hint">
                @foreach ($motorReadiness['unverified'] as $mapping)
                    <li>{{ $mapping }}</li>
                @endforeach
            </ul>
            <h2>Local answer review</h2>
            <p class="hint">A proposed row is not applied to an existing quotation. A new Riviera quotation uses the retrieved Open GI options when that field list is stored. An older local answer stays until someone confirms a listed value.</p>
            @if ($motorReadiness['answer_review'] === [])
                <p class="hint">This product has no local choices to review.</p>
            @else
                <div class="table-wrap"><table>
                    <thead><tr><th>Question</th><th>Eòlas answer</th><th>Open GI description</th><th>ABI code</th><th>Equivalent</th><th>Verified</th><th>Confirmation</th></tr></thead>
                    <tbody>
                    @foreach ($motorReadiness['answer_review'] as $review)
                        <tr>
                            <td>{{ $review['question'] }}</td>
                            <td>{{ $review['eolas'] }}</td>
                            <td>{{ $review['open_gi'] !== '' ? $review['open_gi'] : 'No unique stored description' }}</td>
                            <td>{{ $review['abi_code'] !== '' ? $review['abi_code'] : '—' }}</td>
                            <td>{{ $review['equivalent'] }}</td>
                            <td>{{ $review['verified'] }}</td>
                            <td>{{ $review['confirmation'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
            @if ($motorReadiness['make_lookup'])
                <h2>UQR26 make lookup</h2>
                <p class="hint">{{ ($motorReadiness['make_lookup']['retrieved'] ?? false) ? 'Vehicle/Make names list UQR26 and has no ABI list. The list-name getList has been retrieved. This preview is not sent again from this page.' : 'Vehicle/Make names list UQR26 and has no ABI list. This is a list-name getList. It has not been sent.' }}</p>
                <pre>{{ $motorReadiness['make_lookup']['request'] }}</pre>
            @endif
            <h2>Fictional risk preview</h2>
            <p class="hint">This Private Car risk is for offline validation. It uses a stored ABI code only when that code belongs to the same field path. It is not a customer quotation, and it is not sent.</p>
            @if ($motorReadiness['fictional_missing'] !== [])
                <p class="hint">The fictional risk leaves these rating questions unanswered, so it is not a complete quotation: {{ implode(' ', $motorReadiness['fictional_missing']) }}</p>
            @endif
            <pre>{{ $motorReadiness['fictional_xml'] }}</pre>
            <h2>Redacted request preview</h2>
            <p class="hint">{{ $motorReadiness['request_complete'] ? 'Quote Id 99 is the value used by the guide sample and a historical UAT request. SelectList is omitted in this preview. This page does not send it. Diagnostic Get Quote is available to an authorised UAT administrator on a complete quotation, and it is not a production fallback. A returned panel is not an All Sport policy quotation.' : 'BrokerReference is not configured, so this request is not valid for getQuote. It has not been sent.' }}</p>
            @if (! empty($motorReadiness['default_panel']['prepared']))
                <p class="hint">{{ $motorReadiness['default_panel']['attribution'] }}</p>
            @endif
            <pre>{{ $motorReadiness['request_preview'] }}</pre>
            <h2>Prepared getSchemes request</h2>
            <p class="hint">Guide v29 section 6.7. The request contains RequestorID, Product and Country. It does not contain BrokerReference or a quotation reference.</p>
            @if ($motorReadiness['provider_schemes'] === [])
                <p class="hint">No genuine Motor schemes are stored for this broker.</p>
            @else
                <p class="hint">These scheme codes and descriptions were returned for this broker. None has been selected for a quotation.</p>
                <ul class="hint">
                    @foreach ($motorReadiness['provider_schemes'] as $scheme)
                        <li>{{ $scheme['vt'] }} · {{ $scheme['code'] }} · {{ $scheme['description'] }}</li>
                    @endforeach
                </ul>
            @endif
            <pre>{{ $motorReadiness['schemes_preview'] }}</pre>
            @if ($motorReadiness['abi_requests'] !== [])
                <h2>Prepared ABI field lookups</h2>
                <p class="hint">Each request is a field-path getList for Riviera Motor. None of these requests has been sent. Approve the paths before a lookup is made.</p>
                @foreach ($motorReadiness['abi_requests'] as $abiRequest)
                    <p><strong>{{ $abiRequest['question'] }}</strong> · {{ $abiRequest['path'] }} · {{ $abiRequest['vt_name'] }} · ABI {{ $abiRequest['abi_list'] }}</p>
                    <pre>{{ $abiRequest['request'] }}</pre>
                @endforeach
            @endif
        </section>
    @endif
    <section class="card card-pad" style="margin-top:16px">
        <h2>Private Car readiness for {{ $brand?->name ?? 'this broker' }}</h2>
        <p class="hint">Riviera and All Sport use one Hosted eQuotes account. Got 2 Insure does not. A configured RequestorID is not a Private Car rating authorisation.</p>
        <dl class="answer-list">
            @foreach ($motorChecklist as $item)
                <div>
                    <dt>{{ $item['label'] }}</dt>
                    <dd>{{ $item['confirmed'] ? 'Confirmed' : 'Not confirmed' }}. {{ $item['detail'] }}</dd>
                </div>
            @endforeach
        </dl>
    </section>
    <section class="card" style="margin-top:16px">
        <div class="card-pad"><h2>Motor lists named by the schema</h2><p class="hint">Each request uses getList by the list name below. A fixture with a different name is not treated as the same list.</p></div>
        <div class="table-wrap"><table>
            <thead><tr><th>List</th><th>Question</th><th>Request</th><th>Values</th></tr></thead>
            <tbody>
            @foreach ($motorLists as $list)
                <tr>
                    <td>{{ $list['vt_name'] }}</td>
                    <td>{{ $list['label'] }}</td>
                    <td>getList by name</td>
                    <td>
                        @if ($list['values_stored'])
                            Retrieved
                        @else
                            Not retrieved
                            @if ($list['fixture_stored'])
                                · fixture {{ $list['fixture_name'] }} is stored separately
                            @endif
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </section>
    <section class="card" style="margin-top:16px">
        <div class="card-pad"><h2>Private Car field mapping</h2><p class="hint">A schema-valid document is not a rating authorisation. An ABI field is written only when the stored selection has an ABI code. An Open GI short code is written as element text. An answered disclosure without that representation blocks getQuote.</p></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Question</th><th>Stored value</th><th>XML path</th><th>Format</th><th>List</th><th>Shown when</th><th>Status</th></tr></thead>
            <tbody>
            @foreach ($motorFields as $field)
                <tr>
                    <td>{{ $field['question'] }}</td>
                    <td>{{ $field['stored'] }}</td>
                    <td>{{ $field['path'] }}</td>
                    <td>{{ $field['format'] }}</td>
                    <td>{{ $field['list'] }}</td>
                    <td>{{ $field['when'] }}</td>
                    <td>{{ $field['status'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </section>
    <section class="card" style="margin-top:16px">
        <div class="table-wrap"><table>
            <thead><tr><th>Product</th><th>List</th><th>Field</th><th>Status</th><th>Stored</th><th>Values</th></tr></thead>
            <tbody>
            @forelse ($lists as $list)
                <tr>
                    <td>{{ $list->ogi_product }}</td>
                    <td>{{ $list->list_name }}</td>
                    <td>{{ $list->field_path !== '' ? $list->field_path : '—' }}</td>
                    <td>{{ $list->fetch_status }}{{ $list->stale() ? ' · older than 24 hours' : '' }}</td>
                    <td>{{ $list->last_success_at?->format('Y-m-d H:i') ?? '—' }}</td>
                    <td>{{ $list->values->count() }}</td>
                </tr>
            @empty
                <tr><td colspan="6">No lists are stored.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
    <section class="card" style="margin-top:16px">
        <div class="card-pad">
            <h2>Stored list values</h2>
            <p class="hint">These are the codes stored for this broker. A row marked provider is a genuine retrieval. A fixture row is not a genuine provider retrieval and is not offered in the quotation. A retrieved row keeps the ABI code, ABI description, VT value and VT code, including leading zeros and the returned list-name case. Saving a list does not change answers already stored on a quotation.</p>
        </div>
        <div class="table-wrap"><table>
            <thead><tr><th>List</th><th>Source</th><th>ABI code</th><th>ABI description</th><th>VT</th><th>VT code</th><th>VT description</th></tr></thead>
            <tbody>
            @forelse ($lists as $list)
                @foreach ($list->values as $value)
                    <tr>
                        <td>{{ $list->list_name }}</td>
                        <td>{{ $list->source }}</td>
                        <td>{{ $value->abi_code }}</td>
                        <td>{{ $value->abi_description }}</td>
                        <td>{{ $value->vt }}</td>
                        <td>{{ $value->vt_code }}</td>
                        <td>{{ $value->vt_description }}</td>
                    </tr>
                @endforeach
            @empty
                <tr><td colspan="7">No list values are stored for this broker.</td></tr>
            @endforelse
            @if ($lists->isNotEmpty() && $lists->sum(fn ($list) => $list->values->count()) === 0)
                <tr><td colspan="7">No list values are stored for this broker.</td></tr>
            @endif
            </tbody>
        </table></div>
    </section>
    <section class="card card-pad" style="margin-top:16px">
        <p class="hint">The stored Motor names are the 13 names supplied with the fixture. The live response contained 46 names, so this is not the complete list.</p>
        <h2>Genuine Motor schemes</h2>
        @forelse ($providerSchemes as $scheme)
            <p>{{ $scheme->ogi_product }} · {{ $scheme->vt }} · {{ $scheme->scheme_reference }} · {{ $scheme->description }}</p>
        @empty
            <p>No genuine Motor schemes are stored for this broker.</p>
        @endforelse
        <h2>Schemes from the recorded sample</h2>
        @forelse ($schemes as $scheme)
            <p>{{ $scheme->ogi_product }} · {{ $scheme->scheme_reference }} · {{ $scheme->description }} · {{ $scheme->status }}</p>
        @empty
            <p>No recorded sample schemes are stored for this broker.</p>
        @endforelse
    </section>
@endsection

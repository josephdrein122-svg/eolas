@extends('layouts.app')
@section('content')
    <header class="page-header quote-head">
        <div class="quote-head-row">
            <h1>{{ $quotation->reference }} — {{ $quotation->customer?->display_name ?? 'Customer not recorded' }} <x-info-tip>Saving keeps the answers on this quotation. A stored total is not an insurer price until a quotation is confirmed.</x-info-tip></h1>
            @include('quotations.partials.ionad-code-button')
        </div>
        <p>{{ $completeness['filled'] }} of {{ $completeness['total'] }} required details</p>
        <div class="quote-progress" role="img" aria-label="{{ $completeness['filled'] }} of {{ $completeness['total'] }} required details"><span style="width: {{ $completeness['total'] > 0 ? (int) round(($completeness['filled'] / $completeness['total']) * 100) : 0 }}%"></span></div>
    </header>
    @if (session('status'))
        <div class="banner" role="status">{{ session('status') }}</div>
    @endif
    @include('sales-coach.panel')
    @if ($assessment['sample'])
        <p class="hint">Do not send this quotation to an underwriter.</p>
    @endif
    <nav class="tabs quote-sections" aria-label="Private Car sections">
        @foreach ($sections as $key => $label)
            <a href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => $key]) }}" @class(['active' => $section === $key])>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($section === 'vehicle' && auth()->user()->hasPermission('quotes.create'))
        <form class="card card-pad" method="post" action="{{ route('quotations.private-car.update', $quotation) }}">
            @csrf
            @method('PUT')
            <h2>Vehicle, driver and cover</h2>
            <p>{{ $completeness['filled'] }} of {{ $completeness['total'] }} details recorded. Taxi questions and the NVT Taxi mapping are not used here.</p>
            <div class="form-grid">
                @foreach ($fields as $field)
                    <div class="field" @if (! empty($field['show_when'])) data-show-when-field="risk[{{ $field['show_when']['field'] }}]" data-show-when-value="{{ $field['show_when']['value'] }}" @endif>
                        <label for="risk_{{ $field['name'] }}">{{ $field['label'] }}</label>
                        @if ($field['type'] === 'select')
                            <select id="risk_{{ $field['name'] }}" name="risk[{{ $field['name'] }}]" @if (! empty($field['searchable'])) data-searchable @endif>
                                <option value="">Not recorded</option>
                                @foreach ($field['options'] as $value => $option)
                                    <option value="{{ $value }}" @selected(old('risk.'.$field['name'], $profile->values[$field['name']] ?? '') === $value)>{{ $option }}</option>
                                @endforeach
                            </select>
                            @include('quotations.partials.unmatched-list-answer', ['field' => $field, 'saved' => old('risk.'.$field['name'], $profile->values[$field['name']] ?? '')])
                        @elseif ($field['type'] === 'textarea')
                            <textarea id="risk_{{ $field['name'] }}" name="risk[{{ $field['name'] }}]" rows="3">{{ old('risk.'.$field['name'], $profile->values[$field['name']] ?? '') }}</textarea>
                        @else
                            <input id="risk_{{ $field['name'] }}" name="risk[{{ $field['name'] }}]" type="{{ $field['type'] === 'number' ? 'number' : ($field['type'] === 'date' ? 'date' : 'text') }}" value="{{ old('risk.'.$field['name'], $profile->values[$field['name']] ?? '') }}">
                        @endif
                    </div>
                @endforeach
            </div>
            @include('quotations.partials.additional-drivers')
            @if ($errors->any())
                <div class="banner">{{ $errors->first() }}</div>
            @endif
            <button class="btn btn-primary" type="submit" name="intent" value="save">Save risk</button>
            <button class="btn btn-secondary" type="submit" name="intent" value="version">Save as a new quote version</button>
            <p>A new version keeps the earlier answers and any underwriter replies. No insurer is contacted.</p>
        </form>
    @elseif ($section === 'vehicle')
        <section class="card card-pad">
            <h2>Vehicle, driver and cover</h2>
            <p>You can read this risk. Changing it needs permission to create quotations.</p>
        </section>
    @elseif ($section === 'market' && ! empty($market))
        @include('quotations.partials.private-car-market')
    @elseif ($section === 'requote')
        @include('quotations.partials.private-car-comparison')
        @if (auth()->user()->hasPermission('quotes.create'))
            <form class="card card-pad" method="post" action="{{ route('quotations.private-car.update', $quotation) }}">
                @csrf
                @method('PUT')
                <h2>Correct this quotation</h2>
                <p>Saving here creates the next version. The original answers stay on the earlier version. No insurer is contacted.</p>
                <div class="form-grid">
                    @foreach ($fields as $field)
                        <div class="field">
                            <label for="revise_{{ $field['name'] }}">{{ $field['label'] }}</label>
                            @if ($field['type'] === 'select')
                                <select id="revise_{{ $field['name'] }}" name="risk[{{ $field['name'] }}]" @if (! empty($field['searchable'])) data-searchable @endif>
                                    <option value="">Not recorded</option>
                                    @foreach ($field['options'] as $value => $option)
                                        <option value="{{ $value }}" @selected(old('risk.'.$field['name'], $profile->values[$field['name']] ?? '') === $value)>{{ $option }}</option>
                                    @endforeach
                                </select>
                                @include('quotations.partials.unmatched-list-answer', ['field' => $field, 'saved' => old('risk.'.$field['name'], $profile->values[$field['name']] ?? '')])
                            @elseif ($field['type'] === 'textarea')
                                <textarea id="revise_{{ $field['name'] }}" name="risk[{{ $field['name'] }}]" rows="3">{{ old('risk.'.$field['name'], $profile->values[$field['name']] ?? '') }}</textarea>
                            @else
                                <input id="revise_{{ $field['name'] }}" name="risk[{{ $field['name'] }}]" type="{{ $field['type'] === 'number' ? 'number' : ($field['type'] === 'date' ? 'date' : 'text') }}" value="{{ old('risk.'.$field['name'], $profile->values[$field['name']] ?? '') }}">
                            @endif
                        </div>
                    @endforeach
                </div>
                @if ($errors->any())
                    <div class="banner">{{ $errors->first() }}</div>
                @endif
                <button class="btn btn-primary" type="submit" name="intent" value="version">Save as a new quote version</button>
            </form>
        @else
            <section class="card card-pad"><p>You can read this comparison. Creating a new version needs permission to create quotations.</p></section>
        @endif
    @elseif ($section === 'history')
        @if (session('continuation_url'))
            <div class="banner" role="status">The customer continuation link is shown once. The previous link no longer opens the quotation. <a href="{{ session('continuation_url') }}">Open the customer's quotation</a></div>
        @endif
        <section class="card">
            <div class="card-pad ops-card-head"><h2>Quotation history</h2></div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Version</th><th>Status</th><th>Stored total</th><th>Recorded</th></tr></thead>
                    <tbody>
                    @forelse ($versions as $version)
                        <tr>
                            <td>{{ $version->version_number }}</td>
                            <td>{{ $version->status->label() }}</td>
                            <td>{{ money($version->total) }}</td>
                            <td>{{ uk_datetime($version->created_at) }}</td>
                        </tr>
                    @empty
                        <tr><td class="empty" colspan="4">No version is stored.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        @include('quotations.partials.private-car-comparison')
    @elseif ($section === 'comparison')
        <section class="card card-pad">
            <h2>Market comparison</h2>
            <p>No comparison website is connected. Eòlas does not submit customer details to Compare the Market, Go.Compare, or any other site. A manually recorded indication can be added in a later phase and will stay separate from an underwriter offer.</p>
        </section>
    @elseif ($section === 'intelligence')
        @if (! empty($sourcing))
            @include('quotations.partials.ask-eolas-analysis', ['insightInline' => true])
        @endif
        <section class="card card-pad">
            <h2><x-icon name="chart" /> Stored submission evidence</h2>
            <p>{{ $evidence['note'] }} No mailbox has been read and no underwriter is ranked.</p>
            @if ($evidence['responses'] === 0)
                <p>No underwriter response is stored, so there is nothing to analyse.</p>
            @else
                <p>{{ $evidence['responses'] }} stored response{{ $evidence['responses'] === 1 ? '' : 's' }}.</p>
                @foreach ($evidence['rows'] as $row)
                    <p>{{ $row['organisation'] }}: {{ $row['submitted'] }} submitted, {{ $row['quoted'] }} quoted, {{ $row['declined'] }} declined, {{ $row['referred'] }} referred, {{ $row['accepted'] }} accepted.</p>
                    @if ($row['average_premium'])
                        <p>Quoted premiums for {{ $row['organisation'] }}: minimum {{ money($row['minimum_premium']) }}, median {{ money($row['median_premium']) }}, average {{ money($row['average_premium']) }}, maximum {{ money($row['maximum_premium']) }}.</p>
                    @endif
                @endforeach
            @endif
        </section>
        <section class="card card-pad">
            <h2>Verified historical evidence</h2>
            <p>{{ $historicalIntelligence['message'] }}</p>
            @foreach ($historicalIntelligence['rows'] as $row)
                <p>{{ $row['insurer'] }} · {{ $row['underwriter'] }}: {{ $row['quotations_returned'] }} quotations returned, average {{ money($row['average_premium']) }}, lowest {{ money($row['lowest_premium']) }}, highest {{ money($row['highest_premium']) }}. Sample {{ $row['responses'] }} replies, {{ $row['earliest'] }} to {{ $row['latest'] }}.</p>
                @if ($canReadEmailEvidence)
                    @foreach ($row['evidence'] as $messageId)
                        <p><a href="{{ route('email-intelligence.index', ['section' => 'review', 'message' => $messageId]) }}">Open supporting message</a></p>
                    @endforeach
                @endif
            @endforeach
        </section>
    @elseif ($section === 'submissions')
        @include('quotations.partials.underwriter-submissions')
    @elseif ($section === 'responses')
        @include('quotations.partials.underwriter-responses')
    @elseif ($section === 'recommendation')
        @include('quotations.partials.underwriter-recommendation')
    @elseif ($section === 'documents')
        @include('documents.partials.desk', [
            'intro' => 'Upload, view and manage documents for this quotation.',
            'action' => route('documents.store'),
            'hidden' => ['customer_id' => $quotation->customer_id, 'quotation_id' => $quotation->id],
            'documents' => $quoteFiles ?? collect(),
            'requirements' => ($saleDocuments['requirements'] ?? null) instanceof \Illuminate\Support\Collection ? $saleDocuments['requirements'] : collect(),
            'due' => isset($saleDocuments['due_on']) ? 'Chase '.(isset($saleDocuments['task']) ? uk_date($saleDocuments['task']->due_at) : 'in 3 days').' if anything is still missing. Documents are due '.uk_date($saleDocuments['due_on']).'.' : null,
        ])
        <section class="card card-pad">
            <h2><x-icon name="file" /> Risk presentation</h2>
            @forelse ($submissions as $submission)
                <p>{{ $submission->organisation?->name }} · {{ $submission->status->label() }} · <a href="{{ route('quotations.submissions.export', [$quotation, $submission]) }}">Export draft</a></p>
            @empty
                <p>No risk presentation is attached to this quotation. Prepare a draft on the Submissions tab first.</p>
            @endforelse
        </section>
    @elseif ($section === 'communications')
        <section class="card card-pad">
            <h2><x-icon name="chat" /> Communications</h2>
            <p>Drafts stay on the Submissions tab. Nothing is sent from this workspace, and no mailbox is connected.</p>
        </section>
    @elseif ($section === 'activity')
        <section class="card card-pad">
            <h2>Activity</h2>
            @forelse ($activities as $activity)
                @include('quotations.partials.activity-line', ['activity' => $activity])
            @empty
                <p>No activity is recorded on this quotation yet.</p>
            @endforelse
        </section>
    @else
        @if (! empty($market))
            @include('quotations.partials.private-car-market')
        @endif
        <section class="card card-pad">
            <h2>Risk summary</h2>
            @include('quotations.partials.quotation-facts')
            <p>{{ $completeness['filled'] }} of {{ $completeness['total'] }} details recorded. Additional drivers: {{ count($profile->additionalDrivers) }}.</p>
            <dl class="quote-figures">
                <div><dt>Vehicle</dt><dd>{{ collect([$profile->display('make', $catalogue), $profile->display('model', $catalogue)])->reject(fn (string $part): bool => $part === 'Not recorded')->implode(' ') ?: 'Not recorded' }}</dd></div>
                <div><dt>Registration</dt><dd>{{ $profile->display('registration', $catalogue) }}</dd></div>
                <div><dt>Cover</dt><dd>{{ $profile->display('cover_type', $catalogue) }}</dd></div>
                <div><dt>Occupation</dt><dd>{{ $profile->display('occupation', $catalogue) }}</dd></div>
                @if ($quotation->brand?->code === 'HBR')
                    <div><dt>Sporting profession</dt><dd>{{ $profile->display('sporting_profession', $catalogue) }}</dd></div>
                    <div><dt>Team / club</dt><dd>{{ $profile->display('team_club', $catalogue) }}</dd></div>
                @endif
                <div><dt>Postcode</dt><dd>{{ $profile->display('postcode', $catalogue) }}</dd></div>
                <div><dt>Start date</dt><dd>{{ $profile->display('inception_date', $catalogue) }}</dd></div>
                <div><dt>Stored total</dt><dd>{{ money($quotation->latestVersion?->total) }}</dd></div>
            </dl>
            @if ($enquiry)
                <p>{{ $enquiry['reason'] }}</p>
            @endif
            <div class="form-actions">
                <a class="btn" href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'requote']) }}">Re-quote</a>
                <a class="btn" href="{{ route('quotations.show', ['quotation' => $quotation, 'section' => 'vehicle']) }}">Edit risk</a>
                @if (($workflow ?? '') === 'online' && $quotation->source === 'quote_buy' && auth()->user()->hasPermission('quotes.create') && in_array($quotation->status->value, ['draft', 'referred', 'expired'], true))
                    <form method="post" action="{{ route('quotations.continuation', $quotation) }}">
                        @csrf
                        <button class="btn" type="submit">Issue a customer continuation link</button>
                    </form>
                @endif
                @if (auth()->user()->hasPermission('quotes.create'))
                    <form method="post" action="{{ route('quotations.private-car.enquire', $quotation) }}">
                        @csrf
                        <button class="btn btn-primary" type="submit">Retrieve API prices</button>
                    </form>
                @endif
            </div>
        </section>
    @endif
@endsection

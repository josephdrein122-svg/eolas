@extends('layouts.app')
@section('content')
    @php
        $today = now();
        $returnQuery = array_filter([
            'q' => $filters['q'],
            'state' => $filters['state'] !== 'all' ? $filters['state'] : null,
            'per_page' => request('per_page'),
            'page' => $schemes->currentPage() > 1 ? $schemes->currentPage() : null,
        ], fn (mixed $value): bool => filled($value));
    @endphp
    <div class="doc-desk">
        <header class="page-header">
            <div>
                <h1>Documents</h1>
                <p>Insurer IPIDs, policy wordings and validity dates for <strong>{{ $currentBrand->name }}</strong>. A policy keeps the wording that was in force on the day it was bought.</p>
            </div>
        </header>

        <section class="card" aria-label="Insurer and scheme documents">
            <div class="doc-card-head">
                <div>
                    <h2>Insurer &amp; scheme documents</h2>
                    <p>Open <strong>Manage docs</strong> to add a policy wording, an IPID, and any other files for that insurer. Each insurer can hold more than one document.</p>
                </div>
                <span class="product-chip"><span class="work-dot is-green"></span>{{ $total }} brand {{ $total === 1 ? 'scheme' : 'schemes' }}</span>
            </div>

            <form class="doc-filters" method="get" action="{{ route('documents.index') }}">
                <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="Search insurer or scheme..." aria-label="Search insurer or scheme">
                <select name="state" aria-label="Document state">
                    <option value="all" @selected($filters['state'] === 'all')>All document states</option>
                    <option value="missing" @selected($filters['state'] === 'missing')>IPID / wording missing</option>
                    <option value="attached" @selected($filters['state'] === 'attached')>Has attached documents</option>
                </select>
                <button class="btn" type="submit">Filter</button>
            </form>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Provider</th>
                            <th>Product</th>
                            <th>Insurer</th>
                            <th>Scheme</th>
                            <th>Status</th>
                            <th>Documents</th>
                            <th>Source</th>
                            <th>Manage</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($schemes as $scheme)
                            @php
                                $ipid = $library->ready($scheme->documents, 'ipid', $today);
                                $wording = $library->ready($scheme->documents, 'wording', $today);
                                $extras = $scheme->documents->filter(fn ($document) => $document->status->value === 'active' && ! in_array($document->category, ['ipid', 'wording'], true));
                                $provider = $scheme->provider === 'open_gi' ? 'Open GI' : ($scheme->provider === 'nvt' ? 'NVT' : 'Direct');
                                $status = ucfirst((string) $scheme->discovery_status);
                            @endphp
                            <tr>
                                <td><strong>{{ $provider }}</strong></td>
                                <td>{{ $scheme->product_code }}</td>
                                <td><strong>{{ $scheme->insurer_name ?: 'Not named' }}</strong></td>
                                <td><span class="product-chip">{{ $scheme->scheme_code ?: 'No identifier' }}</span></td>
                                <td><span class="product-chip"><span class="work-dot is-blue"></span>{{ $status }}</span></td>
                                <td>
                                    <div class="doc-badges">
                                        <span class="product-chip"><span class="work-dot {{ $ipid ? 'is-green' : 'is-amber' }}"></span>{{ $ipid ? 'IPID ready' : 'IPID missing' }}</span>
                                        <span class="product-chip"><span class="work-dot {{ $wording ? 'is-green' : 'is-amber' }}"></span>{{ $wording ? 'Policy wording ready' : 'Policy wording missing' }}</span>
                                        @foreach ($extras as $extra)
                                            <span class="product-chip"><span class="work-dot is-blue"></span>{{ $extra->name }}</span>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="doc-source">{{ $scheme->source_label ?: 'Stored quotation response' }}</td>
                                <td>
                                    <div class="doc-actions">
                                        <a class="btn btn-primary product-configure doc-manage" href="{{ route('documents.insurers.show', array_merge(['providerScheme' => $scheme], $returnQuery)) }}" data-tooltip="Manage and edit docs" aria-label="Manage documents for {{ $scheme->insurer_name ?: 'scheme' }}">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="12" y1="18" x2="12" y2="12"/><line x1="9" y1="15" x2="15" y2="15"/></svg>
                                            Manage docs
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8">No schemes match this filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="doc-pager">
                <div>{{ $schemes->total() }} {{ $schemes->total() === 1 ? 'record' : 'records' }} · page {{ $schemes->currentPage() }} of {{ max(1, $schemes->lastPage()) }}</div>
                <div class="doc-pager-btns">
                    <form method="get" action="{{ route('documents.index') }}">
                        @foreach ($returnQuery as $key => $value)
                            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                        @endforeach
                        <label>Rows
                            <select name="per_page" aria-label="Rows per page" onchange="this.form.submit()">
                                @foreach (\App\Support\PageSize::options() as $size)
                                    <option value="{{ $size }}" @selected((int) request('per_page', 10) === $size)>{{ $size }}</option>
                                @endforeach
                            </select>
                        </label>
                    </form>
                    @if ($schemes->onFirstPage())
                        <span class="doc-page is-disabled">Previous</span>
                    @else
                        <a class="doc-page" href="{{ $schemes->previousPageUrl() }}">Previous</a>
                    @endif
                    @foreach ($schemes->getUrlRange(max(1, $schemes->currentPage() - 2), min($schemes->lastPage(), $schemes->currentPage() + 2)) as $page => $url)
                        <a @class(['doc-page', 'is-current' => $page === $schemes->currentPage()]) href="{{ $url }}">{{ $page }}</a>
                    @endforeach
                    @if ($schemes->hasMorePages())
                        <a class="doc-page" href="{{ $schemes->nextPageUrl() }}">Next</a>
                    @else
                        <span class="doc-page is-disabled">Next</span>
                    @endif
                </div>
            </div>
        </section>
    </div>
@endsection

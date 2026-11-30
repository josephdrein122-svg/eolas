@php
    $requirements = $saleDocuments['requirements'];
    $visible = $saleDocuments['visible'];
    $counts = $saleDocuments['counts'];
    $policy = $saleDocuments['policy'];
    $codes = ['licence_front' => 'LF', 'licence_back' => 'LB', 'licence_summary' => 'LS', 'ncb_proof' => 'NCB'];
    $pills = [
        'licence_front' => 'Licence front',
        'licence_back' => 'Licence back',
        'licence_summary' => 'Licence summary',
        'ncb_proof' => 'No claim bonus',
    ];
    $kept = request()->except(['doc', 'state', 'q']);
    $docLink = function (?string $doc = null, ?string $state = null) use ($kept, $saleDocuments): string {
        $query = $kept;
        if ($doc) {
            $query['doc'] = $doc;
        }
        if ($state) {
            $query['state'] = $state;
        }
        if (filled($saleDocuments['search'] ?? null) && $state === null) {
            $query['q'] = $saleDocuments['search'];
        }
        $built = http_build_query($query);

        return request()->url().($built !== '' ? '?'.$built : '');
    };
@endphp
<section class="doc-desk" aria-labelledby="sale-documents-title">
    <header class="doc-desk-head">
        <div>
            <h2 id="sale-documents-title">Documents</h2>
            <p>Upload the driving licence, licence summary and no-claims proof for this All Sport Private Car sale.</p>
        </div>
        <div class="doc-due">
            <strong>Due within 7 days</strong>
            <span>Chase {{ $saleDocuments['task'] ? uk_date($saleDocuments['task']->due_at) : 'in 3 days' }} if anything is still missing. Documents are due {{ uk_date($saleDocuments['due_on']) }}.</span>
        </div>
    </header>
    @if ($saleDocuments['outstanding'] === 0)
        <p class="doc-note" role="status">All requested documents have been received.</p>
    @else
        <p class="doc-note">{{ $saleDocuments['outstanding'] }} {{ $saleDocuments['outstanding'] === 1 ? 'document is' : 'documents are' }} still outstanding.</p>
    @endif
    @can('create', App\Models\Document::class)
        <form class="doc-upload" method="post" action="{{ route('policies.documents.store', $policy) }}" enctype="multipart/form-data">
            @csrf
            <label class="doc-drop">
                <input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" required>
                <span>Drag and drop a file here or choose a file</span>
                <small>PDF, Word, or images (max 20MB)</small>
            </label>
            <div class="doc-fields">
                <label>Document type <abbr title="required">*</abbr>
                    <select name="requirement_id" required>
                        <option value="">Choose a document</option>
                        @foreach ($requirements as $requirement)
                            <option value="{{ $requirement->id }}" @selected(old('requirement_id') === $requirement->id)>{{ $requirement->label }}{{ $requirement->received() ? ' — stored' : '' }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Reference
                    <input name="reference" value="{{ old('reference') }}" maxlength="180" placeholder="Filename or document reference">
                </label>
                <label class="doc-share">Share on customer portal
                    <span><input type="checkbox" name="shared_on_portal" value="1" @checked(old('shared_on_portal'))> Visible on client portal when enabled</span>
                </label>
            </div>
            <button class="btn btn-primary doc-save" type="submit">Save document</button>
        </form>
        @if ($errors->any())
            <p class="doc-error">{{ $errors->first() }}</p>
        @endif
    @endcan
    <div class="doc-pills">
        <a @class(['is-on' => blank($saleDocuments['kind'])]) href="{{ $docLink() }}">All ({{ $counts['all'] }})</a>
        @foreach ($pills as $kind => $label)
            <a @class(['is-on' => $saleDocuments['kind'] === $kind]) href="{{ $docLink($kind) }}">{{ $label }} ({{ $counts[$kind] }})</a>
        @endforeach
    </div>
    <form class="doc-filters" method="get" action="{{ request()->url() }}">
        @foreach ($kept as $name => $value)
            @if (is_string($value) && $name !== 'doc')
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endif
        @endforeach
        @if (filled($saleDocuments['kind']))
            <input type="hidden" name="doc" value="{{ $saleDocuments['kind'] }}">
        @endif
        <input type="search" name="q" value="{{ $saleDocuments['search'] }}" placeholder="Search documents..." aria-label="Search documents">
        <select name="state" aria-label="Status" onchange="this.form.requestSubmit()">
            <option value="">All statuses</option>
            <option value="outstanding" @selected($saleDocuments['state'] === 'outstanding')>Outstanding</option>
            <option value="stored" @selected($saleDocuments['state'] === 'stored')>Stored</option>
        </select>
        <button class="btn" type="submit">Filter</button>
    </form>
    <div class="table-wrap">
        <table class="doc-table">
            <thead>
                <tr>
                    <th>Document</th>
                    <th>Status</th>
                    <th>Filename / reference</th>
                    <th>Uploaded by</th>
                    <th>Date</th>
                    <th>Portal</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($visible as $requirement)
                    <tr>
                        <td>
                            <span class="doc-mark">{{ $codes[$requirement->kind] ?? 'DOC' }}</span>
                            <span>
                                <strong>{{ $requirement->label }}</strong>
                                <small>{{ $requirement->driver_name }}</small>
                            </span>
                        </td>
                        <td>@if ($requirement->received())<span class="doc-status is-stored">Stored</span>@else<span class="doc-status is-due">Outstanding</span>@endif</td>
                        <td>{{ $requirement->document?->reference ?: ($requirement->document?->name ?: '—') }}</td>
                        <td>{{ $requirement->document?->uploader?->name ?: '—' }}</td>
                        <td>{{ $requirement->received_at ? uk_datetime($requirement->received_at) : '—' }}</td>
                        <td>{{ $requirement->document?->shared_on_portal ? 'Yes' : '—' }}</td>
                        <td>
                            @if ($requirement->document)
                                <a href="{{ route('documents.download', $requirement->document) }}">View</a>
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td class="empty" colspan="7">No documents match.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>

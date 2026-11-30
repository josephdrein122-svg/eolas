@php
    use App\Support\CustomerDocumentType;

    $requirements = $requirements ?? collect();
    $documents = $documents ?? collect();
    $linked = $requirements->pluck('document_id')->filter();
    $rows = [];

    foreach ($requirements as $requirement) {
        $rows[] = [
            'kind' => $requirement->kind,
            'title' => $requirement->label,
            'subtitle' => $requirement->driver_name,
            'status' => $requirement->received() ? 'Stored' : 'Outstanding',
            'reference' => $requirement->document?->reference ?: '—',
            'filename' => $requirement->document?->name,
            'uploader' => $requirement->document?->uploader?->name,
            'date' => $requirement->received_at,
            'portal' => (bool) $requirement->document?->shared_on_portal,
            'document' => $requirement->document,
        ];
    }

    foreach ($documents as $document) {
        if ($linked->contains($document->id)) {
            continue;
        }

        $rows[] = [
            'kind' => $document->kind ?: 'other',
            'title' => $document->kind ? CustomerDocumentType::label($document->kind) : $document->name,
            'subtitle' => $document->kind ? $document->name : 'Uploaded file',
            'status' => 'Stored',
            'reference' => $document->reference ?: '—',
            'filename' => $document->name,
            'uploader' => $document->uploader?->name,
            'date' => $document->created_at,
            'portal' => (bool) $document->shared_on_portal,
            'document' => $document,
        ];
    }

    $needle = mb_strtolower(trim((string) request('q', '')));
    $kindFilter = request('doc');
    $stateFilter = request('state');
    $uploaderFilter = request('uploader');
    $visible = collect($rows)->filter(function (array $row) use ($needle, $kindFilter, $stateFilter, $uploaderFilter): bool {
        if (is_string($kindFilter) && $kindFilter !== '' && $row['kind'] !== $kindFilter) {
            return false;
        }

        if ($stateFilter === 'outstanding' && $row['status'] !== 'Outstanding') {
            return false;
        }

        if ($stateFilter === 'stored' && $row['status'] !== 'Stored') {
            return false;
        }

        if (is_string($uploaderFilter) && $uploaderFilter !== '' && $row['uploader'] !== $uploaderFilter) {
            return false;
        }

        if ($needle === '') {
            return true;
        }

        $haystack = mb_strtolower(implode(' ', array_filter([$row['title'], $row['subtitle'], $row['reference'], $row['filename'], $row['uploader']])));

        return str_contains($haystack, $needle);
    })->values();
    $counts = collect($rows)->countBy('kind');
    $uploaders = collect($rows)->pluck('uploader')->filter()->unique()->values();
    $kept = request()->except(['doc', 'state', 'q', 'uploader']);
    $docLink = function (?string $doc = null) use ($kept): string {
        $query = $kept;
        if ($doc) {
            $query['doc'] = $doc;
        }
        $built = http_build_query($query);

        return request()->url().($built !== '' ? '?'.$built : '');
    };
@endphp
<section class="doc-desk" aria-labelledby="document-desk-title">
    <header class="doc-desk-head">
        <div>
            <h2 id="document-desk-title">Documents <x-info-tip>Choose the file and document type, then save it to this record. Sharing is off unless the portal box is ticked.</x-info-tip></h2>
            <p>{{ $intro }}</p>
        </div>
        @if (($due ?? null) !== null)
            <div class="doc-due">
                <strong>Due within 7 days</strong>
                <span>{{ $due }}</span>
            </div>
        @endif
    </header>
    @can('create', App\Models\Document::class)
        <form class="doc-upload" method="post" action="{{ $action }}" enctype="multipart/form-data">
            @csrf
            @foreach ($hidden as $name => $value)
                @if (filled($value))
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endif
            @endforeach
            <input type="hidden" name="shared_on_portal" value="0">
            <label class="doc-drop">
                <span class="doc-cloud" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M7 18h10a4 4 0 0 0 0-8 5 5 0 0 0-9.6-1.5A3.5 3.5 0 0 0 7 18z"/></svg>
                </span>
                <span>Drag and drop a file here or</span>
                <span class="doc-choose">Choose file</span>
                <input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx" required data-doc-file>
                <small data-doc-filename>No file selected</small>
                <small>PDF, Word, Excel, or images (max 20MB)</small>
            </label>
            <div class="doc-fields">
                <label>Document type <abbr title="required">*</abbr>
                    <select name="kind" data-plain required>
                        <option value="">Choose a document</option>
                        @foreach ($requirements as $requirement)
                            <option value="requirement:{{ $requirement->id }}" @selected(old('kind') === 'requirement:'.$requirement->id)>{{ $requirement->label }}{{ $requirement->received() ? ' — stored' : '' }}</option>
                        @endforeach
                        @foreach (CustomerDocumentType::options() as $value => $label)
                            <option value="{{ $value }}" @selected(old('kind') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Reference
                    <input name="reference" value="{{ old('reference') }}" maxlength="180" placeholder="Filename or document reference">
                </label>
                <label class="doc-share">Share on customer portal
                    <span><input type="checkbox" name="shared_on_portal" value="1" @checked(old('shared_on_portal'))> Visible on client portal when enabled</span>
                </label>
                <button class="doc-save" type="submit">Save document</button>
            </div>
        </form>
        @if ($errors->any())
            <p class="doc-error">{{ $errors->first() }}</p>
        @endif
    @endcan
    <nav class="tabs quote-sections quote-sections-compact" aria-label="Document types">
        <a @class(['active' => blank(request('doc'))]) href="{{ $docLink() }}">All ({{ count($rows) }})</a>
        @foreach (CustomerDocumentType::options() as $value => $label)
            <a @class(['active' => request('doc') === $value]) href="{{ $docLink($value) }}">{{ $label }} ({{ $counts[$value] ?? 0 }})</a>
        @endforeach
    </nav>
    <form class="doc-filters" method="get" action="{{ request()->url() }}">
        @foreach ($kept as $name => $value)
            @if (is_scalar($value) && $name !== 'doc')
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endif
        @endforeach
        @if (filled(request('doc')))
            <input type="hidden" name="doc" value="{{ request('doc') }}">
        @endif
        <input type="search" name="q" value="{{ request('q') }}" placeholder="Search documents..." aria-label="Search documents">
        <select name="state" data-plain aria-label="Status" onchange="this.form.requestSubmit()">
            <option value="">All statuses</option>
            <option value="outstanding" @selected(request('state') === 'outstanding')>Outstanding</option>
            <option value="stored" @selected(request('state') === 'stored')>Stored</option>
        </select>
        <select name="uploader" data-plain aria-label="Uploaded by" onchange="this.form.requestSubmit()">
            <option value="">All uploaded by</option>
            @foreach ($uploaders as $name)
                <option value="{{ $name }}" @selected(request('uploader') === $name)>{{ $name }}</option>
            @endforeach
        </select>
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
                @forelse ($visible as $row)
                    <tr>
                        <td>
                            <span class="doc-mark">{{ CustomerDocumentType::code($row['kind']) }}</span>
                            <span>
                                <strong>{{ $row['title'] }}</strong>
                                <small>{{ $row['subtitle'] }}</small>
                            </span>
                        </td>
                        <td><span @class(['doc-status', 'is-stored' => $row['status'] === 'Stored', 'is-due' => $row['status'] !== 'Stored'])>{{ $row['status'] }}</span></td>
                        <td>{{ $row['reference'] !== '—' ? $row['reference'] : ($row['filename'] ?: '—') }}</td>
                        <td>{{ $row['uploader'] ?: '—' }}</td>
                        <td>{{ $row['date'] ? uk_datetime($row['date']) : '—' }}</td>
                        <td><span @class(['doc-portal', 'is-on' => $row['portal']]) aria-label="{{ $row['portal'] ? 'Visible on the customer portal' : 'Not on the customer portal' }}"></span></td>
                        <td>
                            @if ($row['document'])
                                <a href="{{ route('documents.download', $row['document']) }}">Download</a>
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td class="empty" colspan="7">No documents uploaded.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
<script>
    document.querySelectorAll('[data-doc-file]').forEach((input) => {
        input.addEventListener('change', () => {
            const name = input.files?.[0]?.name || 'No file selected';
            input.closest('.doc-drop')?.querySelector('[data-doc-filename]')?.replaceChildren(document.createTextNode(name));
        });
    });
</script>

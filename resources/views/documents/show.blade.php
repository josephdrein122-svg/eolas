@extends('layouts.app')
@php
    $provider = $scheme->provider === 'open_gi' ? 'Open GI' : ($scheme->provider === 'nvt' ? 'NVT' : 'Direct');
    $stored = $scheme->documents->count();
    $hasWording = $scheme->documents->contains(fn ($document): bool => $document->category === 'wording');
    $hasIpid = $scheme->documents->contains(fn ($document): bool => $document->category === 'ipid');
    $suggested = old('category', $hasWording && ! $hasIpid ? 'ipid' : 'wording');
@endphp
@section('content')
    <div class="doc-desk scheme-docs">
        <div class="task-crumb">
            <a class="task-back" href="{{ route('documents.index', $returnQuery) }}">← Documents</a>
            <span>{{ $provider }} · {{ strtoupper((string) $scheme->product_code) }} · {{ $scheme->scheme_code ?: 'No identifier' }}</span>
        </div>
        <header class="page-header">
            <div>
                <h1>{{ $scheme->insurer_name ?: 'Not named' }}</h1>
                <p>Add a policy wording, an IPID, and any other files this insurer needs. A new upload is kept alongside the others. The file used on a policy is the active one whose dates cover the purchase day.</p>
            </div>
            <span class="product-chip"><span class="work-dot is-green"></span>{{ $stored }} {{ $stored === 1 ? 'document' : 'documents' }}</span>
        </header>

        <section class="card" aria-label="Stored insurer documents">
            <div class="doc-card-head">
                <div>
                    <h2>Stored documents</h2>
                    <p>{{ $hasWording ? 'Policy wording stored.' : 'Policy wording still missing.' }} {{ $hasIpid ? 'IPID stored.' : 'IPID still missing.' }}</p>
                </div>
            </div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Document</th>
                            <th>Type</th>
                            <th>Valid from</th>
                            <th>Valid to</th>
                            <th>Status</th>
                            <th>File</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($scheme->documents as $document)
                            <tr>
                                <td>
                                    <strong>{{ $document->name }}</strong>
                                    @if (filled($document->excerpt))
                                        <p class="scheme-excerpt">{{ \Illuminate\Support\Str::limit($document->excerpt, 180) }}</p>
                                    @endif
                                </td>
                                <td>{{ $document->categoryLabel() }}</td>
                                <td>{{ $document->effective_on?->format('d/m/Y') ?: 'No start date' }}</td>
                                <td>{{ $document->effective_until?->format('d/m/Y') ?: 'Still valid' }}</td>
                                <td><span class="product-chip"><span class="work-dot {{ $document->status->value === 'active' ? 'is-green' : 'is-slate' }}"></span>{{ $document->status->label() }}</span></td>
                                <td>{{ $document->original_name ?: 'Stored file' }}</td>
                                <td class="scheme-row-actions">
                                    <a class="doc-secondary" href="{{ route('documents.insurers.download', [$scheme, $document]) }}">Download</a>
                                    @if ($canManage)
                                        <details class="scheme-edit">
                                            <summary>Edit</summary>
                                            <form method="post" action="{{ route('documents.insurers.update', [$scheme, $document]) }}">
                                                @csrf
                                                @method('PUT')
                                                @foreach ($returnQuery as $key => $value)
                                                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                                                @endforeach
                                                <label>Document name<input name="name" value="{{ $document->name }}" required maxlength="180"></label>
                                                <label>Document type
                                                    <select name="category">
                                                        @foreach (App\Models\ProviderSchemeDocument::CATEGORIES as $value => $label)
                                                            <option value="{{ $value }}" @selected($document->category === $value)>{{ $label }}</option>
                                                        @endforeach
                                                    </select>
                                                </label>
                                                <label>Valid from<input type="date" name="effective_on" value="{{ $document->effective_on?->toDateString() }}"></label>
                                                <label>Valid to<input type="date" name="effective_until" value="{{ $document->effective_until?->toDateString() }}"><span>Leave blank while it is still valid.</span></label>
                                                <label>Status
                                                    <select name="status">
                                                        <option value="active" @selected($document->status->value === 'active')>Active</option>
                                                        <option value="inactive" @selected($document->status->value === 'inactive')>Inactive</option>
                                                    </select>
                                                </label>
                                                <button class="btn" type="submit">Save changes</button>
                                            </form>
                                            <form method="post" action="{{ route('documents.insurers.destroy', [$scheme, $document]) }}" onsubmit="return confirm('Remove this document from the insurer library?')">
                                                @csrf
                                                @method('DELETE')
                                                @foreach ($returnQuery as $key => $value)
                                                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                                                @endforeach
                                                <button class="doc-danger" type="submit">Delete</button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7">No documents are stored for this insurer yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        @if ($canManage)
            <section class="card" id="add-document" aria-label="Add a document">
                <div class="doc-card-head">
                    <div>
                        <h2>Add a document</h2>
                        <p>Upload another file for this insurer. A wording and an IPID can both be stored, and you can add more than one of each.</p>
                    </div>
                </div>
                <form class="scheme-upload" method="post" action="{{ route('documents.insurers.store', $scheme) }}" enctype="multipart/form-data">
                    @csrf
                    @foreach ($returnQuery as $key => $value)
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endforeach
                    <label>Document name<input name="name" value="{{ old('name') }}" required maxlength="180" placeholder="{{ $suggested === 'ipid' ? 'Taxi IPID' : 'Taxi policy wording' }}"></label>
                    <label>Type
                        <select name="category">
                            @foreach (App\Models\ProviderSchemeDocument::CATEGORIES as $value => $label)
                                <option value="{{ $value }}" @selected($suggested === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Valid from<input type="date" name="effective_on" value="{{ old('effective_on') }}"></label>
                    <label>Valid to<input type="date" name="effective_until" value="{{ old('effective_until') }}"><span>Leave blank while it is still valid.</span></label>
                    <label>File<input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.txt" required><span>PDF, Word, text, or image, up to 20MB.</span></label>
                    <button class="btn btn-primary product-configure" type="submit">Add document</button>
                </form>
            </section>
        @endif
        <section class="card">
            <h2>Cover statements</h2>
            <p>Extracted sentences stay pending until a reviewer approves them. Unread documents are not described as cover.</p>
            @foreach ($scheme->documents as $document)
                @forelse ($document->coverStatements as $statement)
                    <article>
                        <p>{{ $document->name }} · {{ $statement->feature }} · {{ $statement->verdict }} · {{ $statement->review_status }}</p>
                        <p>{{ $statement->statement }}</p>
                        <p>{{ $statement->source_label }}</p>
                        @if ($canManage && $statement->review_status === 'pending')
                            <form method="post" action="{{ route('documents.cover.review', $statement) }}">
                                @csrf
                                <input type="hidden" name="statement" value="{{ $statement->statement }}">
                                <select name="verdict">
                                    @foreach (['verified', 'conditional', 'not_included', 'not_verified'] as $verdict)
                                        <option value="{{ $verdict }}" @selected($statement->verdict === $verdict)>{{ str_replace('_', ' ', $verdict) }}</option>
                                    @endforeach
                                </select>
                                <button class="btn" name="review_status" value="approved" type="submit">Approve</button>
                                <button class="btn" name="review_status" value="rejected" type="submit">Reject</button>
                            </form>
                        @endif
                    </article>
                @empty
                @endforelse
            @endforeach
        </section>
    </div>
@endsection

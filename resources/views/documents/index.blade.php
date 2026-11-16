@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Documents</h1><p>Files are stored on the private disk and downloaded through an authorised route.</p></div></header>
    @can('create', App\Models\Document::class)
        <form class="card card-pad" method="post" action="{{ route('documents.store') }}" enctype="multipart/form-data">
            @csrf
            <div class="form-grid">
                <div class="field"><label>File</label><input type="file" name="file" required></div>
                <div class="field"><label>Name</label><input name="name"></div>
                <div class="field"><label>Customer</label><select name="customer_id"><option value="">None</option>@foreach ($customers as $customer)<option value="{{ $customer->id }}">{{ $customer->display_name }}</option>@endforeach</select></div>
            </div>
            <button class="btn btn-primary" type="submit">Upload</button>
        </form>
    @endcan
    <section class="card"><div class="table-wrap"><table><tbody>
        @forelse ($documents as $document)
            <tr><td><a href="{{ route('documents.download', $document) }}">{{ $document->name }}</a></td><td>{{ $document->customer?->display_name }}</td><td>{{ number_format($document->size / 1024, 1) }} KB</td></tr>
        @empty
            <tr><td class="empty">No documents.</td></tr>
        @endforelse
    </tbody></table></div>{{ $documents->links() }}</section>
@endsection

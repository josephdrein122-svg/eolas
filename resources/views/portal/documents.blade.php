@extends('layouts.portal')
@section('content')
    <h1>My documents <x-info-tip>These are the documents your adviser has shared with you.</x-info-tip></h1>
    @if ($documents->isEmpty())
        <p class="empty-state">No documents are available for this account yet.</p>
    @else
        <section class="card"><div class="table-wrap"><table>
            <thead><tr><th>Document</th><th></th></tr></thead>
            <tbody>
            @foreach ($documents as $document)
                <tr>
                    <td>{{ $document->name }}</td>
                    <td><a href="{{ route('portal.documents.download', $document) }}">Download</a></td>
                </tr>
            @endforeach
            </tbody>
        </table></div></section>
    @endif
@endsection

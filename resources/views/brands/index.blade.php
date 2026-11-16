@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Brands</h1><p>Each brand belongs to a legal entity. Customer records are not shared automatically.</p></div></header>
    <section class="card"><div class="table-wrap"><table>
        <thead><tr><th>Brand</th><th>Legal entity</th><th>Code</th></tr></thead>
        <tbody>@foreach ($brands as $brand)<tr><td><a href="{{ route('brands.show', $brand) }}">{{ $brand->name }}</a></td><td>{{ $brand->legalEntity->name }}</td><td>{{ $brand->code }}</td></tr>@endforeach</tbody>
    </table></div></section>
@endsection

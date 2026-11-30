@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Reports & MI <x-info-tip>Operational counts for {{ $currentBrand->name }}.</x-info-tip></h1><p>Reports for {{ $currentBrand->name }}.</p></div></header>
    <section class="grid grid-4">
        @foreach ($counts as $label => $count)
            <article class="card card-pad stat"><span>{{ $label }}</span><strong>{{ $count }}</strong></article>
        @endforeach
    </section>
@endsection

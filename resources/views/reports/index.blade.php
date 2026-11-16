@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Reports & MI</h1><p>Operational counts for {{ $currentBrand->name }}. This is not a statutory report.</p></div></header>
    <div class="banner">Counts come from the current database, which contains fictitious demonstration records until live business is loaded.</div>
    <section class="grid grid-4">
        @foreach ($counts as $label => $count)
            <article class="card card-pad stat"><span>{{ $label }}</span><strong>{{ $count }}</strong></article>
        @endforeach
    </section>
@endsection

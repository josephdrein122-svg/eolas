@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>{{ strtoupper($result['provider']) }}</h1></div></header>
    <div class="banner">{{ $result['message'] }}</div>
    <section class="card card-pad">
        <p>Connected: {{ $result['connected'] ? 'yes' : 'no' }}</p>
        <p>Live call made: {{ $result['live_call_made'] ? 'yes' : 'no' }}</p>
        <pre>{{ json_encode($result['mock'], JSON_PRETTY_PRINT) }}</pre>
    </section>
@endsection

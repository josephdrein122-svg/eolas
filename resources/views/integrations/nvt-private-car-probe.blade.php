@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>NVT Private Car probe <x-info-tip>Opening this page does not contact NVT. Submit sends the JSON below once.</x-info-tip></h1>
            <p>This page is separate from the quotation journey. Opening it does not contact NVT. Submit sends the JSON below once.</p>
        </div>
    </header>
    <section class="card card-pad">
        <p>Endpoint: {{ $endpoint }}</p>
        <p>Product MV, vehicle type PC, and source GCTM come from stored quotation 4178457. Customer and vehicle answers stay empty. TX, FQT, SQT, and SQC are refused.</p>
        @if ($error)
            <div class="banner" role="alert">{{ $error }}</div>
        @endif
        <form method="post" action="{{ route('dev.nvt-private-car.store') }}">
            @csrf
            <label for="payload">NewBusinessQuote JSON</label>
            <textarea id="payload" name="payload" rows="28">{{ $payload }}</textarea>
            <button class="btn btn-primary" type="submit">Send this JSON to NVT</button>
        </form>
        @if (is_array($result))
            <h2>NVT response {{ $result['status'] }}</h2>
            <pre>{{ $result['body'] }}</pre>
        @endif
    </section>
@endsection

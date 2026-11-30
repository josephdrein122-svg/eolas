@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>{{ $brand->name }} <x-info-tip>Brand details used on quotations and documents for this broker.</x-info-tip></h1><p>{{ $brand->legalEntity->name }} · {{ $brand->code }}</p></div></header>
    @if (($official = $brand->settings->firstWhere('key', 'official_details')) && ($official->value['status'] ?? '') === 'unconfirmed')
        <div class="banner">{{ $official->value['text'] }}</div>
    @endif
    <section class="card card-pad">
        <h2>Branches</h2>
        @foreach ($brand->branches as $branch)<p>{{ $branch->name }} · {{ $branch->postcode }}</p>@endforeach
        <h2>Teams</h2>
        @foreach ($brand->teams as $team)<p>{{ $team->name }}</p>@endforeach
        <h2>Products</h2>
        @foreach ($brand->products as $product)<p>{{ $product->name }}</p>@endforeach
        <h2>Settings</h2>
        @foreach ($brand->settings as $setting)<p>{{ $setting->key }}: {{ $setting->value['text'] ?? json_encode($setting->value) }}</p>@endforeach
    </section>
@endsection

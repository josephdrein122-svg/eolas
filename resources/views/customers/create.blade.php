@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>New customer <x-info-tip>The customer is created for {{ $currentBrand->name }}.</x-info-tip></h1><p>Add a customer for {{ $currentBrand->name }}.</p></div></header>
    @if (session('duplicate_matches'))
        <div class="alert alert-warning">
            <strong>Possible duplicates were found. Nothing has been merged.</strong>
            <ul>
                @foreach (session('duplicate_matches') as $match)
                    <li>{{ $match['name'] }} ({{ $match['reference'] }}) — {{ implode(', ', $match['reasons']) }}</li>
                @endforeach
            </ul>
            <p>Tick the confirmation below only if this is a separate customer.</p>
        </div>
    @endif
    <form class="card card-pad" method="post" action="{{ route('customers.store') }}">
        @csrf
        @include('customers._form')
        @if (session('duplicate_matches'))
            <label><input type="checkbox" name="confirm_not_duplicate" value="1"> I have reviewed the matches and this is a separate customer.</label>
        @endif
        <button class="btn btn-primary" type="submit">Create customer</button>
    </form>
@endsection

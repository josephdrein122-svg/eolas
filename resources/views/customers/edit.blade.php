@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Edit {{ $customer->display_name }} <x-info-tip>Saving updates this customer record. It does not contact an insurer.</x-info-tip></h1></div></header>
    <form class="card card-pad" method="post" action="{{ route('customers.update', $customer) }}">
        @csrf
        @method('PUT')
        @include('customers._form')
        <button class="btn btn-primary" type="submit">Save changes</button>
    </form>
@endsection

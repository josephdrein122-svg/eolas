@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Profile <x-info-tip>Your sign-in details.</x-info-tip></h1><p>{{ auth()->user()->email }} · {{ auth()->user()->job_title }}</p></div></header>
    <form class="card card-pad" method="post" action="{{ route('profile.password') }}">
        @csrf
        @method('PUT')
        <div class="field"><label for="current_password">Current password</label><input id="current_password" name="current_password" type="password" required></div>
        <div class="field"><label for="password">New password</label><input id="password" name="password" type="password" required></div>
        <div class="field"><label for="password_confirmation">Confirm new password</label><input id="password_confirmation" name="password_confirmation" type="password" required></div>
        <button class="btn btn-primary" type="submit">Update password</button>
    </form>
@endsection

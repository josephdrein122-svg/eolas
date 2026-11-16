@extends('layouts.guest')
@section('content')
    <h1>Choose a new password</h1>
    <form method="post" action="{{ route('password.update') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <div class="field">
            <label for="email">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email', $email) }}" required>
        </div>
        <div class="field">
            <label for="password">New password</label>
            <input id="password" name="password" type="password" required>
        </div>
        <div class="field">
            <label for="password_confirmation">Confirm password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" required>
        </div>
        <button class="btn btn-primary" type="submit">Update password</button>
    </form>
@endsection

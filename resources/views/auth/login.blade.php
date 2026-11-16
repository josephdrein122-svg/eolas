@extends('layouts.auth')
@section('content')
    <div class="auth-intro">
        <h1>Log in to your account</h1>
        <p>Please enter your details</p>
    </div>
    @if (app()->environment('local'))
        <div class="auth-demo">
            <p>Local testing account</p>
            <label for="demo-email">Email</label>
            <input id="demo-email" readonly value="alex.morgan@eolas.test">
            <label for="demo-password">Password</label>
            <input id="demo-password" readonly value="{{ config('eolas.demo_password') }}">
        </div>
    @endif
    <form method="post" action="{{ route('login') }}">
        @csrf
        <div class="field">
            <label for="email">Email</label>
            <div class="auth-input">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/></svg>
                <input id="email" name="email" type="email" value="{{ old('email', app()->environment('local') ? 'alex.morgan@eolas.test' : '') }}" placeholder="Enter your email" required autocomplete="username">
            </div>
        </div>
        <div class="field">
            <label for="password">Password</label>
            <div class="auth-input">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
                <input id="password" name="password" type="password" value="{{ old('password', app()->environment('local') ? config('eolas.demo_password') : '') }}" placeholder="Enter your password" required autocomplete="current-password">
            </div>
        </div>
        <div class="auth-row">
            <label class="auth-check"><input type="checkbox" name="remember" value="1" @checked(old('remember'))> Remember for 30 days</label>
            <a href="{{ route('password.request') }}">Forgot password</a>
        </div>
        <button class="btn btn-primary auth-submit" type="submit">Log in</button>
    </form>
@endsection

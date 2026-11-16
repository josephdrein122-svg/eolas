@extends('layouts.portal')
@section('content')
    <div class="auth-shell">
        <section class="auth-panel">
            <a class="auth-brand" href="{{ route('portal.login') }}">
                <img class="auth-logo" src="{{ asset('brand/eolas-logo.jpg') }}" alt="{{ config('eolas.name') }}">
            </a>
            <div class="auth-intro">
                <h1>Sign in</h1>
                <p>Use the email and password for your policy account.</p>
            </div>
            @if ($errors->any())
                <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
            @endif
            <form method="post" action="{{ route('portal.login.store') }}">
                @csrf
                <div class="field">
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" placeholder="Enter your email" required>
                    @error('email')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="field">
                    <label for="password">Password</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" placeholder="Enter your password" required>
                </div>
                <button class="btn btn-primary auth-submit" type="submit">Sign in</button>
            </form>
        </section>
        <aside class="auth-showcase">
            <img class="auth-logo" src="{{ asset('brand/eolas-logo.jpg') }}" alt="">
            <p>Policies, documents and messages for your cover, in one place.</p>
        </aside>
    </div>
@endsection

@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>Multi-factor authentication</h1>
            <p>{{ $enabled ? 'Authenticator codes are required at sign-in.' : 'Protect this account with an authenticator app.' }}</p>
        </div>
    </header>
    @if ($enabled)
        <section class="card card-pad">
            <p>Multi-factor authentication is enabled.</p>
            <form method="post" action="{{ route('mfa.disable') }}">
                @csrf
                @method('DELETE')
                <div class="field">
                    <label for="current_password">Current password</label>
                    <input id="current_password" name="current_password" type="password" required>
                </div>
                <button class="btn btn-secondary" type="submit">Turn off</button>
            </form>
        </section>
    @else
        <section class="card card-pad">
            <p>Scan this code, then enter the six-digit code to confirm.</p>
            <div>{!! $qr !!}</div>
            <p>Manual key: <code>{{ $secret }}</code></p>
            <form method="post" action="{{ route('mfa.confirm') }}">
                @csrf
                <div class="field">
                    <label for="code">Authentication code</label>
                    <input id="code" name="code" inputmode="numeric" required>
                </div>
                <button class="btn btn-primary" type="submit">Confirm</button>
            </form>
        </section>
    @endif
    @if (session('recovery_codes'))
        <section class="card card-pad">
            <h2>Recovery codes</h2>
            <p>Store these somewhere safe. They are shown once.</p>
            <ul>
                @foreach (session('recovery_codes') as $code)
                    <li><code>{{ $code }}</code></li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection

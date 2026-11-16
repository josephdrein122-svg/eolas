@extends('layouts.guest')
@section('content')
    <h1>Authentication code</h1>
    <p class="muted">Enter the six-digit code from your authenticator app, or a recovery code.</p>
    <form method="post" action="{{ route('mfa.challenge') }}">
        @csrf
        <div class="field">
            <label for="code">Code</label>
            <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" required>
        </div>
        <button class="btn btn-primary" type="submit">Continue</button>
    </form>
@endsection

@extends('layouts.guest')
@section('content')
    <h1>Reset password</h1>
    <form method="post" action="{{ route('password.email') }}">
        @csrf
        <div class="field">
            <label for="email">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required>
        </div>
        <button class="btn btn-primary" type="submit">Send reset link</button>
    </form>
@endsection

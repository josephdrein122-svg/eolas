@extends('layouts.quote')
@section('content')
    <h1>Confirm it is you <x-info-tip>Enter the code your adviser gave you. The code confirms you opened this link.</x-info-tip></h1>
    <p>Enter the code your adviser gave you. The code is not sent by email or text message.</p>
    <p>The documents stay hidden until the code is accepted.</p>
    <form method="post" action="{{ route('esign.verify', ['token' => $token]) }}">
        @csrf
        <label>Verification code
            <input name="code" inputmode="numeric" autocomplete="one-time-code" required maxlength="12">
        </label>
        @error('code')
            <p>{{ $message }}</p>
        @enderror
        <button class="btn" type="submit">Continue</button>
    </form>
@endsection

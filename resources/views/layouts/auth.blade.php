<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Sign in' }} — {{ config('eolas.name') }}</title>
    <link rel="icon" href="{{ asset(config('eolas.branding.icon')) }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=dm-sans:400,500,600,700" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="auth-body">
<main class="auth-shell">
    <section class="auth-panel">
        <a class="auth-brand" href="{{ route('login') }}">
            <img class="auth-logo" src="{{ asset('brand/eolas-logo.jpg') }}" alt="{{ config('eolas.name') }}">
        </a>
        @if (session('status'))
            <div class="alert alert-success" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
        @endif
        @yield('content')
    </section>
    <aside class="auth-showcase">
        <img class="auth-logo" src="{{ asset('brand/eolas-logo.jpg') }}" alt="">
        <p>Quotations, customers and policies in one operating system.</p>
    </aside>
</main>
</body>
</html>

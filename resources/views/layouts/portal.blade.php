<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'My account' }} — {{ config('eolas.name') }}</title>
    <link rel="icon" href="{{ asset(config('eolas.branding.icon')) }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=dm-sans:400,500,600,700" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body @class(['auth-body' => request()->routeIs('portal.login')])>
@unless (request()->routeIs('portal.login'))
<a class="skip-link" href="#content">Skip to content</a>
<header class="portal-top">
    <a class="brand-lockup" href="{{ route('portal.home') }}" style="padding:0">
        @if (! empty($portalBrandLogo))
            <img class="portal-brand-logo" src="{{ asset($portalBrandLogo) }}" alt="">
            <span><strong>{{ $portalBrandName }}</strong><small>My account</small></span>
        @else
            <img src="{{ asset(config('eolas.branding.icon')) }}" alt="">
            <span><strong>{{ config('eolas.name') }}</strong><small>My account</small></span>
        @endif
    </a>
    @if (session()->has('portal_customer_id'))
        <nav class="portal-nav" aria-label="Account">
            <a href="{{ route('portal.home') }}" @class(['is-active' => request()->routeIs('portal.home')])>Home</a>
            <a href="{{ route('portal.policies') }}" @class(['is-active' => request()->routeIs('portal.policies')])>Policies</a>
            <a href="{{ route('portal.documents') }}" @class(['is-active' => request()->routeIs('portal.documents')])>Documents</a>
            <a href="{{ route('portal.support') }}" @class(['is-active' => request()->routeIs('portal.support')])>Support</a>
            <form method="post" action="{{ route('portal.logout') }}">
                @csrf
                <button class="btn btn-secondary" type="submit">Sign out</button>
            </form>
        </nav>
    @endif
</header>
<main id="content" class="portal-shell">
@else
<main>
@endunless
    @yield('content')
</main>
</body>
</html>

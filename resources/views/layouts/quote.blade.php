<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Quote & Buy' }} — {{ config('eolas.name') }}</title>
    <link rel="icon" href="{{ asset(config('eolas.branding.icon')) }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>:root { --color-primary: {{ $brandColour ?? '#0a5769' }}; --color-primary-dark: {{ $brandColour ?? '#0a5769' }}; @if (! empty($quoteButtonColour)) --quote-button: {{ $quoteButtonColour }}; @endif }</style>
</head>
<body class="quote-body">
<a class="skip-link" href="#content">Skip to content</a>
<header class="quote-top">
    <a class="brand-lockup" href="{{ $exitUrl ?? route('quote.home') }}">
        <img @class(['quote-logo', 'quote-logo-wide' => ! empty($quoteLogoWide)]) src="{{ asset($quoteLogo ?? 'brand/eolas-logo.jpg') }}" alt="{{ $quoteLogoAlt ?? config('eolas.name') }}">
    </a>
    @if (! empty($product))
        <div class="quote-tools">
            <button class="quote-tool" type="button" data-save-exit data-exit-url="{{ $exitUrl ?? route('quote.home') }}">Save & exit</button>
            <details class="quote-help">
                <summary>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12a8.5 8.5 0 0 1-8.5 8.5c-1.2 0-2.3-.2-3.3-.7L4 21l1.3-4.8A8.5 8.5 0 1 1 21 12Z" /></svg>
                    Need help?
                </summary>
                <p>{{ $definition['notice'] ?? 'This quotation does not take payment or start cover.' }}</p>
            </details>
        </div>
    @endif
</header>
<main id="content" class="quote-main">
    @yield('content')
</main>
<div class="quote-wait" data-quote-wait hidden>
    <div class="quote-wait-card">
        <div class="quote-spinner" aria-hidden="true"></div>
        <p data-quote-wait-label>Loading</p>
    </div>
</div>
</body>
</html>

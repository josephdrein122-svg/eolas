<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @if (session('ionad_grant'))
        <meta name="ionad-grant" content="{{ session('ionad_grant') }}">
        <script>sessionStorage.setItem('ionad-grant', @json(session('ionad_grant')));</script>
    @endif
    <title>{{ $title ?? 'Eòlas' }}</title>
    <link rel="icon" href="{{ asset(config('eolas.branding.icon')) }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=dm-sans:400,500,600,700|outfit:500,600,700|plus-jakarta-sans:400,500,600,700" rel="stylesheet">
    <script>
        try {
            if (localStorage.getItem('eolas-nav-collapsed') === '1') {
                document.documentElement.classList.add('nav-collapsed');
            }
        } catch (error) {}
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>:root { --color-primary: {{ safe_hex($currentBrand->primary_colour ?? null) }}; --color-primary-dark: {{ safe_hex($currentBrand->primary_colour ?? null) }}; }</style>
</head>
<body>
<a class="skip-link" href="#content">Skip to content</a>
<div class="app">
    <aside class="sidebar" aria-label="Main" data-sidebar>
        <div class="sidebar-head">
            <a class="brand-lockup" href="{{ route('dashboard') }}">
                <img class="sidebar-logo" src="{{ asset('brand/eolas-logo.jpg') }}" alt="{{ config('eolas.name') }}">
                <img class="sidebar-mark" src="{{ asset(config('eolas.branding.icon')) }}" alt="">
            </a>
            <button class="sidebar-collapse" type="button" data-sidebar-collapse aria-pressed="false" aria-label="Collapse navigation" title="Collapse navigation">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M15 6 9 12l6 6"/></svg>
            </button>
        </div>
        <nav class="nav nav-groups">
            @foreach ($navigation as $section)
                <section @class(['nav-group-section', 'is-foot' => $loop->last]) data-nav-group="nav-{{ $loop->index }}">
                    <button class="nav-group-toggle" type="button" data-nav-group-toggle="nav-{{ $loop->index }}" aria-expanded="true">
                        <span class="nav-group-title">{{ $section['label'] }}</span>
                        <span class="nav-group-chevron" aria-hidden="true"></span>
                    </button>
                    <div class="nav-group-items">
                        @foreach ($section['items'] as $item)
                            @php
                                $aonadIcons = [
                                    'home' => 'home.svg',
                                    'users' => 'team.svg',
                                    'quote' => 'certificate.svg',
                                    'task' => 'job.svg',
                                    'policy' => 'documents.svg',
                                    'renew' => 'history.svg',
                                    'chat' => 'add-note.svg',
                                    'box' => 'drawing.svg',
                                    'building' => 'warehouse.svg',
                                    'claim' => 'report-issue.svg',
                                    'file' => 'documents.svg',
                                    'chart' => 'measurement.svg',
                                    'spark' => 'start.svg',
                                    'sliders' => 'settings.svg',
                                    'finance' => 'certificate.svg',
                                    'team' => 'team.svg',
                                    'brand' => 'team.svg',
                                    'link' => 'location.svg',
                                    'settings' => 'settings.svg',
                                ];
                                $aonadIcon = $aonadIcons[$item['icon']] ?? 'documents.svg';
                            @endphp
                            @php
                                $navHref = $item['route'] === 'quote.home'
                                    ? (public_car_journey($currentBrand ?? null) ?? route('quote.home'))
                                    : route($item['route']);
                            @endphp
                            <a href="{{ $navHref }}" title="{{ $item['label'] }}" @if (! empty($item['target'])) target="{{ $item['target'] }}" rel="noopener" @endif @class(['active' => empty($item['target']) && (request()->routeIs(str_replace('.index', '.*', $item['route'])) || request()->routeIs($item['route']))])>
                                <img class="nav-icon nav-icon--img" src="{{ asset('brand/aonad-icons/'.$aonadIcon) }}" alt="" width="20" height="20">
                                <span class="nav-label">{{ $item['label'] }}</span>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </nav>
    </aside>
    <div class="main">
        <header class="topbar">
            <button class="icon-button menu-toggle" type="button" data-sidebar-toggle aria-label="Open menu">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
            </button>
            <form class="search" method="get" action="{{ route('search') }}" role="search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3-3"/></svg>
                <label class="sr-only" for="global-search">Search</label>
                <input id="global-search" name="q" value="{{ request('q') }}" placeholder="Search quotes, policies, claims, customers">
                <kbd>⌘K</kbd>
            </form>
            <div class="top-actions">
                <div class="brand-switch" data-brand-switch>
                    <button class="brand-switch-button" type="button" data-brand-switch-button aria-haspopup="listbox" aria-expanded="false">
                        <span class="brand-switch-logo"><img src="{{ asset($currentBrand->logo_path ?: 'brand/eolas-icon.png') }}" alt=""></span>
                        <span>{{ $currentBrand->name }}</span>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg>
                    </button>
                    <form class="brand-switch-menu" method="post" action="{{ route('brand.switch') }}" hidden data-brand-switch-menu>
                        @csrf
                        <div role="listbox" aria-label="Brands">
                            @foreach ($availableBrands as $brand)
                                <button type="submit" name="brand_id" value="{{ $brand->id }}" role="option" @if ($currentBrand->id === $brand->id) aria-selected="true" @endif>
                                    <span class="brand-switch-logo"><img src="{{ asset($brand->logo_path ?: 'brand/eolas-icon.png') }}" alt=""></span>
                                    <span>{{ $brand->name }}</span>
                                </button>
                            @endforeach
                        </div>
                    </form>
                </div>
                <div class="menu" data-menu>
                    <button class="icon-button" type="button" data-menu-button aria-label="Notifications">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M6 16V10a6 6 0 1 1 12 0v6l1.5 2h-15z"/><path d="M10 19a2 2 0 0 0 4 0"/></svg>
                        @if ($unreadNotifications->isNotEmpty())<span class="count">{{ $unreadNotifications->count() }}</span>@endif
                    </button>
                    <div class="menu-panel">
                        @forelse ($unreadNotifications as $notification)
                            <div class="note-item">
                                <a href="{{ route('notifications.open', $notification->id) }}"><strong>{{ $notification->data['title'] ?? 'Notification' }}</strong></a>
                                <span>{{ $notification->data['body'] ?? '' }}</span>
                                <form method="post" action="{{ route('notifications.read', $notification->id) }}">@csrf<button type="submit">Mark read</button></form>
                            </div>
                        @empty
                            <div class="note-item">No unread notifications.</div>
                        @endforelse
                        @foreach ($overdueTasks as $task)
                            <div class="note-item">
                                <a href="{{ route('tasks.show', $task) }}"><strong>Overdue task</strong></a>
                                <span>{{ $task->title }}</span>
                            </div>
                        @endforeach
                        <form method="post" action="{{ route('notifications.read-all') }}">@csrf<button type="submit">Mark all read</button></form>
                        <a href="{{ route('notifications.index') }}">View all</a>
                    </div>
                </div>
                <div class="menu" data-menu>
                    <button class="user-button" type="button" data-menu-button>
                        <span class="avatar">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</span>
                        <span class="user-meta">
                            <strong>{{ auth()->user()->name }}</strong>
                            <small>{{ auth()->user()->roles->first()?->name ?? 'Staff' }}</small>
                        </span>
                        <svg class="user-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg>
                    </button>
                    <div class="menu-panel">
                        <a href="{{ route('profile.edit') }}">Profile</a>
                        <a href="{{ route('mfa.setup') }}">Multi-factor authentication</a>
                        <form method="post" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit">Sign out</button>
                        </form>
                    </div>
                </div>
            </div>
        </header>
        <main class="content" id="content">
            @if (session('status') && ! request()->routeIs('quotations.show'))
                <div class="alert alert-success" role="status">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="alert alert-danger" role="alert">
                    <strong>Please check the form.</strong>
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @php($assistantQuotation = request()->route('quotation') instanceof \App\Models\Quotation ? request()->route('quotation') : null)
            @yield('content')
        </main>
    </div>
</div>
@if (auth()->user()->hasPermission('ai.use') || auth()->user()->hasPermission('settings.view') || auth()->user()->hasPermission('intelligence.view'))
    <div class="ai-fab">
        <button class="ai-fab-trigger" type="button" data-ai-fab-toggle aria-expanded="false" aria-controls="ai-fab-dialog" aria-label="Ask Eòlas">
            <img class="ai-fab-icon" src="{{ asset('brand/eolas-chat-ai.png') }}" alt="">
        </button>
    </div>
    <dialog class="stripe-modal ai-fab-dialog" id="ai-fab-dialog" data-ai-fab-dialog aria-labelledby="ai-fab-dialog-title">
        <div class="stripe-modal-card ai-fab-modal-card">
            <header class="stripe-modal-head ai-fab-head">
                <div class="ai-fab-head-copy">
                    <h2 id="ai-fab-dialog-title"><span data-ai-fab-agent-title="">Ask Eòlas</span></h2>
                    <p class="field-help ai-fab-lead" data-ai-fab-agent-summary="">Ask about a quotation, an objection, or the work in front of you. A reply does not change a price or a policy.</p>
                </div>
                <button class="icon-button ai-fab-close-btn" type="button" data-ai-fab-close aria-label="Close">×</button>
            </header>
            <div class="ai-fab-modal-body">
                <div class="ai-fab-agent-picker">
                    <label class="ai-fab-agent-picker-label" for="ai-assistant">Assistant</label>
                    <select id="ai-assistant" class="ai-fab-agent-select" data-ai-assistant aria-label="Choose assistant">
                        @forelse ($assistants as $assistant)
                            <option value="{{ $assistant['key'] }}">{{ $assistant['name'] }}@if (! $assistant['implemented']) (unavailable)@endif</option>
                        @empty
                            <option value="">No assistant is enabled</option>
                        @endforelse
                    </select>
                </div>
                <div class="ai-fab-messages" data-ai-fab-messages="">
                    @if (is_array(session('coach')) && filled(session('coach.sayable')))
                        <p class="ai-msg ai-msg-assistant">{{ session('coach.sayable') }}</p>
                    @else
                        <p class="ai-hub-welcome ai-fab-welcome">Ask about a quotation or an objection. The reply stays in this window.</p>
                    @endif
                </div>
                <div data-assistant-pane="eolas">
                    @if (auth()->user()->hasPermission('ai.use'))
                        <form class="ai-fab-form" id="ai-fab-eolas" method="post" action="{{ route('ai.store') }}" data-ai-fab-form="">
                            @csrf
                            <input type="hidden" name="assistant" value="eolas">
                            <label class="ai-fab-question-label">Ask a question
                                <textarea name="prompt" rows="3" maxlength="2000" required placeholder="What is still needed before a Private Car price?" data-ai-fab-question></textarea>
                            </label>
                            <div class="ai-fab-example-queries">
                                <button type="button" class="ai-example-chip" data-ai-example-query="What is still needed before a Private Car price?">What is still needed before a Private Car price?</button>
                                <button type="button" class="ai-example-chip" data-ai-example-query="How is a Private Car enquiry saved?">How is a Private Car enquiry saved?</button>
                            </div>
                        </form>
                    @else
                        <p class="ai-fab-form">Eòlas Assistant is not available for this role. No question is sent.</p>
                    @endif
                </div>
                <div data-assistant-pane="sales" hidden>
                    @if (auth()->user()->hasPermission('intelligence.view'))
                        <form class="ai-fab-form" id="ai-fab-sales" method="post" action="{{ route('sales-coach.store') }}" data-ai-fab-form="">
                            @csrf
                            <input type="hidden" name="quotation_id" value="{{ $assistantQuotation?->id }}">
                            <label class="ai-fab-question-label">Find a quotation
                                <input type="search" data-quotation-search maxlength="80" autocomplete="off" placeholder="Quote reference, name, or postcode">
                            </label>
                            <div class="ai-search-results" data-quotation-results hidden></div>
                            <p class="ai-search-summary" data-quotation-summary @if ($assistantQuotation === null) hidden @endif>@if ($assistantQuotation !== null)Using {{ $assistantQuotation->reference }} on this page.@endif</p>
                            <label class="ai-fab-question-label">What did the customer say?
                                <textarea name="objection" rows="3" maxlength="500" required placeholder="The premium is too high. They saw a cheaper price on a comparison site."></textarea>
                            </label>
                            <div class="ai-fab-example-queries">
                                <button type="button" class="ai-example-chip" data-ai-example-query="The premium is too high. They saw a cheaper price on a comparison site.">Premium feels too high</button>
                            </div>
                        </form>
                    @else
                        <p class="ai-fab-form">Sales Coach is not available for this role. No objection is sent.</p>
                    @endif
                </div>
                <div data-assistant-pane="underwriting" hidden>
                    <p class="ai-fab-form">Verified underwriter replies stay in Eòlas. This assistant does not invent a decline reason, a condition, or a price.</p>
                </div>
                <div data-assistant-pane="renewals" hidden>
                    <p class="ai-fab-form">Renewals Assistant is unavailable. Renewal work stays on the renewal list. A renewal narrative is not generated.</p>
                </div>
                <div data-assistant-pane="intelligence" hidden>
                    <p class="ai-fab-form">Broker figures are counted in Eòlas. A missing figure is not estimated.</p>
                </div>
            </div>
            <footer class="stripe-modal-foot ai-fab-foot">
                @if (auth()->user()->hasPermission('intelligence.view'))
                    <a class="btn" href="{{ route('ai.hub') }}">Open AI Hub</a>
                @elseif (auth()->user()->hasPermission('ai.use'))
                    <a class="btn" href="{{ route('ai.index') }}">Open answers</a>
                @endif
                <div class="ai-fab-foot-actions">
                    <button class="btn btn-primary" type="submit" form="ai-fab-eolas" data-ai-fab-submit="">Ask assistant</button>
                </div>
            </footer>
        </div>
    </dialog>
@endif
<div class="quote-wait" data-quote-wait hidden>
    <div class="quote-wait-card">
        <div class="quote-spinner" aria-hidden="true"></div>
        <p data-quote-wait-label>Loading</p>
    </div>
</div>
</body>
</html>

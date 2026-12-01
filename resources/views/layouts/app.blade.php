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
    <link href="https://fonts.bunny.net/css?family=dm-sans:400,500,600,700|inter:400,500,600,700|outfit:500,600,700|plus-jakarta-sans:600,700,800|jetbrains-mono:400,500" rel="stylesheet">
    <script>
        try {
            if (localStorage.getItem('eolas-nav-collapsed') === '1') {
                document.documentElement.classList.add('nav-collapsed');
            }
            if (localStorage.getItem('eolas-theme') === 'dark') {
                document.documentElement.classList.add('theme-dark');
            }
        } catch (error) {}
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @php
        $sidebarColour = filled($currentBrand->sidebar_colour ?? null) ? safe_hex($currentBrand->sidebar_colour) : null;
    @endphp
    <style>:root { --color-primary: {{ safe_hex($currentBrand->primary_colour ?? null) }}; --color-primary-dark: {{ safe_hex($currentBrand->primary_colour ?? null) }}; @if ($sidebarColour) --sidebar-colour: {{ $sidebarColour }}; --sidebar-ink: {{ hex_is_dark($sidebarColour) ? '#f8fafc' : '#244046' }}; @endif }
    
    </style>
</head>
<body>
<a class="skip-link" href="#content">Skip to content</a>
<div class="app">
    <aside class="sidebar" aria-label="Main" data-sidebar>
        <div class="sidebar-head">
            <a class="brand-lockup" href="{{ route('dashboard') }}">
                <style>
                    .sidebar .sidebar-logo.logo-light {
                        display: block;
                    }
                    .sidebar .sidebar-logo.logo-dark,
                    .sidebar .sidebar-mark.mark-light,
                    .sidebar .sidebar-mark.mark-dark {
                        display: none;
                    }

                    .theme-dark .sidebar .sidebar-logo.logo-light {
                        display: none;
                    }
                    .theme-dark .sidebar .sidebar-logo.logo-dark {
                        display: block;
                    }

                    .nav-collapsed .sidebar .sidebar-logo.logo-light,
                    .nav-collapsed .sidebar .sidebar-logo.logo-dark,
                    .theme-dark.nav-collapsed .sidebar .sidebar-logo.logo-light,
                    .theme-dark.nav-collapsed .sidebar .sidebar-logo.logo-dark,
                    .theme-dark .nav-collapsed .sidebar .sidebar-logo.logo-light,
                    .theme-dark .nav-collapsed .sidebar .sidebar-logo.logo-dark,
                    .sidebar.nav-collapsed .sidebar-logo.logo-light,
                    .sidebar.nav-collapsed .sidebar-logo.logo-dark,
                    .theme-dark .sidebar.nav-collapsed .sidebar-logo.logo-light,
                    .theme-dark .sidebar.nav-collapsed .sidebar-logo.logo-dark {
                        display: none;
                    }

                    .nav-collapsed .sidebar .sidebar-mark.mark-light,
                    .sidebar.nav-collapsed .sidebar-mark.mark-light {
                        display: block;
                    }

                    .theme-dark.nav-collapsed .sidebar .sidebar-mark.mark-light,
                    .theme-dark .nav-collapsed .sidebar .sidebar-mark.mark-light,
                    .theme-dark .sidebar.nav-collapsed .sidebar-mark.mark-light {
                        display: none;
                    }

                    .theme-dark.nav-collapsed .sidebar .sidebar-mark.mark-dark,
                    .theme-dark .nav-collapsed .sidebar .sidebar-mark.mark-dark,
                    .theme-dark .sidebar.nav-collapsed .sidebar-mark.mark-dark {
                        display: block;
                    }
                </style>

                <img class="sidebar-logo logo-light" src="{{ asset('brand/eòlas.svg') }}" alt="{{ config('eolas.name') }}">
                <img class="sidebar-logo logo-dark" src="{{ asset('brand/eòlasWhite.svg') }}" alt="{{ config('eolas.name') }}">
                <img class="sidebar-mark mark-light" src="{{ asset('brand/eòlasMark.svg') }}" alt="">
                <img class="sidebar-mark mark-dark" src="{{ asset('brand/eòlasMarkWhite.svg') }}" alt="">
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
                                $navHref = $item['route'] !== 'quote.home'
                                    ? route($item['route'])
                                    : (($currentBrand->code ?? null) === 'RIV'
                                        ? route('quote.home')
                                        : (public_car_journey($currentBrand ?? null) ?? route('quote.home')));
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
            <form class="search" method="get" action="{{ route('search') }}" role="search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3-3"/></svg>
                <label class="sr-only" for="global-search">Search</label>
                <input id="global-search" name="q" value="{{ request('q') }}" placeholder="Search quotes, policies, claims, customers">
                <kbd>⌘K</kbd>
            </form>
            <div class="top-actions">
                <div class="brand-switch" data-brand-switch>
                    <button class="brand-switch-button" type="button" data-brand-switch-button aria-haspopup="listbox" aria-expanded="false" aria-label="{{ $currentBrand->name }}">
                        <span class="brand-switch-logo"><img src="{{ asset($currentBrand->logo_path ?: 'brand/eolas-icon.png') }}" alt=""></span>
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
                    <div class="menu-panel notice-panel">
                        <header class="notice-banner">
                            <strong>Notifications</strong>
                            <span>
                                @if ($unreadNotifications->isNotEmpty())
                                    {{ $unreadNotifications->count() }} unread
                                @else
                                    No unread
                                @endif
                                @if ($overdueTasks->isNotEmpty())
                                    · {{ $overdueTasks->count() }} overdue
                                @endif
                            </span>
                        </header>
                        <div class="notice-list">
                            @forelse ($unreadNotifications as $notification)
                                <article class="notice-row">
                                    <span class="notice-mark"><x-line-icon name="bell" /></span>
                                    <div>
                                        <a href="{{ route('notifications.open', $notification->id) }}"><strong>{{ $notification->data['title'] ?? 'Notification' }}</strong></a>
                                        <span>{{ $notification->data['body'] ?? '' }}</span>
                                    </div>
                                    <form method="post" action="{{ route('notifications.read', $notification->id) }}">@csrf<button type="submit">Mark read</button></form>
                                </article>
                            @empty
                                <p class="notice-empty">No unread notifications.</p>
                            @endforelse
                            @foreach ($overdueTasks as $task)
                                <article class="notice-row is-overdue">
                                    <span class="notice-mark"><x-line-icon name="check" /></span>
                                    <div>
                                        <a href="{{ route('tasks.show', $task) }}"><strong>{{ $task->title }}</strong></a>
                                        <span>Overdue · {{ uk_datetime($task->due_at) }}</span>
                                    </div>
                                    <a class="notice-open" href="{{ route('tasks.show', $task) }}"><x-line-icon name="open" /> Open</a>
                                </article>
                            @endforeach
                        </div>
                        <div class="notice-foot">
                            <form method="post" action="{{ route('notifications.read-all') }}">@csrf<button type="submit">Mark all read</button></form>
                            <a href="{{ route('notifications.index') }}">View all</a>
                        </div>
                    </div>
                </div>
                <label class="theme-switch switch">
                    <input id="theme-toggle" data-theme-toggle type="checkbox" checked aria-label="Switch between light and dark">
                    <span class="slider">
                        <span class="star star_1"></span>
                        <span class="star star_2"></span>
                        <span class="star star_3"></span>
                        <svg viewBox="0 0 16 16" class="cloud_1 cloud" aria-hidden="true">
                            <path
                                transform="matrix(.77976 0 0 .78395-299.99-418.63)"
                                fill="#fff"
                                d="m391.84 540.91c-.421-.329-.949-.524-1.523-.524-1.351 0-2.451 1.084-2.485 2.435-1.395.526-2.388 1.88-2.388 3.466 0 1.874 1.385 3.423 3.182 3.667v.034h12.73v-.006c1.775-.104 3.182-1.584 3.182-3.395 0-1.747-1.309-3.186-2.994-3.379.007-.106.011-.214.011-.322 0-2.707-2.271-4.901-5.072-4.901-2.073 0-3.856 1.202-4.643 2.925"
                            ></path>
                        </svg>
                    </span>
                </label>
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
            @if (session('status') && ! request()->routeIs('quotations.show', 'tasks.show'))
                <div class="alert alert-success" role="status">{{ session('status') }}</div>
            @endif
            @php
                $pageErrors = collect($errors->getMessages());

                if (request()->routeIs('quotations.show')) {
                    $pageErrors = $pageErrors->except(['confirmed', 'open_gi']);
                }

                $pageErrors = $pageErrors->flatten();
            @endphp
            @if ($pageErrors->isNotEmpty())
                <div class="alert alert-danger" role="alert">
                    <strong>Please check the form.</strong>
                    <ul>
                        @foreach ($pageErrors as $error)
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
                <div class="ai-fab-toolbar">
                    <div class="ai-fab-agent-picker">
                        <label class="ai-fab-agent-field" for="ai-assistant">
                            <span class="ai-fab-agent-picker-label">Assistant</span>
                            <select id="ai-assistant" class="ai-fab-agent-select" data-ai-assistant aria-label="Choose assistant">
                                @forelse ($assistants as $assistant)
                                    <option value="{{ $assistant['key'] }}">{{ $assistant['name'] }}@if (! $assistant['implemented']) (unavailable)@endif</option>
                                @empty
                                    <option value="">No assistant is enabled</option>
                                @endforelse
                                <option value="script">Script</option>
                            </select>
                        </label>
                        <label class="ai-fab-agent-field ai-fab-quote-find" data-ai-quote-find hidden>
                            <span class="ai-fab-agent-picker-label">Find a quotation</span>
                            <input type="search" data-quotation-search maxlength="80" autocomplete="off" placeholder="Quote reference, name, or postcode" aria-label="Find a quotation">
                        </label>
                    </div>
                    <div class="ai-search-results" data-quotation-results hidden></div>
                </div>
                <div class="ai-fab-messages" data-ai-fab-messages="">
                    @if (is_array(session('coach')) && (filled(session('coach.sayable')) || ! empty(session('coach.knowledge'))))
                        @if (filled(session('coach.sayable')))
                            <p class="ai-msg ai-msg-assistant">{{ session('coach.sayable') }}</p>
                        @endif
                        @if (! empty(session('coach.knowledge')))
                            <h3>Approved guidance used</h3>
                            @foreach (session('coach.knowledge') as $article)
                                <p>{{ $article['title'] }}</p>
                                <p>{{ $article['body'] }}</p>
                                <p>Source: {{ $article['source'] }}. Version {{ $article['version'] }}.</p>
                            @endforeach
                        @endif
                    @else
                        <p class="ai-hub-welcome ai-fab-welcome">Ask about a quotation or an objection. The reply stays in this window.</p>
                    @endif
                </div>
                <div data-assistant-pane="eolas">
                    @if (auth()->user()->hasPermission('ai.use'))
                        <form class="ai-fab-form" id="ai-fab-eolas" method="post" action="{{ route('ai.store') }}" data-ai-fab-form="">
                            @csrf
                            <input type="hidden" name="assistant" value="eolas">
                            <input type="hidden" name="quotation_id" value="{{ $assistantQuotation?->id }}">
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
                <div data-assistant-pane="script" hidden>
                    <article class="call-script-read">
                        <h3>Outbound call</h3>
                        <p>{{ $callScripts['outbound'] ?? '' }}</p>
                    </article>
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
<style>
.notice-panel .notice-row span {
    display: grid;
}
a.notice-open {
    min-width: 100px;
}
article.notice-row button {
    min-width: 100px !important;
}
a.notice-open svg.line-icon {
    margin-left: 1em;
}
</style>
</html>

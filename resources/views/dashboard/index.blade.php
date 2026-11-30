@extends('layouts.app')
@section('content')
@php
    $tone = function (?object $status): string {
        $value = $status?->value ?? '';

        return match ($value) {
            'draft' => 'draft',
            'referred' => 'referred',
            'quoted', 'accepted', 'converted', 'completed' => 'done',
            'open' => 'open',
            default => 'open',
        };
    };
    $initials = function (?string $name): string {
        $parts = array_values(array_filter(preg_split('/\s+/', trim((string) $name)) ?: []));
        $parts = array_values(array_filter(
            $parts,
            fn (string $part): bool => ! in_array(strtolower($part), ['mr', 'mrs', 'ms', 'miss', 'dr', 'mx'], true),
        ));
        $letters = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            $letters .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $letters !== '' ? $letters : '—';
    };
    $metricLink = function (string $label): ?string {
        return match ($label) {
            'Quotes' => '#home-attention',
            'Policies' => '#home-policies',
            'Claims' => auth()->user()->hasPermission('claims.view') ? route('claims.index') : null,
            'Customers' => '#home-customers',
            default => null,
        };
    };
    $nextQuote = $attention->first();
    $nextChase = $outstandingSubmissions->first();
@endphp
<div class="home">
    <header class="home-top">
        <div>
            <p class="home-kicker">Dashboard</p>
            <h1>{{ $currentBrand->name ?? 'Eòlas' }} <x-info-tip>Today’s work for this brand. The counts come from the records stored here.</x-info-tip></h1>
        </div>
        <div class="home-actions">
            <button type="button" class="home-ghost" data-home-expand>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 8l5-4 5 4M7 16l5 4 5-4"/></svg>
                <span data-home-expand-label>Expand all</span>
            </button>
            @if (auth()->user()->hasPermission('quotes.create'))
                <a class="home-new" href="{{ route('quotations.new') }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/></svg>
                    New Quote
                </a>
            @endif
        </div>
    </header>

    <section class="home-kpis" aria-label="Key figures">
        @foreach ($metrics as $metric)
            @php $href = $metricLink($metric['label']); @endphp
            <{{ $href ? 'a' : 'article' }} @if ($href) href="{{ $href }}" @endif>
                <div class="home-kpi-head">
                    <p>{{ $metric['label'] }}</p>
                    <span @class(['home-kpi-icon', 'is-'.strtolower($metric['label'])]) aria-hidden="true">
                        <svg viewBox="0 0 24 24"><rect x="4" y="4" width="16" height="16" rx="3"/><path d="M8 15V9M12 15v-3M16 15V8"/></svg>
                    </span>
                </div>
                <strong>{{ number_format($metric['count']) }}</strong>
                @if ($metric['change'] !== null)
                    <em>{{ $metric['change'] > 0 ? '+' : '' }}{{ $metric['change'] }}% vs prior 30 days</em>
                @else
                    <em>{{ number_format($metric['recent']) }} in the last 30 days</em>
                @endif
            </{{ $href ? 'a' : 'article' }}>
        @endforeach
    </section>

    <section class="home-radar" data-radar aria-label="Agent shift radar">
        <div class="home-radar-grid">
            <div>
                <div class="home-radar-top">
                    <span class="home-pill"><span class="home-live" aria-hidden="true"></span> Agent shift radar</span>
                    <span class="home-date">{{ now()->format('l, j M Y') }}</span>
                </div>
                @if ($currentBrand)
                    <p>Live desk priorities, overdue tasks, and open underwriter threads across <strong>{{ $currentBrand->name }}</strong>.</p>
                @else
                    <p>Live desk priorities, overdue tasks, and open underwriter threads.</p>
                @endif
                <div class="home-radar-stats">
                    <a href="#home-today">
                        <strong>{{ number_format($today->total()) }}</strong>
                        <span>Today's priorities</span>
                    </a>
                    <a class="is-alert" href="#home-overdue">
                        <strong>{{ number_format($overdueTasks->total()) }}</strong>
                        <span>Overdue tasks</span>
                    </a>
                    <a href="#home-followup">
                        <strong>{{ number_format($outstandingSubmissions->total()) }}</strong>
                        <span>Awaiting insurer</span>
                    </a>
                </div>
            </div>
            <div class="home-next">
                <div class="home-switch" role="tablist" aria-label="Next action">
                    <button type="button" data-radar-tab="drafts" class="is-selected">Ready to place ({{ number_format($attention->total()) }})</button>
                    <button type="button" data-radar-tab="chase">Insurer chase ({{ number_format($outstandingSubmissions->total()) }})</button>
                    <button type="button" data-radar-tab="quick">Daily actions</button>
                </div>
                <div class="home-spotlight" data-radar-panel="drafts">
                    @if ($nextQuote)
                        <span class="home-ref">{{ $nextQuote->reference }}</span>
                        <strong>Resume {{ $nextQuote->reference }}</strong>
                        <p>{{ $nextQuote->customer?->display_name ?? 'Not yet provided' }} · {{ $nextQuote->product?->name }}</p>
                        <a href="{{ route('quotations.show', $nextQuote) }}">Open quotation</a>
                    @else
                        <p>No draft or referral needs attention.</p>
                    @endif
                </div>
                <div class="home-spotlight" data-radar-panel="chase" hidden>
                    @if ($nextChase)
                        <span class="home-ref">{{ $nextChase->quotation?->reference }}</span>
                        <strong>{{ $nextChase->organisation?->name ?? 'Insurer' }}</strong>
                        <p>{{ $nextChase->status->label() }}@if ($nextChase->daysWaiting() !== null) · {{ $nextChase->daysWaiting() }} days waiting @endif</p>
                        @if ($nextChase->quotation)
                            <a href="{{ route('quotations.show', $nextChase->quotation) }}">Open quotation</a>
                        @endif
                    @else
                        <p>No underwriter submission is awaiting a reply.</p>
                    @endif
                </div>
                <div class="home-spotlight" data-radar-panel="quick" hidden>
                    <strong>Daily actions</strong>
                    <p>
                        @if (auth()->user()->hasPermission('quotes.create'))
                            <a href="{{ route('quotations.new') }}">New Quote</a>
                        @endif
                        <a href="{{ route('tasks.index') }}">My tasks</a>
                        <a href="{{ route('customers.index') }}">Customers</a>
                    </p>
                </div>
            </div>
        </div>
    </section>

    <div class="home-grid">
        <div class="home-col">
            <section class="home-card" id="home-attention">
                <header>
                    <div>
                        <h2>Quotations needing attention</h2>
                        <p>Oldest first, by the time the quotation was received</p>
                    </div>
                    <a href="{{ route('quotations.index') }}">View all</a>
                </header>
                @forelse ($attention as $listedQuote)
                    <a class="home-row" href="{{ route('quotations.show', $listedQuote) }}">
                        <span class="home-stack">
                            <span class="home-identity">
                                <span class="home-ref">{{ $listedQuote->reference }}</span>
                                <span class="home-who">{{ $listedQuote->customer?->display_name ?? 'Not yet provided' }}</span>
                                <span class="home-meta">· {{ $listedQuote->product?->name }}</span>
                            </span>
                            <span class="home-meta">Received {{ uk_datetime($listedQuote->created_at) }}</span>
                        </span>
                        <span class="home-status is-{{ $tone($listedQuote->status) }}">{{ $listedQuote->status->label() }}</span>
                    </a>
                @empty
                    <p class="home-empty">No draft or referral needs attention.</p>
                @endforelse
                @include('dashboard.partials.pager', ['records' => $attention, 'label' => 'Quotations needing attention'])
            </section>

            <section class="home-card" id="home-followup">
                <header>
                    <div>
                        <h2>Quotations awaiting follow-up</h2>
                        <p>Submitted to insurers and underwriters</p>
                    </div>
                    @if ($outstandingSubmissions->total() > 0)
                        <span class="home-count is-sky">{{ number_format($outstandingSubmissions->total()) }} awaiting</span>
                    @endif
                </header>
                @forelse ($outstandingSubmissions as $submission)
                    @php $waiting = $submission->daysWaiting(); @endphp
                    <a class="home-row" href="{{ $submission->quotation ? route('quotations.show', $submission->quotation) : route('tasks.index') }}">
                        <span class="home-stack">
                            <span class="home-identity">
                                <span class="home-ref">{{ $submission->quotation?->reference }}</span>
                                <span class="home-who">{{ $submission->organisation?->name }}</span>
                                @if ($waiting !== null)
                                    <span @class(['home-sla', 'is-wait' => $waiting >= 3, 'is-fresh' => $waiting < 3])>{{ $waiting }}d waiting</span>
                                @endif
                            </span>
                            <span class="home-meta">{{ $submission->submitted_on ? uk_date($submission->submitted_on) : 'Not recorded' }}</span>
                        </span>
                        <span class="home-status is-open">{{ $submission->status->label() }}</span>
                    </a>
                @empty
                    <p class="home-empty">No underwriter submission is awaiting a reply.</p>
                @endforelse
                @include('dashboard.partials.pager', ['records' => $outstandingSubmissions, 'label' => 'Quotations awaiting follow-up'])
            </section>

            <section class="home-card" id="home-policies">
                <header>
                        <div class="home-identity">
                            <h2>Recent policies</h2>
                            @if ($recentPolicies && $recentPolicies->total() > 0)
                                <span class="home-count is-green">{{ number_format($recentPolicies->total()) }}</span>
                            @endif
                        </div>
                        <a href="{{ route('policies.index') }}">View all</a>
                    </header>
                    @if ($recentPolicies)
                        @include('dashboard.shelves.policies')
                    @else
                        <div data-home-src="{{ route('dashboard.shelf', 'policies') }}">
                            <p class="home-empty">Loading recent policies.</p>
                        </div>
                    @endif
                </section>

            <details class="home-fold">
                <summary>
                    <div class="home-summary">
                        <span class="home-identity">
                            <h2>Recent quotations</h2>
                            @if ($recentQuotations)
                                <span class="home-count">{{ number_format($recentQuotations->total()) }}</span>
                            @endif
                        </span>
                        <p>Full chronological log</p>
                    </div>
                    <span class="home-chevron" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 9l6 6 6-6"/></svg></span>
                </summary>
                @if ($recentQuotations)
                    @include('dashboard.shelves.quotations')
                @else
                    <div data-home-src="{{ route('dashboard.shelf', 'quotations') }}">
                        <p class="home-empty">Loading recent quotations.</p>
                    </div>
                @endif
            </details>

            <section class="home-card">
                <header>
                    <div>
                        <h2>Recent activity</h2>
                        <p>Broker and insurer record</p>
                    </div>
                    @if ($recentActivities && $recentActivities->total() > 0)
                        <span class="home-count">{{ number_format($recentActivities->total()) }}</span>
                    @endif
                </header>
                @if ($recentActivities)
                    @include('dashboard.shelves.activity')
                @else
                    <div data-home-src="{{ route('dashboard.shelf', 'activity') }}">
                        <p class="home-empty">Loading recent activity.</p>
                    </div>
                @endif
            </section>

            @if ($intervention)
                <section class="home-card">
                    <header>
                        <h2>Needs an agent</h2>
                        <a href="{{ route('quotations.intervention') }}">Open the queue</a>
                    </header>
                    <p class="home-empty">{{ $intervention['referred'] }} referred, {{ $intervention['incomplete'] }} incomplete, {{ $intervention['awaiting'] }} waiting for rating, {{ $intervention['abandoned'] }} abandoned.</p>
                </section>
            @endif
        </div>

        <div class="home-col">
            <section class="home-card" id="home-today">
                <header>
                    <div>
                        <h2>Today's priorities</h2>
                        <p>Due today</p>
                    </div>
                    <span class="home-count is-sky">{{ number_format($today->total()) }}</span>
                </header>
                @forelse ($today as $task)
                    <a class="home-row" href="{{ route('tasks.show', $task) }}">
                        <span class="home-stack">
                            <span class="home-who">{{ $task->title }}</span>
                            <span class="home-meta">{{ $task->customer?->display_name ?? 'No customer' }} · {{ $task->due_at ? uk_datetime($task->due_at) : 'No time' }}</span>
                        </span>
                        <span class="home-status is-open">Today</span>
                    </a>
                @empty
                    <p class="home-empty">Nothing is due today.</p>
                @endforelse
                @include('dashboard.partials.pager', ['records' => $today, 'label' => "Today's priorities"])
            </section>

            <section class="home-card">
                <header>
                    <div class="home-identity">
                        <h2>My tasks</h2>
                        <span class="home-count is-rose">{{ number_format($myTasks->total()) }}</span>
                    </div>
                    <a href="{{ route('tasks.index') }}">View all</a>
                </header>
                @forelse ($myTasks as $task)
                    <a class="home-row" href="{{ route('tasks.show', $task) }}">
                        <span class="home-stack">
                            <span class="home-who">{{ $task->title }}</span>
                            <span class="home-meta">{{ $task->customer?->display_name ?? $task->quotation?->reference }} · {{ $task->due_at ? uk_datetime($task->due_at) : 'No due date' }}</span>
                        </span>
                        <span @class(['home-status', 'is-overdue' => $task->isOverdue(), 'is-open' => ! $task->isOverdue()])>{{ $task->isOverdue() ? 'Overdue' : $task->status->label() }}</span>
                    </a>
                @empty
                    <p class="home-empty">No open tasks are assigned to you.</p>
                @endforelse
                @include('dashboard.partials.pager', ['records' => $myTasks, 'label' => 'My tasks'])
            </section>

            <details class="home-fold" id="home-overdue">
                <summary>
                    <span class="home-identity">
                        <h2>Overdue tasks</h2>
                        <span class="home-count is-rose">{{ number_format($overdueTasks->total()) }}</span>
                    </span>
                    <span class="home-chevron" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 9l6 6 6-6"/></svg></span>
                </summary>
                @forelse ($overdueTasks as $task)
                    <a class="home-row" href="{{ route('tasks.show', $task) }}">
                        <span class="home-stack">
                            <span class="home-who">{{ $task->title }}</span>
                            <span class="home-meta">{{ $task->assignee?->name }}</span>
                        </span>
                        <span class="home-status is-overdue">Overdue</span>
                    </a>
                @empty
                    <p class="home-empty">No overdue tasks.</p>
                @endforelse
                @include('dashboard.partials.pager', ['records' => $overdueTasks, 'label' => 'Overdue tasks'])
            </details>

            <section class="home-card" id="home-customers">
                <header>
                    <div>
                        <h2>Recent customers</h2>
                        <p>Latest client records</p>
                    </div>
                    <a href="{{ route('customers.index') }}">View all</a>
                </header>
                @forelse ($recentCustomers as $customer)
                    <a class="home-row" href="{{ route('customers.show', $customer) }}">
                        <span class="home-identity">
                            <span class="home-avatar" aria-hidden="true">{{ $initials($customer->display_name) }}</span>
                            <span class="home-stack">
                                <span class="home-who">{{ $customer->display_name }}</span>
                                <span class="home-ref">{{ $customer->reference }}</span>
                            </span>
                        </span>
                        <span class="home-meta">{{ $customer->type->label() }}</span>
                    </a>
                @empty
                    <p class="home-empty">No customers yet.</p>
                @endforelse
                @include('dashboard.partials.pager', ['records' => $recentCustomers, 'label' => 'Recent customers'])
            </section>

            <section class="home-card">
                <header>
                    <div>
                        <h2>Recent transactions</h2>
                        <p>Recorded client payments</p>
                    </div>
                    @if ($recentTransactions && $recentTransactions->total() > 0)
                        <span class="home-count is-green">{{ number_format($recentTransactions->total()) }}</span>
                    @endif
                </header>
                @if ($recentTransactions)
                    @include('dashboard.shelves.transactions')
                @else
                    <div data-home-src="{{ route('dashboard.shelf', 'transactions') }}">
                        <p class="home-empty">Loading recent transactions.</p>
                    </div>
                @endif
            </section>

            <details class="home-fold">
                <summary>
                    <span class="home-identity">
                        <h2>Upcoming renewals</h2>
                        @if ($upcomingRenewals)
                            <span class="home-count">{{ number_format($upcomingRenewals->total()) }}</span>
                        @endif
                    </span>
                    <span class="home-chevron" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 9l6 6 6-6"/></svg></span>
                </summary>
                @if ($upcomingRenewals)
                    @include('dashboard.shelves.renewals')
                @else
                    <div data-home-src="{{ route('dashboard.shelf', 'renewals') }}">
                        <p class="home-empty">Loading upcoming renewals.</p>
                    </div>
                @endif
            </details>
        </div>
    </div>

    @if ($showManager)
        <details class="home-fold" id="home-manager">
            <summary>
                <div class="home-summary">
                    <h2>Broker performance</h2>
                    <p>Broker, insurer and agent performance.</p>
                </div>
                <span class="home-chevron" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6 9l6 6 6-6"/></svg></span>
            </summary>
            <div data-home-src="{{ route('dashboard.shelf', 'manager') }}">
                <p class="home-empty">Loading broker performance.</p>
            </div>
        </details>
    @endif
</div>
@endsection

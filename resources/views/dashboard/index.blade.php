@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>{{ $currentBrand->name ?? 'Eòlas' }}</h1>
            <p>Today’s work for this broker. Empty sections stay empty when nothing is recorded.</p>
        </div>
        @if (auth()->user()->hasPermission('quotes.create'))
            <a class="btn btn-primary" href="{{ route('quotations.new') }}">New Quote</a>
        @endif
    </header>

    <section class="ops-metrics stripe-metrics dashboard-kpis dash-alt-kpis">
        @foreach ($metrics as $metric)
            <article class="stripe-metric">
                <span>{{ $metric['label'] }}</span>
                <strong>{{ number_format($metric['count']) }}</strong>
                @if ($metric['change'] !== null)
                    <em>{{ $metric['change'] > 0 ? '+' : '' }}{{ $metric['change'] }}% vs prior 30 days</em>
                @else
                    <em>{{ number_format($metric['recent']) }} in the last 30 days</em>
                @endif
            </article>
        @endforeach
    </section>

    <div class="ops-grid">
        <section class="card">
            <div class="card-pad"><h2>Today’s priorities</h2></div>
            <div class="table-wrap"><table><tbody>
                @forelse ($today as $task)
                    <tr><td>{{ $task->title }}<div class="muted">{{ $task->customer?->display_name ?? 'No customer' }}</div></td><td>{{ $task->due_at ? uk_datetime($task->due_at) : 'No time' }}</td></tr>
                @empty
                    <tr><td class="empty">Nothing is due today.</td></tr>
                @endforelse
            </tbody></table></div>
        </section>
        <section class="card">
            <div class="card-pad"><h2>Quotations needing attention</h2><p class="muted">Drafts and referrals for this broker.</p></div>
            <div class="table-wrap"><table><tbody>
                @forelse ($attention as $listedQuote)
                    <tr><td><a href="{{ route('quotations.show', $listedQuote) }}">{{ $listedQuote->reference }}</a><div class="muted">{{ $listedQuote->customer?->display_name ?? 'Not yet provided' }} · {{ $listedQuote->product?->name }}</div></td><td>{{ $listedQuote->status->label() }}</td></tr>
                @empty
                    <tr><td class="empty">No draft or referral needs attention.</td></tr>
                @endforelse
            </tbody></table></div>
        </section>
    </div>

    @if ($intervention)
        <section class="card card-pad">
            <div class="ops-card-head">
                <div>
                    <h2>Needs an agent</h2>
                    <p>Online Private Car quotations for this broker. No insurer has been contacted.</p>
                </div>
                <a href="{{ route('quotations.intervention') }}">Open the queue</a>
            </div>
            <p>{{ $intervention['referred'] }} referred, {{ $intervention['incomplete'] }} incomplete, {{ $intervention['awaiting'] }} waiting for rating, {{ $intervention['abandoned'] }} abandoned.</p>
        </section>
    @endif

    <div class="ops-grid">
        <section class="card">
            <div class="card-pad"><h2>Outstanding callbacks</h2></div>
            <div class="table-wrap"><table><tbody>
                @forelse ($callbacks as $listedQuote)
                    <tr><td><a href="{{ route('quotations.show', $listedQuote) }}">{{ $listedQuote->reference }}</a><div class="muted">{{ $listedQuote->customer?->display_name ?? 'Not yet provided' }}</div></td><td>Callback requested</td></tr>
                @empty
                    <tr><td class="empty">No callback is recorded.</td></tr>
                @endforelse
            </tbody></table></div>
        </section>
        <section class="card">
            <div class="card-pad"><h2>Referrals</h2></div>
            <div class="table-wrap"><table><tbody>
                @forelse ($referrals as $listedQuote)
                    <tr><td><a href="{{ route('quotations.show', $listedQuote) }}">{{ $listedQuote->reference }}</a><div class="muted">{{ $listedQuote->customer?->display_name ?? 'Not yet provided' }} · {{ $listedQuote->product?->name }}</div></td><td>{{ $listedQuote->status->label() }}</td></tr>
                @empty
                    <tr><td class="empty">No quotation is referred.</td></tr>
                @endforelse
            </tbody></table></div>
        </section>
    </div>

    @include('sales-coach.panel')

    <div class="grid grid-2">
        <section class="card">
            <div class="card-pad"><h2>My tasks</h2></div>
            @include('partials.task-table', ['tasks' => $myTasks])
        </section>
        <section class="card">
            <div class="card-pad"><h2>Overdue tasks</h2><p class="muted">Follow-ups that are already overdue.</p></div>
            @include('partials.task-table', ['tasks' => $overdueTasks])
        </section>
    </div>

    <section class="card">
        <div class="card-pad"><h2>Quotations awaiting follow-up</h2></div>
        <div class="table-wrap"><table>
            <thead><tr><th>Quotation</th><th>Underwriter</th><th>Sent</th><th>Days waiting</th><th>Follow-up</th><th>Status</th></tr></thead>
            <tbody>
                @forelse ($outstandingSubmissions as $submission)
                    <tr>
                        <td>@if ($submission->quotation)<a href="{{ route('quotations.show', ['quotation' => $submission->quotation, 'section' => 'submissions']) }}">{{ $submission->quotation->reference }}</a>@endif<div class="muted">{{ $submission->quotation?->customer?->display_name }}</div></td>
                        <td>{{ $submission->organisation?->name }}</td>
                        <td>{{ $submission->submitted_on ? uk_date($submission->submitted_on) : 'Not recorded' }}</td>
                        <td>{{ $submission->daysWaiting() ?? '—' }}</td>
                        <td>{{ $submission->follow_up_on ? uk_date($submission->follow_up_on) : 'Not set' }}</td>
                        <td><span class="badge">{{ $submission->status->label() }}</span></td>
                    </tr>
                @empty
                    <tr><td class="empty" colspan="6">No underwriter submission is awaiting a reply.</td></tr>
                @endforelse
            </tbody>
        </table></div>
    </section>

    <div class="grid grid-2">
        <section class="card">
            <div class="card-pad"><h2>Recent quotations</h2></div>
            <div class="table-wrap"><table><tbody>
                @forelse ($recentQuotations as $listedQuote)
                    <tr><td><a href="{{ route('quotations.show', $listedQuote) }}">{{ $listedQuote->reference }}</a><div class="muted">{{ $listedQuote->customer?->display_name ?? 'Not yet provided' }} · {{ $listedQuote->product?->name ?? 'Product not recorded' }}</div></td><td>{{ $listedQuote->status->label() }}</td></tr>
                @empty
                    <tr><td class="empty">No quotations yet.</td></tr>
                @endforelse
            </tbody></table></div>
        </section>
        <section class="card">
            <div class="card-pad"><h2>Recent customers</h2><a href="{{ route('customers.index') }}">View all customers</a></div>
            <div class="table-wrap"><table><tbody>
                @forelse ($recentCustomers as $customer)
                    <tr><td><a href="{{ route('customers.show', $customer) }}">{{ $customer->display_name }}</a><div class="muted">{{ $customer->reference }}</div></td><td>{{ $customer->type->label() }}</td></tr>
                @empty
                    <tr><td class="empty">No customers yet.</td></tr>
                @endforelse
            </tbody></table></div>
        </section>
    </div>

    <section class="card">
        <div class="card-pad"><h2>Upcoming renewals</h2></div>
        <div class="table-wrap"><table><tbody>
            @forelse ($upcomingRenewals as $renewal)
                <tr>
                    <td><a href="{{ route('policies.show', $renewal->policy) }}">{{ $renewal->policy->policy_number }}</a><div class="muted">{{ $renewal->policy->customer->display_name }}</div></td>
                    <td>{{ uk_date($renewal->renewal_date) }}</td>
                    <td><span class="badge">{{ $renewal->status->label() }}</span></td>
                </tr>
            @empty
                <tr><td class="empty">No upcoming renewals.</td></tr>
            @endforelse
        </tbody></table></div>
    </section>

    @if ($manager)
        <section class="card card-pad">
            <h2>Broker performance</h2>
            <p>These counts come from records for the selected broker. A rate is withheld until five quotations have left draft.</p>
            @forelse ($manager['volumes'] as $status => $total)
                <p>{{ is_object($status) ? $status->label() : \Illuminate\Support\Str::headline((string) $status) }}: {{ (int) $total }}.</p>
            @empty
                <p>No quotation volume is recorded.</p>
            @endforelse
            @if ($manager['conversion'] === null)
                <p>Conversion is not shown. Fewer than five quotations have left draft.</p>
            @else
                <p>Conversion: {{ $manager['conversion'] }}% of completed quotations.</p>
            @endif
            <p>Written premium: {{ money($manager['premium']) }}.</p>
        </section>
        <div class="ops-grid">
            <section class="card card-pad">
                <h2>Insurer performance</h2>
                @forelse ($manager['insurers'] as $name => $total)
                    <p>{{ $name }}: {{ (int) $total }} {{ (int) $total === 1 ? 'policy' : 'policies' }}.</p>
                @empty
                    <p>No policy is stored, so there is no insurer distribution.</p>
                @endforelse
                <p>{{ $manager['responses']['responses'] }} genuine provider responses are stored. Fixtures and mocks are excluded.</p>
                <a href="{{ route('intelligence.index', ['section' => 'insurers']) }}">Open Eòlas Intelligence</a>
            </section>
            <section class="card card-pad">
                <h2>Agent performance</h2>
                @forelse ($manager['agents'] as $agent)
                    <p>{{ $agent['name'] }}: {{ $agent['total'] }} {{ $agent['total'] === 1 ? 'quotation' : 'quotations' }}.</p>
                @empty
                    <p>No quotation is assigned to an agent.</p>
                @endforelse
            </section>
        </div>
    @endif
@endsection

@extends('layouts.app')
@section('content')
    <div class="insight-desk">
    <header class="page-header">
        <div>
            <h1>Quote Recovery</h1>
            <p>Unsold quotations that can be worked. Estimated revenue is labelled as an estimate. An old insurer price is not treated as still available.</p>
        </div>
    </header>
    @if (session('status'))<p class="quote-save" role="status">{{ session('status') }}</p>@endif
    <section class="intel-kpis">
        <article class="card"><p>Open opportunities</p><strong>{{ $total }}</strong></article>
        <article class="card"><p>Potential revenue</p><strong>{{ $estimated_count === 0 ? 'Not estimated' : \App\Support\Money::format((string) $estimated) }}</strong><span>Estimate from {{ $estimated_count }} opportunities with a recorded basis.</span></article>
    </section>
    <form method="get" class="insight-filters">
        <label>Status
            <select name="status"><option value="">Open and closed</option>@foreach ($statuses as $status)<option value="{{ $status->value }}" @selected($filter === $status->value)>{{ $status->label() }}</option>@endforeach</select>
        </label>
        <button class="btn btn-primary" type="submit">Filter</button>
    </form>
    <section class="insight-list">
        @forelse ($rows as $row)
            <article class="insight-opportunity">
                <header>
                    <h2><a href="{{ route('quotations.show', $row->quotation) }}">{{ $row->quotation?->reference }}</a></h2>
                    <span class="status-pill">{{ $row->status->label() }}</span>
                </header>
                <p>{{ $row->quotation?->product?->name ?? 'Product not recorded' }} · {{ $row->quotation?->currentSelection?->insurer_name ?? 'No selected insurer' }} · {{ $row->lostReason?->reason?->label() ?? 'No lost reason' }}</p>
                <p class="insight-meta">Agent: {{ $row->assignee?->name ?? 'Unassigned' }}. Last contact: {{ $row->last_contact_at?->timezone(config('eolas.display_timezone'))->format('d/m/Y H:i') ?? 'Not recorded' }}.</p>
                <p>Next: {{ $row->next_action }}</p>
                <p>Estimated revenue: {{ $row->estimated_revenue === null ? 'Not estimated' : \App\Support\Money::format((string) $row->estimated_revenue) }}. {{ $row->estimate_basis }}</p>
                @if ($row->requote_required)<p class="insight-note">Fresh insurer rating is required. {{ $row->requote_reason }}</p>@endif
                <div class="insight-actions">
                    @if ($canAct)
                        <form method="post" action="{{ route('recovery.assign', $row) }}">@csrf
                            <select name="assigned_user_id" required>@foreach ($agents as $agent)<option value="{{ $agent->id }}" @selected($row->assigned_user_id === $agent->id)>{{ $agent->name }}</option>@endforeach</select>
                            <button class="btn" type="submit">Assign</button>
                        </form>
                        <form method="post" action="{{ route('recovery.task', $row) }}">@csrf<button class="btn" type="submit">Create task</button></form>
                    @endif
                    <form method="post" action="{{ route('recovery.contact', $row) }}">@csrf
                        <input name="note" required maxlength="2000" placeholder="What was said. This does not send a message.">
                        <button class="btn" type="submit">Record contact</button>
                    </form>
                    <form method="post" action="{{ route('recovery.status', $row) }}">@csrf
                        <select name="status">@foreach ($statuses as $status)<option value="{{ $status->value }}">{{ $status->label() }}</option>@endforeach</select>
                        <button class="btn" type="submit">Update status</button>
                    </form>
                    @if (auth()->user()->hasPermission('ai.use'))
                        <a class="btn" href="{{ route('quotations.show', $row->quotation) }}">Open and draft a follow-up</a>
                    @endif
                    <a class="btn" href="{{ route('quotations.show', ['quotation' => $row->quotation, 'section' => 'results']) }}">Requote in the normal workflow</a>
                </div>
            </article>
        @empty
            <p class="insight-empty">No recovery opportunities are stored for this brokerage.</p>
        @endforelse
        {{ $rows->links() }}
    </section>
    </div>
@endsection

@extends('layouts.app')
@section('content')
    @php
        $outstanding = (int) ($scope['quotations_outstanding'] ?? 0);
        $overdue = (int) ($scope['overdue_tasks'] ?? 0);
        $renewals = (int) ($scope['renewals_within_30_days'] ?? 0);
        $prompts = [
            'Which quotations are outstanding today?',
            'Which quotations are approaching their start date?',
            'What is our current quote-to-sale conversion ratio?',
        ];
    @endphp
    <div class="ask-desk">
        <header class="page-header">
            <div>
                <h1>Ask Eòlas <x-info-tip>A reply uses the records stored for this brand. It does not issue a policy, change a price, take a payment, or send a message.</x-info-tip></h1>
                <p class="ask-subtitle">Questions for <strong>{{ $currentBrand->name }}</strong>. <span class="chip">Permission-scoped counts</span></p>
            </div>
            <form method="post" action="{{ route('ai.clear') }}">
                @csrf
                <button class="btn btn-secondary" type="submit">Clear thread</button>
            </form>
        </header>

        <div class="ask-grid">
            <div class="ask-column">
                <section class="card ask-composer" aria-label="Ask a question">
                    <form method="post" action="{{ route('ai.store') }}">
                        @csrf
                        <label class="ask-label" for="prompt">Question</label>
                        <div class="ask-row">
                            <input id="prompt" class="ask-input" name="prompt" value="{{ old('prompt') }}" placeholder="Ask about outstanding quotes, tasks, renewals, or broker agreements..." required>
                            <button class="btn btn-primary" type="submit">Ask</button>
                        </div>
                    </form>
                    <div class="ask-pills">
                        @foreach ($prompts as $prompt)
                            <button class="ask-pill" type="button" data-ask-prompt="{{ $prompt }}">{{ $prompt }}</button>
                        @endforeach
                    </div>
                </section>

                <div class="ask-thread">
                    @forelse ($conversations->reverse() as $conversation)
                        @foreach ($conversation->messages as $message)
                            @if ($message->role === 'user')
                                <div class="ask-user">{{ $message->content }}</div>
                            @else
                                @php
                                    $preview = is_array($message->metadata['transmission_preview'] ?? null) ? $message->metadata['transmission_preview'] : null;
                                    $work = is_array($preview['work'] ?? null) ? $preview['work'] : [];
                                    $commercial = is_array($preview['commercial'] ?? null) ? $preview['commercial'] : null;
                                    $sent = (bool) ($message->metadata['transmission_sent'] ?? false);
                                @endphp
                                <article class="card ask-reply" aria-label="Eòlas assistant response">
                                    <div class="ask-reply-head">
                                        <strong>Eòlas Assistant · {{ $currentBrand->name }}</strong>
                                        @if ($work !== [])
                                            <span class="ask-chips">
                                                <span class="chip">{{ (int) ($work['quotations_outstanding'] ?? 0) }} outstanding quotes</span>
                                                <span class="chip">{{ (int) ($work['overdue_tasks'] ?? 0) }} overdue tasks</span>
                                            </span>
                                        @endif
                                    </div>
                                    <div class="ask-reply-body">
                                        <p class="ask-summary">{{ $message->content }}</p>
                                        @if ($work !== [])
                                            <div class="ask-metrics">
                                                <section>
                                                    <h3>Quotations &amp; pipeline</h3>
                                                    <p><span>Outstanding quotations</span><strong @class(['is-attention' => (int) ($work['quotations_outstanding'] ?? 0) > 0])>{{ (int) ($work['quotations_outstanding'] ?? 0) }}</strong></p>
                                                    <p><span>Approaching start date</span><strong @class(['is-attention' => (int) ($work['quotations_approaching_start'] ?? 0) > 0])>{{ (int) ($work['quotations_approaching_start'] ?? 0) }}</strong></p>
                                                    <p><span>Underwriter replies due</span><strong>{{ (int) ($work['underwriter_replies_outstanding'] ?? 0) }}</strong></p>
                                                    <p><span>Open referrals</span><strong>{{ (int) ($work['open_referrals'] ?? 0) }}</strong></p>
                                                    @if (is_array($commercial))
                                                        <p><span>Quotes (excl. demo)</span><strong>{{ (int) ($commercial['quotations'] ?? 0) }}</strong></p>
                                                    @endif
                                                </section>
                                                <section>
                                                    <h3>Tasks &amp; policies</h3>
                                                    <p><span>Open tasks</span><strong @class(['is-attention' => (int) ($work['open_tasks'] ?? 0) > 0])>{{ (int) ($work['open_tasks'] ?? 0) }}</strong></p>
                                                    <p><span>Overdue tasks</span><strong @class(['is-danger' => (int) ($work['overdue_tasks'] ?? 0) > 0])>{{ (int) ($work['overdue_tasks'] ?? 0) }}</strong></p>
                                                    <p><span>Renewals within 30 days</span><strong>{{ (int) ($work['renewals_within_30_days'] ?? 0) }}</strong></p>
                                                    @foreach (is_array($commercial['insurers_by_policies'] ?? null) ? $commercial['insurers_by_policies'] : [] as $row)
                                                        @if (is_array($row))
                                                            <p><span>{{ $row['insurer'] ?? 'Not recorded' }} policies</span><strong>{{ (int) ($row['policies'] ?? 0) }}</strong></p>
                                                        @endif
                                                    @endforeach
                                                </section>
                                                <section>
                                                    <h3>Conversion &amp; governance</h3>
                                                    @if (is_array($commercial))
                                                        <p><span>Completed converted</span><strong>{{ (int) ($commercial['converted'] ?? 0) }} of {{ (int) ($commercial['completed'] ?? 0) }}</strong></p>
                                                        <p><span>Quote to sale (stored)</span><strong>{{ $commercial['quote_to_sale'] === null ? 'Withheld' : $commercial['quote_to_sale'].'%' }}</strong></p>
                                                        <p><span>Agreements awaiting approval</span><strong>{{ (int) ($commercial['agreements_awaiting_approval'] ?? 0) }}</strong></p>
                                                        <p><span>Agreements expiring (30d)</span><strong>{{ (int) ($commercial['agreements_expiring'] ?? 0) }}</strong></p>
                                                        <p><span>Commercial rules pending</span><strong>{{ (int) ($commercial['rules_awaiting_approval'] ?? 0) }}</strong></p>
                                                    @else
                                                        <p class="ask-withheld">Insurer, conversion and agreement figures stay in the command centre for roles that can view it.</p>
                                                    @endif
                                                </section>
                                            </div>
                                            <div class="ask-brief">
                                                <span class="chip">{{ $sent ? 'Briefing sent' : 'Briefing not sent' }}</span>
                                                <span>{{ $sent ? 'This de-identified packet was sent.' : 'Operational briefings are awaiting approval.' }}</span>
                                                <button class="btn btn-secondary" type="button" data-ask-brief>What would be sent</button>
                                                <div class="ask-brief-preview" hidden>
                                                    <pre>{{ json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                                                </div>
                                            </div>
                                        @endif
                                        @foreach ($conversation->proposedActions as $action)
                                            <p><span class="badge badge-danger">{{ $action->status->label() }}</span> {{ $action->action_type }} — {{ $action->decision_note }}</p>
                                            @if ($action->status === App\Enums\AiProposedActionStatus::Proposed)
                                                <form method="post" action="{{ route('ai.actions.confirm', $action) }}">
                                                    @csrf
                                                    <button class="btn" type="submit">Confirm {{ str_replace('_', ' ', $action->action_type) }}</button>
                                                </form>
                                            @endif
                                        @endforeach
                                    </div>
                                </article>
                            @endif
                        @endforeach
                    @empty
                        <p class="ask-empty">Ask a question to see a briefing from the records stored for {{ $currentBrand->name }}.</p>
                    @endforelse
                </div>
            </div>

            <aside class="ask-rail">
                <section class="card ask-rail-card">
                    <h2>Active scope</h2>
                    <p>Responses reflect stored records in Eòlas for <strong>{{ $currentBrand->name }}</strong> matching your permissions. Ask Eòlas summarizes stored counts and does not invent or predict rates.</p>
                </section>
                <section class="card ask-rail-card">
                    <h2>Inspect the records</h2>
                    <p>Open the lists the briefing counts.</p>
                    <div class="ask-links">
                        @if (auth()->user()->hasPermission('quotes.view'))
                            <a href="{{ route('quotations.index') }}">Quotes &amp; Sales ({{ $outstanding }} outstanding)<span>→</span></a>
                        @endif
                        @if (auth()->user()->hasPermission('tasks.view'))
                            <a href="{{ route('tasks.index') }}">My Tasks ({{ $overdue }} overdue)<span>→</span></a>
                        @endif
                        @if (auth()->user()->hasPermission('intelligence.view'))
                            <a href="{{ route('intelligence.index') }}">Eòlas Intelligence<span>→</span></a>
                        @endif
                        @if (auth()->user()->hasPermission('renewals.view'))
                            <a href="{{ route('renewals.index') }}">Renewals ({{ $renewals }} due)<span>→</span></a>
                        @endif
                    </div>
                </section>
            </aside>
        </div>
    </div>
    <script>
        document.querySelectorAll('[data-ask-prompt]').forEach((button) => {
            button.addEventListener('click', () => {
                const input = document.getElementById('prompt');
                if (!input) {
                    return;
                }
                input.value = button.dataset.askPrompt || '';
                input.focus();
            });
        });
        document.querySelectorAll('[data-ask-brief]').forEach((button) => {
            button.addEventListener('click', () => {
                const preview = button.parentElement?.querySelector('.ask-brief-preview');
                if (!preview) {
                    return;
                }
                const open = preview.hasAttribute('hidden');
                preview.toggleAttribute('hidden', !open);
                button.textContent = open ? 'Hide briefing preview' : 'What would be sent';
            });
        });
    </script>
@endsection

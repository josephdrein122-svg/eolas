@extends('layouts.app')
@php
    $zone = config('eolas.display_timezone', 'Europe/London');
    $enquiry = $task->underwriterSubmission ?: ($mailboxMessage->underwriterSubmission ?? null);
    $pack = $task->esignPack;
    $facts = is_array($pack?->snapshot['facts'] ?? null) ? $pack->snapshot['facts'] : [];
    $premiumConfirmed = ($facts['confirmed'] ?? false) === true;
@endphp
@section('content')
    @php
        $closed = in_array($task->status->value, ['completed', 'cancelled'], true);
        $urgent = in_array($task->priority->value, ['urgent', 'high'], true);
        $dueLabel = $task->due_at ? $task->due_at->timezone($zone)->format('d/m/Y H:i') : 'Not set';
        $relatedLabel = $task->quotation?->reference ?: ($task->policy?->policy_number ?: null);
        $noteCount = $task->notes->count();
    @endphp
    <div class="task-page">
        <div class="task-crumb">
            <div>
                <a class="task-back" href="{{ route('tasks.index') }}">← Back to My Tasks</a>
                <span> · {{ $enquiry ? 'Underwriter follow-up' : ($pack ? 'Policy setup' : 'Task') }}</span>
            </div>
            @if ($task->customer?->reference)
                <span>Customer ref: <strong>{{ $task->customer->reference }}</strong></span>
            @endif
        </div>

        <section class="task-hero" aria-label="Task overview">
            <div class="task-hero-top">
                <div>
                    <div class="task-kicker">{{ $enquiry ? 'Underwriter follow-up' : ($pack ? 'Policy setup' : 'Task') }}</div>
                    <div class="task-title-row">
                        <h1>{{ $task->title }} <x-info-tip>Update the status when the work is done.</x-info-tip></h1>
                        @if ($task->status->value === 'completed')
                            <span class="task-chip task-chip-done"><span class="task-dot task-dot-green"></span>Completed</span>
                        @elseif ($task->isOverdue())
                            <span class="task-chip task-chip-overdue"><span class="task-dot task-dot-red"></span>Overdue</span>
                        @else
                            <span class="task-chip"><span class="task-dot task-dot-slate"></span>{{ $task->status->label() }}</span>
                        @endif
                        <span @class(['task-chip', 'task-chip-urgent' => $urgent])><span @class(['task-dot', 'task-dot-amber' => $urgent, 'task-dot-slate' => ! $urgent])></span>{{ $task->priority->label() }} priority</span>
                    </div>
                </div>
                @can('update', $task)
                    @unless ($closed)
                        <form method="post" action="{{ route('tasks.status', $task) }}" onsubmit="return confirm('Mark this task complete?')">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="status" value="completed">
                            <button class="task-gradient" type="submit"><x-line-icon name="complete" /> Mark complete</button>
                        </form>
                    @endunless
                @endcan
            </div>
            <div class="task-summary">
                <div>
                    <div class="task-summary-label">Customer</div>
                    <div class="task-summary-value">@if ($task->customer)<a href="{{ route('customers.show', $task->customer) }}">{{ $task->customer->display_name }}</a>@else Not linked @endif</div>
                    <div class="task-summary-sub">{{ $task->customer?->reference ?: 'No customer reference' }}</div>
                </div>
                <div>
                    <div class="task-summary-label">Due</div>
                    <div class="task-summary-value">{{ $dueLabel }}</div>
                    <div class="task-summary-sub">Priority: {{ $task->priority->label() }}</div>
                </div>
                <div>
                    <div class="task-summary-label">Assigned agent</div>
                    <div class="task-summary-value">{{ $task->assignee?->name ?: 'Unassigned' }}</div>
                    <div class="task-summary-sub">{{ $task->team ? 'Team: '.$task->team->name : 'No team' }}</div>
                </div>
                <div>
                    <div class="task-summary-label">Related record</div>
                    <div class="task-summary-value">
                        @if ($task->quotation)
                            <a href="{{ route('quotations.show', $task->quotation) }}">{{ $task->quotation->reference }}</a>
                        @elseif ($relatedLabel)
                            {{ $relatedLabel }}
                        @else
                            Not linked
                        @endif
                    </div>
                    <div class="task-summary-sub">
                        @if ($task->quotation)
                            <a href="{{ route('quotations.show', $task->quotation) }}">Open quotation</a>
                        @else
                            No linked policy or quote
                        @endif
                    </div>
                </div>
            </div>
            @if (session('status'))
                <div class="task-toast" role="status">{{ session('status') }}</div>
            @endif
        </section>

        <div class="task-workspace">
            <div class="task-stack">
                <section class="task-card" aria-label="Task details">
                    <div class="task-card-head">
                        <h2>Task details</h2>
                        @if ($task->team)
                            <span class="task-chip"><span class="task-dot task-dot-slate"></span>{{ $task->team->name }}</span>
                        @endif
                    </div>
                    <div class="task-kv">
                        <div class="task-kv-row"><span>Related record</span><strong>@if ($task->quotation)<a href="{{ route('quotations.show', $task->quotation) }}">{{ $task->quotation->reference }}</a>@else Not linked @endif</strong></div>
                        <div class="task-kv-row"><span>Customer</span><strong>@if ($task->customer)<a href="{{ route('customers.show', $task->customer) }}">{{ $task->customer->display_name }}</a>@else Not linked @endif</strong></div>
                        @if ($task->customer?->reference)
                            <div class="task-kv-row"><span>Customer reference</span><strong>{{ $task->customer->reference }}</strong></div>
                        @endif
                        <div class="task-kv-row"><span>Assigned agent</span><strong>{{ $task->assignee?->name ?: 'Unassigned' }}</strong></div>
                        @if ($task->team)
                            <div class="task-kv-row"><span>Team</span><strong>{{ $task->team->name }}</strong></div>
                        @endif
                        <div class="task-kv-row"><span>Due</span><strong>{{ $dueLabel }}</strong></div>
                        <div class="task-kv-row"><span>Priority</span><strong>{{ $task->priority->label() }}</strong></div>
                        @if ($enquiry)
                            <div class="task-kv-row"><span>Underwriter</span><strong>{{ $enquiry->organisation?->name ?: 'Not recorded' }}</strong></div>
                            <div class="task-kv-row"><span>Recipient</span><strong>{{ $enquiry->contact?->email ?: 'Not recorded' }}</strong></div>
                        @endif
                        @if (! empty($mailboxMessage))
                            <div class="task-kv-row"><span>Incoming email</span><strong><a href="{{ route('integrations.microsoft.message', $mailboxMessage) }}">{{ $mailboxMessage->subject ?: 'Open email' }}</a></strong></div>
                            <div class="task-kv-row"><span>Sender</span><strong>{{ $mailboxMessage->from_address ?: 'No address' }}</strong></div>
                            <div class="task-kv-row"><span>Received</span><strong>{{ $mailboxMessage->received_at ? uk_datetime($mailboxMessage->received_at) : 'Not recorded' }}</strong></div>
                            @if ($mailboxMessage->responseExtraction)
                                <div class="task-kv-row"><span>Extraction</span><strong>{{ $mailboxMessage->responseExtraction->status->label() }}</strong></div>
                                @if ($mailboxMessage->responseExtraction->decision)
                                    <div class="task-kv-row"><span>Decision</span><strong>{{ ['quoted' => 'Quoted', 'declined' => 'Declined', 'referred' => 'Referred', 'information_requested' => 'More information requested'][$mailboxMessage->responseExtraction->decision] ?? $mailboxMessage->responseExtraction->decision }}</strong></div>
                                @endif
                            @endif
                            @if ($mailboxMessage->match_status === 'manual' || ! $mailboxMessage->senderIsVerified())
                                <div class="task-kv-row"><span>Sender check</span><strong>Sender not recognised — check the original email before accepting.</strong></div>
                            @endif
                        @endif
                        @if ($pack)
                            <div class="task-kv-row"><span>Insurer</span><strong>{{ $premiumConfirmed && filled($facts['insurer'] ?? null) ? $facts['insurer'] : 'Not confirmed' }}</strong></div>
                            <div class="task-kv-row"><span>Quoted premium</span><strong>{{ $premiumConfirmed && filled($facts['premium'] ?? null) ? $facts['premium'] : 'Not confirmed' }}</strong></div>
                            <div class="task-kv-row"><span>Accepted</span><strong>{{ uk_datetime($pack->signed_at) }}</strong></div>
                            <div class="task-kv-row"><span>Pack version</span><strong>{{ $pack->reference }} · version {{ $pack->version_number }}</strong></div>
                            @if ($pack->signed_document_id)
                                <div class="task-kv-row"><span>Signed acceptance</span><strong><a href="{{ route('documents.download', $pack->signed_document_id) }}">Signed Insurance Proposal Acceptance</a></strong></div>
                            @endif
                        @endif
                    </div>
                    <div class="task-description">
                        <div class="task-description-label">Description</div>
                        <p>{{ $task->description ?: 'No description.' }}</p>
                    </div>
                </section>

                @can('update', $task)
                    @unless ($closed)
                        <div class="task-controls">
                            <section class="task-card" aria-label="Reschedule">
                                <div class="task-card-head"><h2>Reschedule</h2></div>
                                <form method="post" action="{{ route('tasks.reschedule', $task) }}">
                                    @csrf
                                    @method('PATCH')
                                    <label class="task-field" for="due_on">Due date</label>
                                    <input id="due_on" class="task-input" type="date" name="due_on" value="{{ $task->due_at?->timezone($zone)->toDateString() }}" required>
                                    <div class="task-actions-row">
                                        <button class="task-gradient task-gradient-sm" type="submit"><x-line-icon name="calendar" /> Save date</button>
                                    </div>
                                </form>
                            </section>
                            @if ($agents->isNotEmpty())
                                <section class="task-card" aria-label="Reassign">
                                    <div class="task-card-head"><h2>Reassign</h2></div>
                                    <form method="post" action="{{ route('tasks.reassign', $task) }}" onsubmit="return confirm('Reassign this task?')">
                                        @csrf
                                        @method('PATCH')
                                        <label class="task-field" for="assigned_user_id">Assigned agent</label>
                                        <select id="assigned_user_id" class="task-input" name="assigned_user_id">
                                            @foreach ($agents as $agent)
                                                <option value="{{ $agent->id }}" @selected($agent->id === $task->assigned_user_id)>{{ $agent->name }}</option>
                                            @endforeach
                                        </select>
                                        <div class="task-actions-row">
                                            <button class="task-gradient task-gradient-sm" type="submit"><x-line-icon name="reassign" /> Save</button>
                                        </div>
                                    </form>
                                </section>
                            @endif
                        </div>
                    @endunless
                @endcan
            </div>

            <div class="task-stack">
                <section class="task-card" aria-label="Notes">
                    <div class="task-card-head">
                        <h2>Notes</h2>
                        <span class="task-chip"><span class="task-dot {{ $noteCount > 0 ? 'task-dot-green' : 'task-dot-slate' }}"></span>{{ $noteCount }} {{ $noteCount === 1 ? 'note' : 'notes' }}</span>
                    </div>
                    @forelse ($task->notes as $note)
                        <div class="task-note">
                            <div>{{ $note->body }}</div>
                            <div class="task-note-meta">{{ $note->author?->name ?: 'Agent' }} · Recorded {{ uk_datetime($note->created_at) }}</div>
                        </div>
                    @empty
                        <p class="task-notes-empty">No notes yet.</p>
                    @endforelse
                    @can('update', $task)
                        <p class="task-note-lock">Recorded {{ uk_datetime(now()) }}. This time is saved with the note and cannot be changed.</p>
                        <form method="post" action="{{ route('tasks.note', $task) }}">
                            @csrf
                            <label class="task-field" for="body">Add a note</label>
                            <textarea id="body" class="task-input" name="body" rows="4" maxlength="2000" required placeholder="Write a note for this task..."></textarea>
                            <div class="task-actions-row">
                                <button class="task-gradient task-gradient-sm" type="submit"><x-line-icon name="note" /> Add note</button>
                            </div>
                        </form>
                    @endcan
                    @if ($enquiry)
                        <div class="task-description">
                            <div class="task-description-label">Linked enquiry</div>
                            <p>{{ $enquiry->organisation?->name }} · {{ $enquiry->status->label() }}</p>
                            @if ($enquiry->subject)
                                <p>{{ $enquiry->subject }}</p>
                            @endif
                            @if ($task->quotation)
                                <a class="task-back" href="{{ route('quotations.show', $task->quotation) }}">View underwriter enquiry</a>
                            @endif
                        </div>
                    @endif
                </section>
            </div>
        </div>
    </div>
@endsection

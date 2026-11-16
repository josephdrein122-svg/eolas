@extends('layouts.app')
@section('content')
    @php
        $enabledAssistants = 0;
        $availableAssistants = 0;
        foreach ($assistants as $assistant) {
            if (! empty($assistant['implemented'])) {
                $availableAssistants++;
            }
            if (! empty($assistant['enabled']) && ! empty($assistant['implemented'])) {
                $enabledAssistants++;
            }
        }
    @endphp
    <section class="ai-hub-page">
    <section class="card ai-hub-hero">
        <div class="ai-hub-hero-copy">
            <p class="ai-hub-eyebrow">{{ $currentBrand->name }} · Operator platform</p>
            <h1>AI Hub</h1>
            <p>Turn assistants on or off for {{ $currentBrand->name }}. The team only sees an assistant that is enabled. Saving an instruction does not contact a model.</p>
        </div>
        <div class="ai-hub-stats">
            <article><span>Enabled</span><strong>{{ $enabledAssistants }}</strong><em>Workflows on</em></article>
            <article><span>Available to you</span><strong>{{ $availableAssistants }}</strong><em>Ready to ask</em></article>
            <article><span>Queries</span><strong>{{ $usage }}</strong><em>Questions recorded</em></article>
            <article><span>AI engine</span><strong>{{ $enabledAssistants > 0 ? 'Live' : 'Off' }}</strong><em>{{ $enabledAssistants > 0 ? 'Assistants ready' : 'None enabled' }}</em></article>
        </div>
    </section>
    <div class="ai-hub-tabs" role="tablist" aria-label="AI Hub">
        <button class="ai-hub-tab is-active" type="button" data-ai-hub-tab="workspace">Operator control</button>
        <button class="ai-hub-tab" type="button" data-ai-hub-tab="management">Management</button>
    </div>
    @if ($canManage)
        <article class="stripe-card ai-hub-control-note"><div class="stripe-card-body"><p><strong>You control what runs.</strong> Turn an assistant on or off for this broker. A withdrawn assistant cannot be asked. Saving an instruction does not contact a model.</p></div></article>
    @else
        <article class="stripe-card ai-hub-control-note"><div class="stripe-card-body"><p><strong>View only.</strong> Ask someone who manages this broker to enable or disable an assistant.</p></div></article>
    @endif
    <div class="ai-hub-control-grid" data-ai-hub-panel="workspace">
    @foreach ($assistants as $assistant)
        <article @class(['ai-hub-control-card', 'is-on' => $assistant['enabled'] && $assistant['implemented'], 'is-planned' => ! $assistant['implemented']])>
            <div class="ai-hub-control-card-head">
                <img class="nav-icon nav-icon--img" src="{{ asset('brand/aonad-icons/start.svg') }}" alt="" width="20" height="20">
                <div>
                    <h2>{{ $assistant['name'] }}</h2>
                    <p>{{ $assistant['description'] }}</p>
                </div>
            </div>
            <div class="ai-hub-control-card-meta">
                <span @class([
                    'ai-status-planned' => ! $assistant['implemented'],
                    'ai-status-partial' => $assistant['implemented'] && $assistant['status'] === 'draft',
                    'ai-status-live' => $assistant['implemented'] && $assistant['enabled'] && $assistant['status'] === 'published',
                ])>{{ ! $assistant['implemented'] ? 'Unavailable' : ($assistant['status'] === 'published' ? ($assistant['enabled'] ? 'On' : 'Off') : ucfirst($assistant['status'])) }}</span>
                <span class="ai-hub-control-usage">Version {{ $assistant['version'] }}</span>
            </div>
            @if ($canManage)
                <form method="post" action="{{ route('ai.hub.update', $assistant['key']) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="name" value="{{ $assistant['name'] }}">
                    <input type="hidden" name="description" value="{{ $assistant['description'] }}">
                    <input type="hidden" name="instructions" value="{{ $assistant['instructions'] }}">
                    <input type="hidden" name="status" value="{{ $assistant['status'] }}">
                    @foreach ($assistant['roles'] as $role)
                        <input type="hidden" name="roles[]" value="{{ $role }}">
                    @endforeach
                    @foreach ($assistant['sources'] as $source)
                        <input type="hidden" name="sources[]" value="{{ $source }}">
                    @endforeach
                    <input type="hidden" name="enabled" value="{{ $assistant['enabled'] ? '0' : '1' }}">
                    <button class="ai-switch {{ $assistant['enabled'] ? 'is-on' : '' }}" type="submit" aria-pressed="{{ $assistant['enabled'] ? 'true' : 'false' }}"><i aria-hidden="true"></i>{{ $assistant['enabled'] ? 'On' : 'Off' }}</button>
                </form>
                @if ($assistant['implemented'])
                    <form method="post" action="{{ route('ai.hub.test', $assistant['key']) }}">
                        @csrf
                        <label class="sr-only" for="try-{{ $assistant['key'] }}">Test question</label>
                        <input id="try-{{ $assistant['key'] }}" name="prompt" required maxlength="500" placeholder="Ask a test question">
                        <button class="btn" type="submit">Try it</button>
                    </form>
                @else
                    <p>Not available until this workflow is built.</p>
                @endif
                <button class="btn" type="button" data-open-dialog="assistant-{{ $assistant['key'] }}">Edit</button>
                <dialog id="assistant-{{ $assistant['key'] }}" class="assistant-dialog user-modal">
                    <form method="post" action="{{ route('ai.hub.update', $assistant['key']) }}">
                        @csrf
                        @method('PUT')
                        <div class="user-modal-head">
                            <div>
                                <h2>Edit — {{ $assistant['name'] }}</h2>
                                <p>Teach this assistant how to answer for this broker. Saving does not contact a model.</p>
                            </div>
                            <button class="btn" type="button" data-close-dialog>Cancel</button>
                        </div>
                        <div class="user-modal-body">
                            <div class="field"><label>Name</label><input name="name" value="{{ $assistant['name'] }}" required></div>
                            <div class="field"><label>Description</label><input name="description" value="{{ $assistant['description'] }}" required></div>
                            <div class="field"><label>Status</label>
                                <select name="status">
                                    @foreach (['draft' => 'Draft', 'published' => 'Published', 'withdrawn' => 'Withdrawn'] as $value => $label)
                                        <option value="{{ $value }}" @selected($assistant['status'] === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field"><label>Instruction</label><textarea name="instructions" rows="4" required>{{ $assistant['instructions'] }}</textarea></div>
                            <fieldset>
                                <legend>Roles</legend>
                                @foreach (['ai.use' => 'Ask Eòlas', 'intelligence.view' => 'Intelligence', 'underwriters.view' => 'Underwriting', 'renewals.view' => 'Renewals'] as $permission => $label)
                                    <label><input type="checkbox" name="roles[]" value="{{ $permission }}" @checked(in_array($permission, $assistant['roles'], true))> {{ $label }}</label>
                                @endforeach
                            </fieldset>
                            <fieldset>
                                <legend>Data sources</legend>
                                @foreach (['approved_guidance' => 'Approved guidance', 'broker_counts' => 'Broker counts', 'quotation' => 'Open quotation', 'underwriter_replies' => 'Verified underwriter replies', 'renewals' => 'Renewals'] as $source => $label)
                                    <label><input type="checkbox" name="sources[]" value="{{ $source }}" @checked(in_array($source, $assistant['sources'], true))> {{ $label }}</label>
                                @endforeach
                            </fieldset>
                            <label><input type="checkbox" name="enabled" value="1" @checked($assistant['enabled'])> Enabled for this broker</label>
                        </div>
                        <div class="user-modal-foot">
                            <button class="btn" type="button" data-close-dialog>Cancel</button>
                            <button class="btn btn-primary" type="submit">Save assistant</button>
                        </div>
                    </form>
                </dialog>
            @endif
        </article>
    @endforeach
    </div>
    <script>
        document.querySelectorAll('[data-open-dialog]').forEach((button) => {
            button.addEventListener('click', () => document.getElementById(button.dataset.openDialog)?.showModal());
        });
        document.querySelectorAll('[data-close-dialog]').forEach((button) => {
            button.addEventListener('click', () => button.closest('dialog')?.close());
        });
        document.querySelectorAll('[data-ai-hub-tab]').forEach((tab) => {
            tab.addEventListener('click', () => {
                document.querySelectorAll('[data-ai-hub-tab]').forEach((item) => item.classList.remove('is-active'));
                tab.classList.add('is-active');
                document.querySelectorAll('[data-ai-hub-panel]').forEach((panel) => {
                    panel.hidden = panel.dataset.aiHubPanel !== tab.dataset.aiHubTab;
                });
            });
        });
    </script>
    <section class="card card-pad ai-hub-management" data-ai-hub-panel="management" hidden>
        <h2>Management</h2>
        <h2>Approved guidance</h2>
        <p>Draft guidance is not used. Imported email is not added here.</p>
        @forelse ($knowledge as $article)
            <article>
                <p><strong>{{ $article->title }}</strong> · {{ $article->status }}@if($article->source) · {{ $article->source }}@endif · version {{ $article->version }}</p>
                <p>{{ $article->body }}</p>
                @if ($canManage && $article->status === 'draft')
                    <form method="post" action="{{ route('ai.hub.knowledge.approve', $article) }}">@csrf<button class="btn" type="submit">Approve</button></form>
                @endif
                @if ($canManage && $article->status === 'published')
                    <form method="post" action="{{ route('ai.hub.knowledge.withdraw', $article) }}">@csrf<button class="btn" type="submit">Withdraw</button></form>
                @endif
            </article>
        @empty
            <p class="empty">No guidance is stored for this broker.</p>
        @endforelse
        {{ $knowledge->links() }}
        @if ($canManage)
            <form method="post" action="{{ route('ai.hub.knowledge.store') }}">
                @csrf
                <div class="field"><label>Title</label><input name="title" required></div>
                <div class="field"><label>Guidance</label><textarea name="body" rows="4" required></textarea></div>
                <div class="form-grid">
                    <div class="field"><label>Assistant</label><input name="assistant_key" placeholder="eolas"></div>
                    <div class="field"><label>Product</label><input name="product_code" placeholder="taxi"></div>
                    <div class="field"><label>Source</label><input name="source"></div>
                    <div class="field"><label>Effective from</label><input type="date" name="effective_from"></div>
                    <div class="field"><label>Effective until</label><input type="date" name="effective_until"></div>
                </div>
                <button class="btn btn-primary" type="submit">Save draft</button>
            </form>
        @endif
    </section>
    </section>
@endsection

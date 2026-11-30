@extends('layouts.app')
@section('content')
    <div class="work-desk">
        <header class="page-header">
            <div>
                <h1>Communications <x-info-tip>Messages recorded for this brand. Nothing is sent from this screen. Email, SMS and telephony providers are not connected. {{ $providers['email'] }}</x-info-tip></h1>
                <p>Communications for {{ $currentBrand->name }}.</p>
            </div>
        </header>
        <section class="work-kpis" aria-label="Communication summary">
            <a href="{{ route('communications.index') }}" @class(['is-selected' => $channel === ''])>
                <span>Conversations <i class="work-dot is-slate"></i></span>
                <strong>{{ $counts['total'] }}</strong>
            </a>
            <a href="{{ route('communications.index', ['channel' => 'email']) }}" @class(['is-selected' => $channel === 'email'])>
                <span>Email <i class="work-dot is-amber"></i></span>
                <strong>{{ $counts['email'] }}</strong>
            </a>
            <a href="{{ route('communications.index', ['channel' => 'phone']) }}" @class(['is-selected' => $channel === 'phone'])>
                <span>Telephone <i class="work-dot is-green"></i></span>
                <strong>{{ $counts['phone'] }}</strong>
            </a>
            <a href="{{ route('communications.index', ['channel' => 'sms']) }}" @class(['is-selected' => $channel === 'sms'])>
                <span>SMS <i class="work-dot is-red"></i></span>
                <strong>{{ $counts['sms'] }}</strong>
            </a>
        </section>
        <nav class="work-pills" aria-label="Communication filters">
            <a href="{{ route('communications.index') }}" @class(['active' => $channel === ''])>All</a>
            <a href="{{ route('communications.index', ['channel' => 'email']) }}" @class(['active' => $channel === 'email'])>Email</a>
            <a href="{{ route('communications.index', ['channel' => 'phone']) }}" @class(['active' => $channel === 'phone'])>Telephone</a>
            <a href="{{ route('communications.index', ['channel' => 'sms']) }}" @class(['active' => $channel === 'sms'])>SMS</a>
        </nav>
        <section class="work-list">
            @forelse ($conversations as $conversation)
                <article class="work-row">
                    <div class="work-main">
                        <h2>{{ $conversation->subject }}</h2>
                        <p>{{ $conversation->customer?->display_name ?: 'No customer' }}</p>
                    </div>
                    <div class="work-side">
                        <div class="work-chips">
                            <span>{{ $conversation->channel->label() }}</span>
                            <span>{{ $conversation->status }}</span>
                        </div>
                    </div>
                </article>
            @empty
                <p class="empty-state">No conversations yet.</p>
            @endforelse
        </section>
        {{ $conversations->links() }}
        <section class="work-block">
            <h2>Templates</h2>
            <div class="work-list">
                @forelse ($templates as $template)
                    <article class="work-row">
                        <div class="work-main">
                            <h3>{{ $template->name }}</h3>
                        </div>
                        <div class="work-chips">
                            <span>{{ $template->channel->label() }}</span>
                        </div>
                    </article>
                @empty
                    <p class="empty-state">No templates.</p>
                @endforelse
            </div>
        </section>
    </div>
@endsection
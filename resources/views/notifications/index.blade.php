@extends('layouts.app')
@section('content')
    <div class="work-desk">
        <header class="page-header">
            <div>
                <h1>Notifications <x-info-tip>Updates for your account.</x-info-tip></h1>
                <p>Recent updates.</p>
            </div>
            <form method="post" action="{{ route('notifications.read-all') }}">@csrf<button class="btn btn-primary" type="submit">Mark all read</button></form>
        </header>
        <section class="work-kpis" aria-label="Notification summary">
            <a href="{{ route('notifications.index') }}" @class(['is-selected' => $status === ''])>
                <span>All <i class="work-dot is-slate"></i></span>
                <strong>{{ $counts['all'] }}</strong>
            </a>
            <a href="{{ route('notifications.index', ['status' => 'unread']) }}" @class(['is-selected' => $status === 'unread'])>
                <span>Unread <i class="work-dot is-amber"></i></span>
                <strong>{{ $counts['unread'] }}</strong>
            </a>
            <a href="{{ route('notifications.index', ['status' => 'read']) }}" @class(['is-selected' => $status === 'read'])>
                <span>Read <i class="work-dot is-green"></i></span>
                <strong>{{ $counts['read'] }}</strong>
            </a>
        </section>
        <nav class="work-pills" aria-label="Notification filters">
            <a href="{{ route('notifications.index') }}" @class(['active' => $status === ''])>All</a>
            <a href="{{ route('notifications.index', ['status' => 'unread']) }}" @class(['active' => $status === 'unread'])>Unread</a>
            <a href="{{ route('notifications.index', ['status' => 'read']) }}" @class(['active' => $status === 'read'])>Read</a>
        </nav>
        <section class="work-list">
            @forelse ($notifications as $notification)
                <article class="work-row">
                    <div class="work-main">
                        <h2><a href="{{ route('notifications.open', $notification->id) }}">{{ $notification->data['title'] ?? 'Notification' }}</a></h2>
                        <p>{{ $notification->data['body'] ?? '' }}</p>
                    </div>
                    <div class="work-side">
                        <div class="work-chips">
                            <span>{{ uk_datetime($notification->created_at) }}</span>
                            <span><i @class(['work-dot', 'is-amber' => ! $notification->read_at, 'is-green' => (bool) $notification->read_at])></i>{{ $notification->read_at ? 'Read' : 'Unread' }}</span>
                        </div>
                        <div class="work-icons">
                            <a class="icon-btn" data-action="open" data-tooltip="Open" href="{{ route('notifications.open', $notification->id) }}" aria-label="Open"><x-line-icon name="open" /><span class="sr-only">Open</span></a>
                            @unless ($notification->read_at)
                                <form method="post" action="{{ route('notifications.read', $notification->id) }}">
                                    @csrf
                                    <button class="icon-btn" data-action="complete" data-tooltip="Mark read" type="submit" aria-label="Mark read"><x-line-icon name="complete" /><span class="sr-only">Mark read</span></button>
                                </form>
                            @endunless
                        </div>
                    </div>
                </article>
            @empty
                <p class="empty-state">No notifications.</p>
            @endforelse
        </section>
        {{ $notifications->links() }}
    </div>
@endsection

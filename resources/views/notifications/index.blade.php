@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div><h1>Notifications</h1></div>
        <form method="post" action="{{ route('notifications.read-all') }}">@csrf<button class="btn btn-secondary" type="submit">Mark all read</button></form>
    </header>
    <section class="card">
        @forelse ($notifications as $notification)
            <div class="note-item">
                <strong>{{ $notification->data['title'] ?? 'Notification' }}</strong>
                <span>{{ $notification->data['body'] ?? '' }} · {{ uk_datetime($notification->created_at) }}</span>
                @if ($notification->read_at === null)
                    <form method="post" action="{{ route('notifications.read', $notification->id) }}">@csrf<button class="btn btn-ghost" type="submit">Mark read</button></form>
                @endif
            </div>
        @empty
            <p class="empty">No notifications.</p>
        @endforelse
        {{ $notifications->links() }}
    </section>
@endsection

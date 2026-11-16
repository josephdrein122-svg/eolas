@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Communications</h1><p>Provider-independent records. Nothing is sent from this screen.</p></div></header>
    <div class="banner">Email, SMS and telephony providers are not connected. {{ $providers['email'] }}</div>
    <section class="card"><div class="table-wrap"><table>
        <thead><tr><th>Subject</th><th>Customer</th><th>Channel</th><th>Status</th></tr></thead>
        <tbody>
        @forelse ($conversations as $conversation)
            <tr><td>{{ $conversation->subject }}</td><td>{{ $conversation->customer?->display_name }}</td><td>{{ $conversation->channel->label() }}</td><td>{{ $conversation->status }}</td></tr>
        @empty
            <tr><td colspan="4" class="empty">No conversations yet.</td></tr>
        @endforelse
        </tbody>
    </table></div>{{ $conversations->links() }}</section>
    <section class="card card-pad"><h2>Templates</h2>
        @forelse ($templates as $template)<p>{{ $template->name }} · {{ $template->channel->label() }}</p>@empty<p class="muted">No templates.</p>@endforelse
    </section>
@endsection

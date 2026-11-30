@extends('layouts.app')
@section('content')
    <div class="security-desk">
        <header class="page-header">
            <div>
                <p class="security-kicker">Security</p>
                <h1>Blocked access</h1>
            </div>
            @include('security.partials.nav')
        </header>
        <section class="card">
            <div class="table-wrap">
                <table>
                    <thead><tr><th>IP</th><th>Reason</th><th>Until</th><th>Source</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                        @forelse ($blocks as $block)
                            <tr>
                                <td><strong>{{ $block->ip_address }}</strong></td>
                                <td>{{ $block->reason }}</td>
                                <td>{{ $block->blocked_until?->format('d M Y H:i') ?: 'Until released' }}</td>
                                <td>{{ ucfirst($block->blocked_by) }}</td>
                                <td>{{ $block->active ? 'Active' : 'Released' }}</td>
                                <td>
                                    @if ($block->active)
                                        <form method="post" action="{{ route('security.blocks.release', $block) }}">
                                            @csrf
                                            <button class="btn" type="submit">Release</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6">No blocked addresses.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $blocks->links() }}
        </section>
    </div>
@endsection

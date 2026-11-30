@php
    $tone = function (?object $status): string {
        $value = $status?->value ?? '';

        return match ($value) {
            'draft' => 'draft',
            'referred' => 'referred',
            'quoted', 'accepted', 'converted', 'completed' => 'done',
            'open' => 'open',
            default => 'open',
        };
    };
@endphp
@forelse ($recentQuotations as $listedQuote)
    <a class="home-row" href="{{ route('quotations.show', $listedQuote) }}">
        <span class="home-identity">
            <span class="home-ref">{{ $listedQuote->reference }}</span>
            <span class="home-who">{{ $listedQuote->customer?->display_name ?? 'Not yet provided' }}</span>
            <span class="home-meta">· {{ $listedQuote->product?->name ?? 'Product not recorded' }}</span>
        </span>
        <span class="home-status is-{{ $tone($listedQuote->status) }}">{{ $listedQuote->status->label() }}</span>
    </a>
@empty
    <p class="home-empty">No quotations yet.</p>
@endforelse
@include('dashboard.partials.pager', ['records' => $recentQuotations, 'label' => 'Recent quotations'])

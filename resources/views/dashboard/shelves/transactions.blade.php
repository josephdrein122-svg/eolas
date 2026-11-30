@forelse ($recentTransactions as $transaction)
    <p class="home-line home-pay">
        <span class="home-who">{{ $transaction->policy?->customer?->display_name ?? 'Policy' }}</span>
        <span class="home-money">{{ money((string) $transaction->gross_premium) }}</span>
    </p>
@empty
    <p class="home-empty">No transactions yet.</p>
@endforelse
@include('dashboard.partials.pager', ['records' => $recentTransactions, 'label' => 'Recent transactions'])

<div>
    <h3 class="home-sub">Upcoming renewals</h3>
    @forelse ($upcomingRenewals as $renewal)
        <a class="home-row" href="{{ route('policies.show', $renewal->policy) }}">
            <span class="home-stack">
                <span class="home-ref">{{ $renewal->policy->policy_number }}</span>
                <span class="home-who">{{ $renewal->policy->customer->display_name }}</span>
            </span>
            <span class="home-meta">{{ uk_date($renewal->renewal_date) }}</span>
            <span class="home-status is-open">{{ $renewal->status->label() }}</span>
        </a>
    @empty
        <p class="home-empty">No upcoming renewals</p>
    @endforelse
    @include('dashboard.partials.pager', ['records' => $upcomingRenewals, 'label' => 'Upcoming renewals'])
</div>

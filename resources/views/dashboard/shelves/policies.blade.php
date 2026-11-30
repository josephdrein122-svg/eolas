@forelse ($recentPolicies as $policy)
    <a class="home-row" href="{{ route('policies.show', $policy) }}">
        <span class="home-stack">
            <span class="home-ref">{{ $policy->policy_number }}</span>
            <span class="home-who">{{ $policy->customer?->display_name }}</span>
        </span>
        <span class="home-status is-open">{{ $policy->status->label() }}</span>
    </a>
@empty
    <p class="home-empty">No policies yet.</p>
@endforelse
@include('dashboard.partials.pager', ['records' => $recentPolicies, 'label' => 'Recent policies'])

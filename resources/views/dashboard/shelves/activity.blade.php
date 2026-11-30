@forelse ($recentActivities as $activity)
    <p class="home-line">{{ $activity->customer?->display_name ?? 'Activity' }} · {{ \Illuminate\Support\Str::limit((string) $activity->description, 90) }}</p>
@empty
    <p class="home-empty">No activity has been recorded.</p>
@endforelse
@include('dashboard.partials.pager', ['records' => $recentActivities, 'label' => 'Recent activity'])

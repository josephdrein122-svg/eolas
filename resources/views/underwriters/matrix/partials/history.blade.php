<ul class="uw-timeline">
    @forelse ($entry->audits->sortByDesc('created_at') as $audit)
        <li>
            <span class="activity-dot"></span>
            <div>
                <strong>{{ $audit->summary }}</strong>
                <small>{{ uk_datetime($audit->created_at) }}@if ($audit->user) · {{ $audit->user->name }}@endif</small>
            </div>
        </li>
    @empty
        <li><span class="activity-dot"></span><div><p>No changes are recorded yet.</p></div></li>
    @endforelse
</ul>

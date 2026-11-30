@php
    $kind = $activityKind ?? 'all';
    $counts = $activityCounts ?? ['all' => $activities->count(), 'insurer' => 0, 'edit' => 0, 'milestone' => 0];
    $filters = [
        'all' => 'All ('.$counts['all'].')',
        'insurer' => 'Insurer & rating ('.$counts['insurer'].')',
        'edit' => 'Risk & customer saves ('.$counts['edit'].')',
        'milestone' => 'Milestones ('.$counts['milestone'].')',
    ];
@endphp
<section class="activity-log" aria-label="Quotation activity log">
    <div class="activity-toolbar">
        <h2>Activity</h2>
        <div class="activity-controls">
            @foreach ($filters as $value => $label)
                <a @class(['filter-pill', 'is-on' => $kind === $value]) href="{{ request()->fullUrlWithQuery(['kind' => $value === 'all' ? null : $value, 'page' => null]) }}">{{ $label }}</a>
            @endforeach
            <label class="activity-toggle">
                <input type="checkbox" data-collapse-saves>
                Collapse repeated saves
            </label>
        </div>
    </div>
    <div class="timeline">
        @forelse ($activities as $activity)
            @php
                $sentences = preg_split('/(?<=\.)\s+/', trim((string) $activity->description), 2) ?: [];
                $title = $sentences[0] ?? $activity->description;
                $detail = $sentences[1] ?? '';
                $event = (string) $activity->event;
                $activityLink = $activity->properties['link'] ?? null;
                $activityLabel = $activity->properties['link_label'] ?? null;
            @endphp
            <article class="timeline-item" data-cat="{{ \App\Support\QuoteActivityKind::of($event) }}" @if (\App\Support\QuoteActivityKind::repeatable($event)) data-repeatable="1" @endif>
                <span class="timeline-marker {{ \App\Support\QuoteActivityKind::tone($event) }}"></span>
                <div class="event-main">
                    <div class="event-title">{{ $title }}</div>
                    @if ($detail !== '' || (is_string($activityLink) && is_string($activityLabel) && str_starts_with($activityLink, url('/')) && ! str_contains($activityLink, '/sign/')))
                        <div class="event-detail">
                            {{ $detail }}
                            @if (is_string($activityLink) && is_string($activityLabel) && str_starts_with($activityLink, url('/')) && ! str_contains($activityLink, '/sign/'))
                                <a href="{{ $activityLink }}">{{ $activityLabel }}</a>
                            @endif
                        </div>
                    @endif
                </div>
                <div class="event-right">
                    <span class="activity-chip"><i class="timeline-dot {{ \App\Support\QuoteActivityKind::tone($event) }}"></i>{{ \App\Support\QuoteActivityKind::badge($event) }}</span>
                    <time class="timestamp" datetime="{{ $activity->occurred_at?->toIso8601String() }}">{{ uk_datetime($activity->occurred_at) }}</time>
                </div>
            </article>
        @empty
            <p class="file-empty">No activity is recorded on this quotation yet.</p>
        @endforelse
    </div>
    @if ($activities instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
        <div class="activity-foot">
            <nav class="pager" aria-label="Activity pages">
                <p>{{ $activities->total() }} {{ \Illuminate\Support\Str::plural('record', $activities->total()) }} · page {{ $activities->currentPage() }} of {{ $activities->lastPage() }}</p>
                <form method="get">
                    @foreach (request()->except(['per_page', 'page']) as $name => $value)
                        @if (is_string($value))
                            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                        @endif
                    @endforeach
                    <label>Rows
                        <select name="per_page" aria-label="Rows per page" onchange="this.form.submit()">
                            @foreach ([10, 25, 50] as $size)
                                <option value="{{ $size }}" @selected((int) request('per_page', 10) === $size)>{{ $size }}</option>
                            @endforeach
                        </select>
                    </label>
                </form>
                <p class="pager-links">
                    @if ($activities->onFirstPage())
                        <span class="btn" aria-disabled="true">Previous</span>
                    @else
                        <a class="btn" href="{{ $activities->previousPageUrl() }}">Previous</a>
                    @endif
                    @foreach ($activities->getUrlRange(max(1, $activities->currentPage() - 2), min($activities->lastPage(), $activities->currentPage() + 2)) as $page => $url)
                        @if ($page === $activities->currentPage())
                            <span class="btn is-current" aria-current="page">{{ $page }}</span>
                        @else
                            <a class="btn" href="{{ $url }}">{{ $page }}</a>
                        @endif
                    @endforeach
                    @if ($activities->hasMorePages())
                        <a class="btn btn-navy" href="{{ $activities->nextPageUrl() }}">Next</a>
                    @else
                        <span class="btn" aria-disabled="true">Next</span>
                    @endif
                </p>
            </nav>
        </div>
    @endif
</section>
<script>
    document.querySelector('[data-collapse-saves]')?.addEventListener('change', (event) => {
        const items = [...document.querySelectorAll('.activity-log .timeline-item')];
        items.forEach((item) => {
            item.hidden = false;
            item.querySelector('[data-save-count]')?.remove();
        });
        if (!event.target.checked) {
            return;
        }
        let previous = null;
        items.forEach((item) => {
            if (item.dataset.repeatable === '1' && previous?.dataset.repeatable === '1' && previous.dataset.cat === item.dataset.cat) {
                const count = Number(previous.dataset.saves || 1) + 1;
                previous.dataset.saves = String(count);
                let badge = previous.querySelector('[data-save-count]');
                if (!badge) {
                    badge = document.createElement('span');
                    badge.className = 'activity-chip';
                    badge.dataset.saveCount = '1';
                    previous.querySelector('.event-right')?.prepend(badge);
                }
                badge.textContent = count + ' saves';
                item.hidden = true;
                return;
            }
            previous = item;
        });
    });
</script>

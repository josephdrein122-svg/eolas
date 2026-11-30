<p>{{ uk_datetime($activity->occurred_at) }} · {{ $activity->description }}
@php
    $activityLink = $activity->properties['link'] ?? null;
    $activityLabel = $activity->properties['link_label'] ?? null;
@endphp
@if (is_string($activityLink) && is_string($activityLabel) && str_starts_with($activityLink, url('/')) && ! str_contains($activityLink, '/sign/'))
    · <a href="{{ $activityLink }}">{{ $activityLabel }}</a>
@endif
</p>

@props(['steps', 'current', 'token' => null])
@php
    $keys = array_keys($steps);
    $index = array_search($current, $keys, true);
    $index = $index === false ? 0 : $index;
    $total = count($keys);
    $number = $index + 1;
    $percent = $total === 0 ? 0 : (int) round(($number / $total) * 100);
    $label = $steps[$current]['label'] ?? 'Quotation';
    $next = $keys[$index + 1] ?? null;
@endphp
<nav class="journey-progress" aria-label="Quotation progress">
    <p class="journey-kicker">Step {{ $number }} of {{ $total }} — {{ $label }}</p>
    <p class="journey-count">{{ $index }} completed · {{ max($total - $number, 0) }} remaining</p>
    <div class="journey-bar" role="progressbar" aria-valuenow="{{ $percent }}" aria-valuemin="0" aria-valuemax="100" aria-valuetext="Step {{ $number }} of {{ $total }}, {{ $label }}. {{ $index }} completed, {{ max($total - $number, 0) }} remaining.">
        <span style="width: {{ $percent }}%"></span>
    </div>
    <p class="sr-only">{{ $percent }} percent complete.</p>
    <ol class="journey-stages">
        @foreach ($steps as $key => $step)
            @php $position = array_search($key, $keys, true); @endphp
            <li @class([
                'is-complete' => $position < $index,
                'is-current' => $key === $current,
                'is-upcoming' => $position > $index,
            ])>
                @if ($token && $position < $index)
                    <form method="post" action="{{ route('quote.resume.move', $token) }}">
                        @csrf
                        <input type="hidden" name="step" value="{{ $key }}">
                        <button type="submit">
                            <span class="stage-mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M5 12.5 10 17l9-10"/></svg></span>
                            <span class="stage-name">{{ $step['label'] }}</span>
                            <span class="sr-only">completed</span>
                        </button>
                    </form>
                @elseif ($key === $current)
                    <span aria-current="step">
                        <span class="stage-mark" aria-hidden="true">{{ $position + 1 }}</span>
                        <span class="stage-name">{{ $step['label'] }}</span>
                        <span class="sr-only">current stage</span>
                    </span>
                @else
                    <span>
                        <span class="stage-mark" aria-hidden="true">{{ $position + 1 }}</span>
                        <span class="stage-name">{{ $step['label'] }}</span>
                        <span class="sr-only">upcoming</span>
                    </span>
                @endif
            </li>
        @endforeach
    </ol>
    @if ($next)
        <p class="journey-next">Next: {{ $steps[$next]['label'] }}</p>
    @endif
</nav>

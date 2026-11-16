@props(['steps', 'current'])

@php
    $names = [
        'vehicle' => 'Your vehicle',
        'cover' => 'Your cover',
        'about' => 'About you',
        'licence' => 'Driving experience',
        'history' => 'Insurance history',
        'convictions' => 'Conviction details',
        'summary' => 'Review and quotes',
    ];
    $keys = array_keys($steps);
    $index = array_search($current, $keys, true);
    $index = $index === false ? 0 : $index;
    $total = count($keys);
    $currentName = $names[$current] ?? ($steps[$current]['label'] ?? 'Quotation');
@endphp

<nav class="ask-progress" aria-label="Quotation progress" data-ask-progress data-section-name="{{ $currentName }}" data-section-number="{{ $index + 1 }}" data-section-total="{{ $total }}" data-path-known="0">
    <p class="ask-kicker">Section {{ $index + 1 }} of {{ $total }}</p>
    <p class="ask-position" data-ask-position aria-live="polite">{{ $currentName }} — Question 1</p>
    <p class="ask-remaining" data-ask-remaining></p>
    <ol class="ask-segments">
        @foreach ($steps as $key => $step)
            @php $position = array_search($key, $keys, true); @endphp
            <li @class(['is-complete' => $position < $index, 'is-current' => $key === $current])>
                @if ($key === $current)
                    <span class="ask-segment"><span data-ask-current-fill></span></span>
                @else
                    <span class="ask-segment"></span>
                @endif
                <span class="ask-section-label">{{ $names[$key] ?? $step['label'] }}</span>
                @if ($position < $index)
                    <span class="sr-only">completed</span>
                @elseif ($key === $current)
                    <span class="sr-only">current section</span>
                @endif
            </li>
        @endforeach
    </ol>
</nav>

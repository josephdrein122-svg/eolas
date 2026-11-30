@php
    $scriptText = trim((string) (($callScripts[$script] ?? '') ));
@endphp
@if ($scriptText !== '')
    @if (! empty($plain))
        <aside class="call-script is-plain">
            <p class="quote-kicker">Script</p>
            <p>{{ $scriptText }}</p>
        </aside>
    @else
        <details class="call-script">
            <summary>{{ $label ?? 'Script' }}</summary>
            <div>{{ $scriptText }}</div>
        </details>
    @endif
@endif

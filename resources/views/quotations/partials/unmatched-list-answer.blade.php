@if (! empty($field['verified_list']))
    @php
        $savedAnswer = trim((string) ($saved ?? ''));
        $verifiedOptions = is_array($field['options'] ?? null) ? $field['options'] : [];
    @endphp
    @if ($savedAnswer !== '' && ! array_key_exists($savedAnswer, $verifiedOptions))
        <p class="field-error" role="alert">Please confirm the {{ strtolower($field['label']) }}.</p>
        @if (auth()->user()?->hasPermission('integrations.uat-rate'))
            <p class="hint">The saved answer is {{ $savedAnswer }}. It is not one of the verified list values.</p>
        @endif
    @endif
@endif

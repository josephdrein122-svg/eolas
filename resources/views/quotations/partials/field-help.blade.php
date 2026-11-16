@if (! empty($field['help']))
    <details class="info-tip">
        <summary aria-label="About {{ $field['label'] }}">i</summary>
        <p>{{ $field['help'] }}</p>
    </details>
@endif

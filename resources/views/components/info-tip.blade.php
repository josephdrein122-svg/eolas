@props(['label' => 'More information'])
<details class="info-tip">
    <summary aria-label="{{ $label }}">i</summary>
    <p>{{ $slot }}</p>
</details>

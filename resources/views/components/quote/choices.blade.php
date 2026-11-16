@props(['name', 'options', 'selected' => ''])

@php
    $associative = $options !== [] && array_keys($options) !== range(0, count($options) - 1);
    $binary = collect($options)->map(fn ($text) => strtolower(trim((string) $text)))->sort()->values()->all() === ['no', 'yes'];
@endphp

<div {{ $attributes->merge(['class' => 'ask-choices'.($binary ? ' is-binary' : '')]) }} role="radiogroup" aria-labelledby="ask-{{ $name }}">
    @foreach ($options as $value => $text)
        @php $optionValue = $associative ? $value : $text; @endphp
        <label @class(['ask-choice', 'is-tick' => $binary])>
            <input type="radio" name="{{ $name }}" value="{{ $optionValue }}" @checked((string) $selected === (string) $optionValue)>
            <span>{{ $text }}</span>
        </label>
    @endforeach
</div>

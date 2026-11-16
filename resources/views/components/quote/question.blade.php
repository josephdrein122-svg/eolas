@props(['id', 'title', 'hint' => null, 'open' => false])

<section {{ $attributes->merge(['class' => 'ask-screen']) }} data-question="{{ $id }}" @unless ($open) hidden @endunless>
    <h1 tabindex="-1">{{ $title }}</h1>
    @if ($hint)
        <p class="ask-hint">{{ $hint }}</p>
    @endif
    <div class="ask-answer">
        {{ $slot }}
    </div>
</section>

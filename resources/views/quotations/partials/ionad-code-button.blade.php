@if (($ionadCode['available'] ?? false) === true)

<style>
    button.ionad-code-button img {
    width: 20px;
}
</style>
    <div class="ionad-code-control">
        <button class="ionad-code-button" type="button" data-ionad-code="{{ route('quotations.ionad-code.store', $quotation) }}">
            <img src="{{ asset('brand/aonad-icons/copy.svg') }}"
                 alt=""
                 class="ionad-code-icon">
            <span data-ionad-label>Ionad Code</span>
            <span class="sr-only">Click to copy Ionad code</span>
        </button>
        <p class="ionad-code-feedback" data-ionad-feedback hidden></p>
    </div>
@endif

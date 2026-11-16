@if (($ionadCode['available'] ?? false) === true)
    <div class="ionad-code-control">
        <button class="ionad-code-button" type="button" data-ionad-code="{{ route('quotations.ionad-code.store', $quotation) }}">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <rect x="9" y="9" width="11" height="11" rx="2"></rect>
                <path d="M5 15V5h10"></path>
            </svg>
            <span data-ionad-label>Click to copy Ionad code</span>
        </button>
        <p class="ionad-code-feedback" data-ionad-feedback hidden></p>
    </div>
@endif

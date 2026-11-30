@if (($quoted ?? false) === true && auth()->user()?->hasPermission('quotes.create'))
    <form method="post" action="{{ route('quotations.fee-adjustments.store', $quotation) }}" class="fee-adjustment">
        @csrf
        <input type="hidden" name="option" value="{{ $result->id }}">
        <label>Fee adjustment
            <span class="fee-line">
                <input name="amount" type="number" step="0.01" inputmode="decimal" value="{{ $result->agent_fee_adjustment }}" data-plain>
               <button class="btn" type="submit" title="Save" aria-label="Save">
    <img src="{{ asset('brand/aonad-icons/floppy-disc.svg') }}" alt="" style="width: 25px; height: 25px;">
</button>
            </span>
        </label>
    </form>

    <style>
        [data-quote-workspace] .insurer-fee .fee-line {
    align-items: center;
    gap: 6px;

}

[data-quote-workspace] .insurer-fee .btn {
        background: none;
    border: 0;
    border-radius: 0;
    flex: none;
    min-height: 100%;
    padding: 0;
    font-size: 0;
}
[data-quote-workspace] .insurer-compare.is-compact:has(.insurer-fee) {
    grid-template-columns: minmax(0px, 1.3fr) minmax(0px, 1.2fr) minmax(0px, 0.8fr) minmax(0px, 1.1fr) minmax(0px, 0.7fr);
}
    </style>
@endif

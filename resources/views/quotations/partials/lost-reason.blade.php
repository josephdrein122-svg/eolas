<section class="lost-reason-panel">
    <header>
        <p class="quote-kicker">Outcome</p>
        <h2>Not taken up</h2>
    </header>
    @if ($quotation->lostReason)
        <dl class="lost-reason-record">
            <div>
                <dt>Recorded reason</dt>
                <dd><span class="status-pill">{{ $quotation->lostReason->reason->label() }}</span></dd>
            </div>
            @if (filled($quotation->lostReason->notes))
                <div>
                    <dt>Notes</dt>
                    <dd>{{ $quotation->lostReason->notes }}</dd>
                </div>
            @endif
        </dl>
    @else
        <p class="hint">No lost reason is stored. Saving one does not change the quotation status or send a message.</p>
    @endif
    <form class="lost-reason-form" method="post" action="{{ route('quotations.lost-reason', $quotation) }}">
        @csrf
        <div class="field">
            <label for="lost-reason">Reason</label>
            <select id="lost-reason" name="reason" data-plain required>
                @foreach (App\Enums\LostReason::cases() as $reason)
                    <option value="{{ $reason->value }}" @selected(old('reason', $quotation->lostReason?->reason?->value) === $reason->value)>{{ $reason->label() }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label for="lost-notes">Notes</label>
            <textarea id="lost-notes" name="notes" maxlength="2000" rows="3">{{ old('notes', $quotation->lostReason?->notes) }}</textarea>
        </div>
        <button class="btn btn-primary" type="submit">Save lost reason</button>
    </form>
</section>

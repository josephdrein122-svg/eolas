@php
    $formKey = $quote?->id ?? 'new';
    $useOld = old('form_key') === $formKey;
    $catalogue = app(\App\Support\AggregatorCatalogue::class);
    $options = $catalogue->options();
    $selected = $useOld ? (string) old('insurer_name', '') : (string) ($quote?->insurer_name ?? '');
    $savedName = trim((string) ($quote?->insurer_name ?? ''));

    if ($savedName !== '' && ! $catalogue->contains($savedName)) {
        array_unshift($options, ['name' => $savedName, 'search' => strtolower($savedName)]);
    }

    $zone = (string) config('eolas.display_timezone', 'Europe/London');
    $dateFallback = $quote === null ? now($zone)->toDateString() : (string) ($quote?->quoted_on?->toDateString() ?? '');
    $quotedOn = $useOld ? (string) old('quoted_on', $dateFallback) : $dateFallback;
    $pickerDate = '';
    foreach (['Y-m-d', 'd/m/Y'] as $dateFormat) {
        try {
            $parsedDate = $quotedOn !== '' ? \Carbon\CarbonImmutable::createFromFormat('!'.$dateFormat, $quotedOn) : false;
        } catch (\Throwable) {
            $parsedDate = false;
        }
        if ($parsedDate instanceof \Carbon\CarbonImmutable && $parsedDate->format($dateFormat) === $quotedOn) {
            $pickerDate = $parsedDate->toDateString();
            break;
        }
    }
    $field = fn (string $name, mixed $stored): string => (string) ($useOld ? old($name, $stored ?? '') : ($stored ?? ''));
    $notesRequired = $catalogue->isNotListed($selected);
    $excessAmount = function (string $value): ?string {
        $value = trim($value);

        if ($value === '') {
            return '0';
        }

        return preg_match('/^\d+(\.\d{1,2})?$/', $value) === 1 ? $value : null;
    };
    $compulsoryAmount = $excessAmount($field('compulsory_excess', $quote?->compulsory_excess));
    $voluntaryAmount = $excessAmount($field('voluntary_excess', $quote?->voluntary_excess));
    $totalDisplay = $compulsoryAmount !== null && $voluntaryAmount !== null
        ? '£'.number_format((float) $compulsoryAmount + (float) $voluntaryAmount, 2)
        : '';
@endphp
<input type="hidden" name="form_key" value="{{ $formKey }}">
<div class="agg-grid" data-aggregator-form>
    @if (($slots ?? []) !== [])
        <div class="field">
            <label for="{{ $formKey }}-slot">Aggregator quote entry</label>
            <select id="{{ $formKey }}-slot" name="slot" required>
                @foreach ($slots as $slot)
                    <option value="{{ $slot }}" @selected((string) $field('slot', $slots[0] ?? '') === (string) $slot)>Quotation {{ $slot }}</option>
                @endforeach
            </select>
        </div>
    @else
        <div class="field">
            <label for="{{ $formKey }}-slot">Aggregator quote entry</label>
            <input id="{{ $formKey }}-slot" value="Quotation {{ $quote?->slot }}" readonly tabindex="-1">
        </div>
    @endif
    <div class="field">
        <label for="{{ $formKey }}-insurer">Insurer name</label>
        <select id="{{ $formKey }}-insurer" name="insurer_name" required data-agg-insurer>
            <option value="">Choose an insurer</option>
            @foreach ($options as $option)
                <option value="{{ $option['name'] }}" data-search="{{ $option['search'] }}" @selected($selected === $option['name']) @if ($catalogue->isNotListed($option['name'])) data-always="1" @endif>{{ $option['name'] }}</option>
            @endforeach
        </select>
        <p id="{{ $formKey }}-not-listed" class="agg-not-listed" @unless ($notesRequired) hidden @endunless>Insurer not listed? Please enter the insurer name in the Notes section below.</p>
    </div>
    <div class="field">
        <label for="{{ $formKey }}-premium">Annual premium (including IPT)</label>
        <input id="{{ $formKey }}-premium" name="annual_premium" value="{{ $field('annual_premium', $quote?->annual_premium) }}" inputmode="decimal" required>
    </div>
    <div class="field">
        <label for="{{ $formKey }}-cover">Cover type</label>
        <input id="{{ $formKey }}-cover" name="cover_type" value="{{ $field('cover_type', $quote?->cover_type) }}" maxlength="80">
    </div>
    <div class="field">
        <label for="{{ $formKey }}-compulsory">Compulsory excess</label>
        <input id="{{ $formKey }}-compulsory" name="compulsory_excess" value="{{ $field('compulsory_excess', $quote?->compulsory_excess) }}" inputmode="decimal" data-excess="compulsory">
    </div>
    <div class="field">
        <label for="{{ $formKey }}-voluntary">Voluntary excess</label>
        <input id="{{ $formKey }}-voluntary" name="voluntary_excess" value="{{ $field('voluntary_excess', $quote?->voluntary_excess) }}" inputmode="decimal" data-excess="voluntary">
    </div>
    <div class="field">
        <label for="{{ $formKey }}-total">Total excess (automatically calculated)</label>
        <input id="{{ $formKey }}-total" value="{{ $totalDisplay }}" inputmode="decimal" data-excess="total" readonly tabindex="-1">
    </div>
    <div class="field">
        <label for="{{ $formKey }}-reference">Quote reference</label>
        <input id="{{ $formKey }}-reference" name="quote_reference" value="{{ $field('quote_reference', $quote?->quote_reference) }}" maxlength="80">
    </div>
    <div class="field">
        <label for="{{ $formKey }}-date">Quotation date</label>
        <input id="{{ $formKey }}-date" name="quoted_on" type="date" value="{{ $pickerDate }}" required>
    </div>
    <div class="field agg-spacer" aria-hidden="true"></div>
    <div class="field">
        <label for="{{ $formKey }}-exclusions">Exclusions / conditions</label>
        <textarea id="{{ $formKey }}-exclusions" name="exclusions" rows="2">{{ $field('exclusions', $quote?->exclusions) }}</textarea>
    </div>
    <div class="field">
        <label for="{{ $formKey }}-notes">Notes</label>
        <textarea id="{{ $formKey }}-notes" name="notes" rows="2" data-agg-notes @required($notesRequired)>{{ $field('notes', $quote?->notes) }}</textarea>
    </div>
</div>

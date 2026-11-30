@php
    $current = old('risk.'.$field['name'], $answers[$section][$field['name']] ?? '');

    if ($field['name'] === 'abi_code') {
        $savedAbi = trim((string) $current);

        if ($savedAbi === '' || preg_match('/^0+$/', $savedAbi) === 1) {
            $abiSnapshot = json_decode((string) ($answers[$section]['vehicle_lookup_snapshot'] ?? ''), true);
            $snapshotAbiCode = is_array($abiSnapshot) ? trim((string) ($abiSnapshot['abi_code'] ?? $abiSnapshot['nvt_abi_code'] ?? '')) : '';
            $current = $snapshotAbiCode !== '' && preg_match('/^0+$/', $snapshotAbiCode) !== 1 ? $snapshotAbiCode : '';
        }
    }
    $manualAddress = ! empty($field['manual_address']);
    $wideField = ! empty($field['lookup']) || ! empty($field['address_lookup']);
    $optionPairs = [];

    foreach ($field['options'] ?? [] as $value => $option) {
        $optionPairs[(string) $value] = is_array($option) ? (string) $value : (string) $option;
    }

    $optionKeys = array_map('strtolower', array_keys($optionPairs));
    $binary = count($optionPairs) === 2 && (
        (in_array('y', $optionKeys, true) && in_array('n', $optionKeys, true))
        || (in_array('yes', $optionKeys, true) && in_array('no', $optionKeys, true))
    );
    $required = in_array('required', $field['complete_rules'] ?? [], true);
    $showFields = $field['show_when_fields'] ?? (! empty($field['show_when']['field']) ? [$field['show_when']['field']] : []);
    $showValues = $field['show_when_values'] ?? (! empty($field['show_when']['value']) ? [$field['show_when']['value']] : []);
    $unlessField = (string) ($field['show_unless']['field'] ?? '');
    $unlessValues = array_map('strval', is_array($field['show_unless']['values'] ?? null) ? $field['show_unless']['values'] : []);
    $unlessChosen = $unlessField === '' ? '' : (string) old('risk.'.$unlessField, $answers[$section][$unlessField] ?? '');
    $unlessHidden = $unlessField !== '' && ($unlessChosen === '' || in_array($unlessChosen, $unlessValues, true));
    $verifiedOptions = is_array($field['options'] ?? null) ? $field['options'] : [];
    $unresolved = ! empty($field['verified_list']) && trim((string) $current) !== '' && ! array_key_exists((string) $current, $verifiedOptions);
    if ($field['name'] === 'vehicle_kept_at_address' && (string) $current === '') {
        $residential = strtoupper(preg_replace('/\s+/', '', (string) ($answers['address']['postcode'] ?? '')) ?? '');
        $overnight = strtoupper(preg_replace('/\s+/', '', (string) ($answers['address']['overnight_postcode'] ?? $answers['vehicle']['overnight_postcode'] ?? '')) ?? '');
        if ($overnight !== '' && $residential !== '') {
            $current = $overnight === $residential ? 'yes' : 'no';
        } elseif ($overnight !== '') {
            $current = 'no';
        }
    }
@endphp
<div @class(['field', 'field-span' => $wideField, 'is-invalid' => $errors->has('risk.'.$field['name'])]) @if ($showFields !== []) data-show-when-fields="{{ implode(',', $showFields) }}" data-show-when-values="{{ implode(',', $showValues) }}" @endif @if ($unlessField !== '') data-show-unless-field="{{ $unlessField }}" data-show-unless-values="{{ implode(',', $unlessValues) }}" @endif @if ($required) data-required="1" @endif @if (! empty($field['required_when_shown'])) data-required-when-shown="1" @endif @if ($unresolved) data-unresolved="1" @endif @if ($manualAddress) data-address-field @endif @if (($manualAddress && (string) $current === '' && ! $errors->has('risk.'.$field['name'])) || ($unlessHidden && ! $errors->has('risk.'.$field['name']))) hidden @endif>
    @if (! empty($field['lookup']))
        <div class="reg-lookup" data-vehicle-lookup-root data-lookup-url="{{ $quotation->product?->code === 'private_car' ? route('quotations.agent.private-car-vehicle', $quotation) : route('quote.taxi.vehicle') }}">
            <label for="risk_{{ $field['name'] }}">{{ ! empty($field['address_lookup']) ? 'Find your address' : $field['label'] }}</label>
            <div class="reg-row">
                <input id="risk_{{ $field['name'] }}" name="risk[{{ $field['name'] }}]" value="{{ $current }}" autocomplete="off" spellcheck="false" data-lookup-registration>
                <button class="btn btn-primary" type="button" data-vehicle-search>Search registration</button>
            </div>
            @php
                $vehicleSnapshot = json_decode((string) ($answers[$section]['vehicle_lookup_snapshot'] ?? ''), true);
                $vehicleSnapshot = is_array($vehicleSnapshot) ? $vehicleSnapshot : [];
                $vehicleFound = filled($vehicleSnapshot['make'] ?? null) || filled($vehicleSnapshot['model'] ?? null);
                $nvtVehicleCard = ($vehicleProvider ?? '') === 'nvt' || $quotation->product?->code === 'taxi';
                $snapshotAbi = trim((string) ($vehicleSnapshot['nvt_abi_code'] ?? $vehicleSnapshot['abi_code'] ?? ''));
                $vehiclePlate = trim((string) ($vehicleSnapshot['registration'] ?? ''));
                $vehicleDetailsConfirmed = ($answers[$section]['vehicle_details_source'] ?? '') === 'lookup' && $vehicleFound;
            @endphp
            <p class="hint" data-vehicle-lookup-status role="status">{{ $vehicleFound ? '' : 'Search the registration to identify the vehicle.' }}</p>
            @php
                $vehicleMake = trim((string) ($vehicleSnapshot['make'] ?? ''));
                $vehicleModel = trim((string) ($vehicleSnapshot['model'] ?? ''));
                $vehicleYear = trim((string) ($vehicleSnapshot['year'] ?? ''));
                $vehicleSubtitle = collect([$vehicleModel, $vehicleYear])->filter(fn ($part) => filled($part))->implode(' · ');
                $vehicleCardRows = [
                    'Make and model' => trim($vehicleMake.' '.$vehicleModel),
                    'Year' => $vehicleYear,
                    'Fuel' => $vehicleSnapshot['fuel'] ?? '',
                    'Transmission' => $vehicleSnapshot['transmission'] ?? '',
                    'Engine' => filled($vehicleSnapshot['engine_size'] ?? null) ? $vehicleSnapshot['engine_size'].' cc' : '',
                    'Body' => $vehicleSnapshot['body'] ?? '',
                    'Doors' => $vehicleSnapshot['doors'] ?? '',
                    'Seats' => $vehicleSnapshot['seats'] ?? '',
                    'Colour' => $vehicleSnapshot['colour'] ?? '',
                    'Imported' => $nvtVehicleCard ? ($vehicleSnapshot['imported'] ?? '') : '',
                    'Left-hand drive' => $nvtVehicleCard ? ($vehicleSnapshot['left_hand_drive'] ?? '') : '',
                    'ABI' => $nvtVehicleCard && $snapshotAbi !== '' && preg_match('/^0+$/', $snapshotAbi) !== 1 ? $snapshotAbi : '',
                ];
            @endphp
            <article class="vehicle-card" data-vehicle-card @if ($nvtVehicleCard) data-vehicle-technical="1" @endif data-vehicle-state="{{ $vehicleDetailsConfirmed ? 'confirmed' : ($vehicleFound ? 'awaiting' : 'empty') }}" @if (! $vehicleFound) hidden @endif>
                <div class="vehicle-card-identity">
                    <div>
                        <h2 data-vehicle-card-title>{{ $vehicleMake !== '' ? $vehicleMake : ($vehicleModel !== '' ? $vehicleModel : 'Vehicle found') }}</h2>
                        <p class="vehicle-subtitle" data-vehicle-card-subtitle @if ($vehicleSubtitle === '' || $vehicleMake === '') hidden @endif>{{ $vehicleMake !== '' ? $vehicleSubtitle : '' }}</p>
                    </div>
                    <p class="reg-plate reg-plate-display" data-vehicle-card-registration @if ($vehiclePlate === '') hidden @endif>{{ $vehiclePlate }}</p>
                </div>
                <dl class="answer-list vehicle-facts" data-vehicle-card-details>
                    @foreach ($vehicleCardRows as $label => $value)
                        @if (filled($value))
                            <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                        @endif
                    @endforeach
                </dl>
                <div class="form-actions">
                    <button class="btn btn-primary" type="button" data-vehicle-confirm @if ($vehicleDetailsConfirmed || ! $vehicleFound) hidden @endif>Use these details</button>
                    <button class="btn btn-secondary" type="button" data-vehicle-reject @if ($vehicleDetailsConfirmed || ! $vehicleFound) hidden @endif>This is not the vehicle</button>
                    <button class="btn btn-secondary" type="button" data-vehicle-change @unless ($vehicleDetailsConfirmed) hidden @endunless>Change vehicle</button>
                </div>
            </article>
            <p class="hint" data-vehicle-match-status role="status"></p>
            @if ($quotation->product?->code === 'private_car' && ($vehicleProvider ?? 'nvt') === 'open_gi')
                @include('quotations.partials.open-gi-vehicle-specification')
            @endif
            <button class="quote-text-button" type="button" data-vehicle-manual>Enter the vehicle manually</button>
        </div>
    @elseif ($binary)
        <span class="field-label" id="label_{{ $field['name'] }}">{{ $field['label'] }}@include('quotations.partials.field-help', ['field' => $field])</span>
        <div class="segmented" role="radiogroup" aria-labelledby="label_{{ $field['name'] }}">
            @foreach ($optionPairs as $value => $option)
                <label class="segment">
                    <input type="radio" name="risk[{{ $field['name'] }}]" value="{{ $value }}" @checked((string) $current === (string) $value)>
                    <span>{{ $option }}</span>
                </label>
            @endforeach
        </div>
    @else
        <label for="risk_{{ $field['name'] }}">{{ ! empty($field['address_lookup']) ? 'Find your address' : $field['label'] }}@include('quotations.partials.field-help', ['field' => $field])</label>
        @if (! empty($field['country_choice']))
            @php
                $ukValue = '';
                foreach ($field['options'] ?? [] as $value => $option) {
                    $label = is_array($option) ? (string) $value : (string) $option;
                    if (in_array(strtoupper((string) $value), ['GB', 'UK'], true) || strcasecmp($label, 'United Kingdom') === 0) {
                        $ukValue = (string) $value;
                        break;
                    }
                }
                $countryAnswered = (string) $current !== '';
                $countryOther = $countryAnswered && $ukValue !== '' && (string) $current !== $ukValue;
                $countryUk = $countryAnswered && ! $countryOther;
            @endphp
            <div class="segmented" data-country-choice data-country-uk="{{ $ukValue }}">
                <label class="segment">
                    <input type="radio" name="country_mode_{{ $field['name'] }}" value="uk" @checked($countryUk)>
                    <span>United Kingdom</span>
                </label>
                <label class="segment">
                    <input type="radio" name="country_mode_{{ $field['name'] }}" value="other" @checked($countryOther)>
                    <span>Other</span>
                </label>
            </div>
            <div data-country-list @if (! $countryOther) hidden @endif>
        @endif
        @if (in_array($field['type'], ['select', 'choice'], true))
            @php
                $shortcut = is_array($field['code_shortcut'] ?? null) ? $field['code_shortcut'] : null;
                $shortcutCode = (string) ($shortcut['code'] ?? '');
                $shortcutReady = $shortcutCode !== '' && array_key_exists($shortcutCode, $field['options'] ?? []);
                $shortcutChosen = $shortcutReady && (string) $current === $shortcutCode;
                $shortcutOther = $shortcutReady && (string) $current !== '' && ! $shortcutChosen;
            @endphp
            @if ($shortcutReady)
                <div class="segmented" data-code-shortcut data-code-shortcut-value="{{ $shortcutCode }}">
                    <label class="segment">
                        <input type="radio" name="code_mode_{{ $field['name'] }}" value="preset" @checked($shortcutChosen)>
                        <span>{{ $shortcut['label'] }}</span>
                    </label>
                    <label class="segment">
                        <input type="radio" name="code_mode_{{ $field['name'] }}" value="other" @checked($shortcutOther)>
                        <span>Other</span>
                    </label>
                </div>
                <input type="hidden" name="risk[{{ $field['name'] }}]" value="{{ $shortcutCode }}" data-code-shortcut-preset @disabled(! $shortcutChosen)>
                <div data-code-shortcut-list @if (! $shortcutOther) hidden @endif>
            @endif
            <select id="risk_{{ $field['name'] }}" name="risk[{{ $field['name'] }}]" @disabled($shortcutReady && ! $shortcutOther) @if (empty($field['country_choice'])) data-searchable @endif @if (! empty($field['country_choice'])) data-country-select @endif>
                <option value="">Select</option>
                @if ($field['name'] === 'sporting_profession' && (string) $current !== '' && ! array_key_exists((string) $current, $field['options'] ?? []))
                    <option value="{{ $current }}" selected>{{ $current }}</option>
                @endif
                @foreach ($field['options'] ?? [] as $value => $option)
                    @php $optionDetail = is_array($field['option_details'][$value] ?? null) ? $field['option_details'][$value] : null; @endphp
                    @php
                        $selectedOption = (string) $current === (string) $value;
                    @endphp
                    <option value="{{ $value }}" @selected($selectedOption) @if ($optionDetail) data-vt-code="{{ $optionDetail['vt_code'] ?? '' }}" data-vt-description="{{ $optionDetail['vt_description'] ?? '' }}" data-abi-code="{{ $optionDetail['abi_code'] ?? '' }}" data-abi-description="{{ $optionDetail['abi_description'] ?? '' }}" @endif>{{ is_array($option) ? $value : $option }}</option>
                @endforeach
            </select>
            @if ($shortcutReady)
                </div>
            @endif
            @if (! empty($field['country_choice']))
            </div>
            @endif
            @include('quotations.partials.unmatched-list-answer', ['field' => $field, 'saved' => $current])
        @elseif ($field['type'] === 'textarea')
            <textarea id="risk_{{ $field['name'] }}" name="risk[{{ $field['name'] }}]" rows="3">{{ $current }}</textarea>
        @else
            <input id="risk_{{ $field['name'] }}" name="risk[{{ $field['name'] }}]" type="{{ $field['type'] === 'number' ? 'number' : ($field['type'] === 'date' ? 'date' : ($field['type'] === 'email' ? 'email' : 'text')) }}" value="{{ $current }}" @if (in_array($field['name'], ['annual_mileage', 'private_mileage', 'business_mileage'], true)) data-mileage="{{ $field['name'] }}" @endif>
        @endif
    @endif
    @if (! empty($field['address_lookup']))
        <x-address-lookup postcode="risk[{{ $field['name'] }}]" line1="risk[address_line_1]" line2="risk[address_line_2]" town="risk[city]" />
    @endif
    @if (! empty($field['lookup']))
        @include('quotations.partials.field-help', ['field' => $field])
    @endif
    @error('risk.'.$field['name'])
        <p class="field-error" role="alert">{{ $message }}</p>
    @enderror
    @if ($field['name'] === 'business_mileage')
        <p class="hint" data-mileage-total hidden></p>
    @endif
    <span class="field-tick" data-field-tick hidden>
        <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="8"/><path d="M4.2 8.2 6.7 10.6 11.6 5.6" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
        <span class="sr-only">Completed</span>
    </span>
</div>

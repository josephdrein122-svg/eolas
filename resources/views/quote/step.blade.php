@extends('layouts.quote')
@section('content')
    @if ($product === 'taxi' && $stepKey === 'vehicle')
        @include('quote.partials.taxi-vehicle')
    @else
    @if (session('status'))
        <div class="banner" role="status">{{ session('status') }}</div>
    @endif
    @if (! empty($definition['notice']))
        <div class="banner">{{ $definition['notice'] }}</div>
    @endif
    <x-quote-progress :steps="$steps" :current="$stepKey" :token="$token" />
    <div @class(['journey', 'is-results' => in_array($stepKey, ['summary', 'review', 'payment'], true)])>
        <div>
            @if ($stepKey === 'result')
                @include('quote.partials.private-car-result')
            @elseif ($stepKey === 'saved')
                @include('quote.partials.home-saved')
            @elseif ($stepKey === 'summary')
                @include('quote.partials.results')
            @elseif ($stepKey === 'review')
                @include('quote.partials.review')
            @elseif ($stepKey === 'payment')
                @include('quote.partials.checkout')
            @else
                <form method="post" action="{{ $formAction ?? ($token ? route('quote.resume.update', $token) : route('quote.product.store', $product)) }}" data-wait="Saving your answers" data-public-quote data-product="{{ $product }}">
                    @csrf
                    <input type="text" name="company_website" value="" class="sr-only" tabindex="-1" autocomplete="off" aria-hidden="true">
                    <h1>{{ $step['label'] }} <x-info-tip>Your answers are saved with this quotation. Cover is not issued on this page.</x-info-tip></h1>
                    @if (! empty($step['intro']))
                        <p class="hint">{{ $step['intro'] }}</p>
                    @endif
                    @if ($errors->any())
                        <div class="banner" role="alert">Check the answers below and try again.</div>
                    @endif
                    @php
                        $vehicleDetailsOpen = false;
                        $lastGroup = null;
                        $customerHelp = [
                            'occupation' => 'What is your current job?',
                            'employers_business' => 'What type of business does your employer operate?',
                            'employment_status' => 'What is your employment status?',
                            'licence_date' => 'Enter the date as DD/MM/YYYY.',
                            'uk_resident_since' => 'Enter the date as DD/MM/YYYY.',
                            'annual_mileage' => 'Whole miles for the year.',
                            'private_mileage' => $product === 'taxi' ? 'Miles that are not for taxi work.' : 'Miles that are not for business.',
                            'business_mileage' => $product === 'taxi' ? 'Miles for taxi work.' : 'Miles for business use.',
                            'house_number' => 'The house number or building name.',
                        ];
                    @endphp
                    @foreach ($step['fields'] as $field)
                        @continue(($field['type'] ?? '') === 'hidden')
                        @if ($product === 'taxi' && $stepKey === 'vehicle' && empty($field['lookup']) && ! $vehicleDetailsOpen)
                            <div data-vehicle-details>
                            @php $vehicleDetailsOpen = true; @endphp
                        @endif
                        @php
                            $currentValue = old($field['name'], $answers[$field['name']] ?? '');
                            $options = $field['options'] ?? [];
                            $associative = $options !== [] && array_keys($options) !== range(0, count($options) - 1);
                            $manualAddress = ! empty($field['manual_address']);
                            $showFields = $field['show_when_fields'] ?? (! empty($field['show_when']['field']) ? [$field['show_when']['field']] : []);
                            $showValues = $field['show_when_values'] ?? (! empty($field['show_when']['value']) ? [$field['show_when']['value']] : []);
                            $unlessField = (string) ($field['show_unless']['field'] ?? '');
                            $unlessValues = array_map('strval', is_array($field['show_unless']['values'] ?? null) ? $field['show_unless']['values'] : []);
                            $optionKeys = array_map(fn ($key) => strtolower((string) $key), array_keys($associative ? $options : []));
                            $binary = $associative && count($options) === 2 && (
                                (in_array('yes', $optionKeys, true) && in_array('no', $optionKeys, true))
                                || (in_array('y', $optionKeys, true) && in_array('n', $optionKeys, true))
                            );
                            if ($binary) {
                                $ordered = [];
                                foreach (['yes', 'Yes', 'y', 'Y', 'no', 'No', 'n', 'N'] as $preferred) {
                                    if (array_key_exists($preferred, $options)) {
                                        $ordered[$preferred] = $options[$preferred];
                                    }
                                }
                                $options = $ordered !== [] ? $ordered : $options;
                            }
                            $searchable = ! $binary && (($field['type'] ?? '') === 'select');
                            $help = (string) ($field['help'] ?? '');
                            if (isset($customerHelp[$field['name']])) {
                                $help = $customerHelp[$field['name']];
                            } elseif ($help !== '' && preg_match('/NVT|Open GI|MainOccupation|MainEmployment|retrieved|not sent|xsd|UQR|ABI|provider|Saved with your enquiry/i', $help) === 1) {
                                $help = '';
                            }
                            $group = $field['group'] ?? null;
                            $shown = $showFields === [];
                            foreach ($showFields as $parent) {
                                $chosen = (string) old($parent, $answers[$parent] ?? '');
                                if (in_array($chosen, $showValues, true) || ($chosen === 'Y' && in_array('yes', $showValues, true))) {
                                    $shown = true;
                                }
                            }
                            if ($unlessField !== '') {
                                $unlessChosen = (string) old($unlessField, $answers[$unlessField] ?? '');
                                if ($unlessChosen === '' || in_array($unlessChosen, $unlessValues, true)) {
                                    $shown = false;
                                }
                            }
                        @endphp
                        @if (is_string($group) && $group !== $lastGroup)
                            <h2 class="quote-group">{{ $group }}</h2>
                            @php $lastGroup = $group; @endphp
                        @endif
                        <div class="field" @if ($showFields !== []) data-show-when-fields="{{ implode(',', $showFields) }}" data-show-when-values="{{ implode(',', $showValues) }}" @endif @if ($unlessField !== '') data-show-unless-field="{{ $unlessField }}" data-show-unless-values="{{ implode(',', $unlessValues) }}" @endif @if ($manualAddress) data-address-field @endif @if (($manualAddress && $currentValue === '' && ! $errors->has($field['name'])) || (! $shown && ! $errors->has($field['name']))) hidden @endif>
                            @if (! empty($field['lookup']))
                                <div class="reg-lookup" data-vehicle-lookup-root data-lookup-url="{{ $product === 'private_car' ? ($vehicleLookupUrl ?? route('quote.private-car.vehicle')) : route('quote.taxi.vehicle') }}">
                                    <label for="{{ $field['name'] }}">{{ $field['label'] }}</label>
                                    <div class="reg-row">
                                        <input id="{{ $field['name'] }}" class="reg-plate" name="{{ $field['name'] }}" value="{{ $currentValue }}" autocomplete="off" spellcheck="false" data-lookup-registration>
                                        <button class="btn btn-primary" type="button" data-vehicle-search>
                                            <x-icon name="search" /> Search registration
                                        </button>
                                    </div>
                                    <p class="hint" data-vehicle-lookup-status role="status">{{ ! empty($nvtVehicleLookup) ? 'Search uses NVT for the vehicle details' : 'Search the registration, then confirm the vehicle.' }}</p>
                                    <article class="card card-pad vehicle-card" data-vehicle-card hidden>
                                        <p class="reg-plate reg-plate-display" data-vehicle-card-registration></p>
                                        <h2 data-vehicle-card-title></h2>
                                        <dl class="answer-list" data-vehicle-card-details></dl>
                                        <p>Is this your vehicle?</p>
                                        <div class="form-actions">
                                            <button class="btn btn-primary" type="button" data-vehicle-confirm>Yes, this is my vehicle</button>
                                            <button class="btn btn-secondary" type="button" data-vehicle-reject>This isn't my vehicle</button>
                                        </div>
                                    </article>
                                    <button class="btn btn-secondary" type="button" data-vehicle-manual>I don't know the registration</button>
                                </div>
                            @elseif ($binary || ($field['type'] ?? 'text') === 'choice')
                                <p id="label-{{ $field['name'] }}">{{ $field['label'] }}</p>
                                <div class="ask-choices is-binary" role="radiogroup" aria-labelledby="label-{{ $field['name'] }}">
                                    @foreach ($options as $value => $text)
                                        <label class="ask-choice is-tick">
                                            <input type="radio" name="{{ $field['name'] }}" value="{{ $associative ? $value : $text }}" @checked((string) $currentValue === (string) ($associative ? $value : $text))>
                                            <span>{{ $text }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            @else
                                <label for="{{ $field['name'] }}">{{ $field['label'] }}</label>
                                @if (($field['type'] ?? 'text') === 'select')
                                    @php
                                        $shortcut = is_array($field['code_shortcut'] ?? null) ? $field['code_shortcut'] : null;
                                        $shortcutCode = (string) ($shortcut['code'] ?? '');
                                        $shortcutReady = $associative && $shortcutCode !== '' && array_key_exists($shortcutCode, $options);
                                        $shortcutChosen = $shortcutReady && (string) $currentValue === $shortcutCode;
                                        $shortcutOther = $shortcutReady && (string) $currentValue !== '' && ! $shortcutChosen;
                                    @endphp
                                    @if ($shortcutReady)
                                        <div class="ask-choices is-binary" data-code-shortcut data-code-shortcut-value="{{ $shortcutCode }}">
                                            <label class="ask-choice is-tick">
                                                <input type="radio" name="code_mode_{{ $field['name'] }}" value="preset" @checked($shortcutChosen)>
                                                <span>{{ $shortcut['label'] }}</span>
                                            </label>
                                            <label class="ask-choice is-tick">
                                                <input type="radio" name="code_mode_{{ $field['name'] }}" value="other" @checked($shortcutOther)>
                                                <span>Other</span>
                                            </label>
                                        </div>
                                        <input type="hidden" name="{{ $field['name'] }}" value="{{ $shortcutCode }}" data-code-shortcut-preset @disabled(! $shortcutChosen)>
                                        <div data-code-shortcut-list @if (! $shortcutOther) hidden @endif>
                                    @endif
                                    <select id="{{ $field['name'] }}" name="{{ $field['name'] }}" @disabled($shortcutReady && ! $shortcutOther) @if ($searchable) data-searchable @endif>
                                        <option value="">{{ $searchable ? '' : 'Select' }}</option>
                                        @foreach ($options as $value => $text)
                                            @php $optionValue = $associative ? $value : $text; @endphp
                                            <option value="{{ $optionValue }}" @selected((string) $currentValue === (string) $optionValue)>{{ $associative ? $text : $text }}</option>
                                        @endforeach
                                    </select>
                                    @if ($shortcutReady)
                                        </div>
                                    @endif
                                    @include('quotations.partials.unmatched-list-answer', ['field' => $field, 'saved' => $currentValue])
                                @elseif (($field['type'] ?? 'text') === 'textarea')
                                    <textarea id="{{ $field['name'] }}" name="{{ $field['name'] }}" rows="4">{{ $currentValue }}</textarea>
                                @elseif (($field['type'] ?? 'text') === 'checkbox')
                                    <input id="{{ $field['name'] }}" type="checkbox" name="{{ $field['name'] }}" value="1" @checked($currentValue)>
                                @else
                                    <input id="{{ $field['name'] }}" type="{{ $field['type'] }}" name="{{ $field['name'] }}" value="{{ $currentValue }}" @if (in_array($field['name'], ['annual_mileage', 'private_mileage', 'business_mileage'], true)) data-mileage="{{ $field['name'] }}" @endif>
                                @endif
                            @endif
                            @if (! empty($field['address_lookup']))
                                <x-address-lookup postcode="{{ $field['name'] }}" line1="address_line_1" line2="address_line_2" town="city" :manual="in_array($product, ['taxi', 'private_car', 'home'], true)" />
                            @endif
                            @if ($help !== '')
                                <p class="hint">{{ $help }}</p>
                            @endif
                            @if ($field['name'] === 'business_mileage')
                                <p class="hint" data-mileage-total hidden></p>
                            @endif
                            @error($field['name'])<p class="field-error" role="alert">{{ $message }}</p>@enderror
                            <span class="field-tick" data-field-tick hidden>
                                <svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="8"/><path d="M4.2 8.2 6.7 10.6 11.6 5.6" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                <span class="sr-only">Completed</span>
                            </span>
                        </div>
                    @endforeach
                    @if ($vehicleDetailsOpen)
                        </div>
                    @endif
                    @foreach ($step['fields'] as $field)
                        @if (($field['type'] ?? '') === 'hidden')
                            <input type="hidden" name="{{ $field['name'] }}" value="{{ old($field['name'], $answers[$field['name']] ?? '') }}" data-vehicle-meta="{{ $field['name'] }}">
                        @endif
                    @endforeach
                    <div class="form-actions">
                        @if ($token && $stepKey !== array_key_first($steps))
                            <button class="btn btn-secondary" type="submit" name="direction" value="previous">Back</button>
                        @endif
                        <button class="btn btn-primary" type="submit" name="direction" value="next">Continue</button>
                    </div>
                </form>
            @endif
        </div>
        <aside class="card card-pad summary-panel">
            <h2>So far</h2>
            @php $shown = 0; @endphp
            <dl class="answer-list">
                @foreach ($quotation?->latestVersion?->proposal_data['answers'] ?? [] as $groupKey => $group)
                    @continue($groupKey === $stepKey || ! is_array($group))
                    @foreach ($group as $name => $value)
                        @if ($value !== null && $value !== '' && $shown < 8 && ! in_array($name, ['abi_code', 'wheel_plan', 'vehicle_entry', 'vehicle_details_source', 'vehicle_lookup_snapshot'], true))
                            @php $shown++; @endphp
                            <div><dt>{{ str_replace('_', ' ', $name) }}</dt><dd>{{ $value }}</dd></div>
                        @endif
                    @endforeach
                @endforeach
            </dl>
            @if ($shown === 0)
                <p class="hint">Your answers will appear here as you move through the quotation.</p>
            @endif
        </aside>
    </div>
    @endif
@endsection

@php
    $prompts = [
        'make' => ['What\'s the make?', 'The manufacturer named on the taxi.'],
        'model' => ['What\'s the model?', 'The model name, if you know it.'],
        'year' => ['What year was it registered?', null],
        'engine_size' => ['What\'s the engine size?', 'Enter the size in cc.'],
        'fuel' => ['What fuel does it use?', null],
        'transmission' => ['What gearbox does it have?', null],
        'estimated_value' => ['What\'s the taxi worth today?', 'Your estimate of the current value.'],
        'seats' => ['How many seats does it have?', 'Include the driver.'],
        'imported' => ['Was the taxi imported?', 'Choose yes if it was first registered outside the UK.'],
        'right_hand_drive' => ['Is it right-hand drive?', 'Most taxis on UK roads are.'],
    ];
    $internal = ['colour', 'wheel_plan', 'abi_code'];
    $answerFor = function (string $name) use ($answers): string {
        $value = old($name, $answers[$name] ?? '');
        $value = is_scalar($value) ? (string) $value : '';

        if ($name !== 'abi_code') {
            return $value;
        }

        $saved = trim($value);

        if ($saved !== '' && preg_match('/^0+$/', $saved) !== 1) {
            return $saved;
        }

        $snapshot = json_decode((string) ($answers['vehicle_lookup_snapshot'] ?? ''), true);
        $fromSnapshot = is_array($snapshot) ? trim((string) ($snapshot['abi_code'] ?? $snapshot['nvt_abi_code'] ?? '')) : '';

        return $fromSnapshot !== '' && preg_match('/^0+$/', $fromSnapshot) !== 1 ? $fromSnapshot : '';
    };
@endphp

<div class="ask">
    <div class="ask-layout">
        <div class="ask-column">
            <x-quote.progress :steps="$steps" :current="$stepKey" />
            @if (session('status'))
                <p class="ask-saved" role="status">{{ session('status') }}</p>
            @endif
            @if ($errors->any())
                <p class="ask-alert" role="alert">Check this answer and try again.</p>
            @endif
            <p class="ask-saved" data-ask-saved hidden>Saved on this device</p>
            <form method="post" action="{{ $token ? route('quote.resume.update', $token) : route('quote.product.store', $product) }}" data-questionnaire data-resume="{{ ($errors->any() || $answers !== []) ? '1' : '0' }}">
                @csrf
                <input type="text" name="company_website" value="" class="sr-only" tabindex="-1" autocomplete="off" aria-hidden="true">

                <x-quote.question id="registration" title="What's the registration number?" :hint="$step['intro']" :open="true">
                    <div class="reg-lookup" data-vehicle-lookup-root data-lookup-url="{{ route('quote.taxi.vehicle') }}">
                        <label class="sr-only" for="registration">Registration number</label>
                        <div class="plate-row">
                            <div class="plate">
                                <span class="plate-mark" aria-hidden="true">UK</span>
                                <input id="registration" name="registration" value="{{ $answerFor('registration') }}" autocomplete="off" spellcheck="false" data-lookup-registration>
                            </div>
                            <button class="btn btn-primary" type="button" data-vehicle-search>Search registration</button>
                        </div>
                        <p class="ask-status" data-vehicle-lookup-status role="status"></p>
                        <button class="ask-text-button" type="button" data-vehicle-manual>I don't know the registration</button>
                    </div>
                </x-quote.question>

                <x-quote.question id="confirm" title="Is this your taxi?" hint="Check the details we found. You can enter them yourself if this is not the right vehicle.">
                        <article class="vehicle-confirm" data-vehicle-card data-vehicle-technical="1" hidden>
                        <p class="plate plate-display" data-vehicle-card-registration></p>
                        <h2 data-vehicle-card-title></h2>
                        <dl class="vehicle-facts" data-vehicle-card-details></dl>
                    </article>
                    <div class="ask-choices">
                        <button class="ask-choice" type="button" data-vehicle-confirm>Yes, this is my vehicle</button>
                        <button class="ask-choice" type="button" data-vehicle-reject>This isn't my vehicle</button>
                    </div>
                </x-quote.question>

                @foreach ($step['fields'] as $field)
                    @continue(in_array($field['name'], ['registration', 'vehicle_entry', 'vehicle_details_source', 'vehicle_lookup_snapshot'], true))
                    @continue(in_array($field['name'], $internal, true) || ($field['type'] ?? '') === 'hidden')
                    @php
                        [$title, $hint] = $prompts[$field['name']] ?? [$field['label'], $field['help'] ?? null];
                        $currentValue = $answerFor($field['name']);
                        $options = $field['options'] ?? [];
                    @endphp
                    <x-quote.question :id="$field['name']" :title="$title" :hint="$hint">
                        @if (($field['type'] ?? 'text') === 'choice')
                            <p class="sr-only" id="ask-{{ $field['name'] }}">{{ $title }}</p>
                            <x-quote.choices :name="$field['name']" :options="$options" :selected="$currentValue" />
                        @elseif (($field['type'] ?? 'text') === 'select')
                            <label class="sr-only" for="{{ $field['name'] }}">{{ $title }}</label>
                            <select id="{{ $field['name'] }}" name="{{ $field['name'] }}">
                                <option value="">Choose</option>
                                @foreach ($options as $value => $text)
                                    <option value="{{ $value }}" @selected((string) $currentValue === (string) $value)>{{ $text }}</option>
                                @endforeach
                            </select>
                        @elseif ($field['name'] === 'estimated_value')
                            <label class="sr-only" for="estimated_value">Current value in pounds</label>
                            <div class="ask-money">
                                <span aria-hidden="true">£</span>
                                <input id="estimated_value" name="estimated_value" inputmode="decimal" value="{{ $currentValue }}" @if ($errors->has('estimated_value')) aria-invalid="true" aria-describedby="error-estimated_value" @endif>
                            </div>
                        @else
                            <label class="sr-only" for="{{ $field['name'] }}">{{ $title }}</label>
                            <input id="{{ $field['name'] }}" type="{{ ($field['type'] ?? 'text') === 'number' ? 'number' : 'text' }}" name="{{ $field['name'] }}" value="{{ $currentValue }}" @if ($field['name'] === 'year') min="1980" max="2100" @endif @if ($field['name'] === 'engine_size') min="1" max="20000" @endif @if ($field['name'] === 'seats') min="1" max="9" @endif @if ($errors->has($field['name'])) aria-invalid="true" aria-describedby="error-{{ $field['name'] }}" @endif>
                        @endif
                        @error($field['name'])<p class="field-error" id="error-{{ $field['name'] }}">{{ $message }}</p>@enderror
                    </x-quote.question>
                @endforeach

                @foreach ($step['fields'] as $field)
                    @if (($field['type'] ?? '') === 'hidden' || in_array($field['name'], $internal, true))
                        <input type="hidden" name="{{ $field['name'] }}" value="{{ $answerFor($field['name']) }}" @if (($field['type'] ?? '') === 'hidden') data-vehicle-meta="{{ $field['name'] }}" @endif>
                    @endif
                @endforeach

                <div class="ask-nav">
                    <button class="btn btn-secondary" type="button" data-ask-back hidden>Back</button>
                    <button class="btn btn-primary" type="submit" name="direction" value="next" data-ask-continue>Continue</button>
                </div>
            </form>
        </div>
        <aside class="ask-summary" data-ask-summary>
            <details>
                <summary>Your quote so far</summary>
                <p data-ask-summary-empty>Your answers will appear here.</p>
                <dl data-ask-summary-list></dl>
            </details>
        </aside>
    </div>
</div>
<noscript><style>.ask-screen[hidden]{display:block !important}</style></noscript>

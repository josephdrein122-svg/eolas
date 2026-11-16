<section class="card card-pad desk-lead">
    <h2>Re-quote</h2>
    <p>Open one section at a time and check it with the customer. Mark it All correct, then move on. Save and Re-Quote appears once every section is ticked. It asks the insurer panel again. It does not take payment or send anything to Open GI.</p>
</section>
@if ($answerSteps === [])
    <section class="card card-pad">
        <p class="muted">This quotation was not completed on the public taxi journey, so there is no answer set to amend here. The stored proposal is on the Quotation tab.</p>
    </section>
@else
    @php
        $storedAnswers = $quotation->latestVersion?->proposal_data['answers'] ?? [];
        $results = $quotation->latestVersion?->proposal_data['insurer_results'] ?? [];
        $activePart = request('part');
        $convictionsAnswer = (string) old('answers.convictions', $storedAnswers['history']['convictions'] ?? '');

        foreach ($answerSteps as $stepKey => $step) {
            foreach ($step['fields'] as $field) {
                if ($errors->has('answers.'.$field['name'])) {
                    $activePart = $stepKey;
                    break 2;
                }
            }
        }

        if (! isset($answerSteps[$activePart])) {
            $activePart = array_key_first($answerSteps);
        }

        $marks = [
            'vehicle' => 'car',
            'cover' => 'policy',
            'about' => 'users',
            'licence' => 'file',
            'history' => 'task',
            'convictions' => 'claim',
        ];
        $motions = [
            'vehicle' => 'taxi.gif',
            'cover' => 'shield.gif',
            'about' => 'profile.gif',
            'licence' => 'card.gif',
            'history' => 'insurance.gif',
        ];
    @endphp
    <form method="post" action="{{ route('quotations.answers.update', $quotation) }}" data-wait="Searching the insurer panel">
        @csrf
        @method('PUT')
        <input type="hidden" name="part" value="{{ $activePart }}" data-desk-part>
        <div class="desk" data-desk data-desk-quote="{{ $quotation->id }}">
            <nav class="desk-nav" aria-label="Quote sections">
                @foreach ($answerSteps as $stepKey => $step)
                    <button type="button" data-desk-open="{{ $stepKey }}" @class(['is-current' => $stepKey === $activePart]) @if ($stepKey === 'convictions' && $convictionsAnswer !== 'yes') hidden @endif aria-current="{{ $stepKey === $activePart ? 'true' : 'false' }}">
                        <x-icon :name="$marks[$stepKey] ?? 'file'" />
                        <span>{{ $step['label'] }}</span>
                        <span class="desk-tick" data-desk-tick hidden>
                            <x-icon name="check" />
                            <span class="sr-only">Checked</span>
                        </span>
                    </button>
                @endforeach
            </nav>
            <div class="desk-main">
                @foreach ($answerSteps as $stepKey => $step)
                    <section class="desk-card" id="quote-{{ $stepKey }}" data-desk-panel="{{ $stepKey }}"@if ($stepKey !== $activePart) hidden @endif>
                        <h2 class="desk-heading">
                            @if (isset($motions[$stepKey]))
                                <img src="{{ asset('brand/motion/'.$motions[$stepKey]) }}" alt="" width="42" height="42">
                            @endif
                            <span>{{ $step['label'] }}</span>
                        </h2>
                        @foreach ($step['fields'] as $field)
                            @php
                                $value = old('answers.'.$field['name'], $storedAnswers[$stepKey][$field['name']] ?? '');
                                $options = $field['options'] ?? [];
                                $associative = $options !== [] && array_keys($options) !== range(0, count($options) - 1);
                            @endphp
                            <div class="field">
                                <label for="answer-{{ $field['name'] }}">{{ $field['label'] }}</label>
                                @if (($field['type'] ?? 'text') === 'choice')
                                    <div class="ask-choices is-binary">
                                        @foreach ($options as $optionValue => $text)
                                            @php $storedValue = $associative ? $optionValue : $text; @endphp
                                            <label class="ask-choice is-tick">
                                                <input type="radio" name="answers[{{ $field['name'] }}]" value="{{ $storedValue }}" @checked((string) $value === (string) $storedValue)>
                                                <span>{{ $text }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                @elseif (($field['type'] ?? 'text') === 'select')
                                    <select id="answer-{{ $field['name'] }}" name="answers[{{ $field['name'] }}]">
                                        <option value="">Choose</option>
                                        @foreach ($options as $optionValue => $text)
                                            @php $storedValue = $associative ? $optionValue : $text; @endphp
                                            <option value="{{ $storedValue }}" @selected((string) $value === (string) $storedValue)>{{ $text }}</option>
                                        @endforeach
                                    </select>
                                @elseif (($field['type'] ?? 'text') === 'textarea')
                                    <textarea id="answer-{{ $field['name'] }}" name="answers[{{ $field['name'] }}]" rows="3">{{ $value }}</textarea>
                                @else
                                    <input id="answer-{{ $field['name'] }}" type="{{ in_array($field['type'] ?? 'text', ['date', 'email', 'number'], true) ? $field['type'] : 'text' }}" name="answers[{{ $field['name'] }}]" value="{{ $value }}">
                                @endif
                                @if (! empty($field['help']))<p class="hint">{{ $field['help'] }}</p>@endif
                                @error('answers.'.$field['name'])<p class="field-error">{{ $message }}</p>@enderror
                            </div>
                        @endforeach
                        <div class="desk-foot">
                            <button type="button" class="desk-ok" data-desk-confirm="{{ $stepKey }}" aria-pressed="false">All correct</button>
                        </div>
                    </section>
                @endforeach
                <p class="desk-save-note" data-desk-save-note>Mark each section All correct once you have checked it.</p>
                <button class="btn btn-primary" type="submit" data-desk-save hidden disabled>Save and Re-Quote</button>
            </div>
            <aside class="desk-rail">
                <h2>Quote results</h2>
                @include('quotations.partials.result-list', ['results' => $results, 'addons' => $quotation->latestVersion?->proposal_data['panel_addons'] ?? []])
            </aside>
        </div>
    </form>
@endif

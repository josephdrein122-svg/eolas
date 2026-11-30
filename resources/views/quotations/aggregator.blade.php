@extends('layouts.app')
@section('content')
    <div class="settings-desk">
        <header class="page-header">
            <div>
                <h1>Aggregator quote</h1>
                <p>This stands in for Compare the Market and the other aggregators. Saving it stores the taxi quote for an agent to find. No insurer is contacted and no price is requested from NVT.</p>
            </div>
            <div class="header-actions">
                <a class="btn btn-secondary" href="{{ route('quotations.index') }}">Quotes &amp; Sales</a>
            </div>
        </header>

        <form class="settings-stack" method="post" action="{{ route('quotations.aggregator.store') }}">
            @csrf
            @if ($errors->any())
                <p class="quote-save" role="alert">Please check the form. {{ $errors->first() }}</p>
            @endif
            @foreach ($sections as $section)
                <section class="card" aria-label="{{ $section['label'] }}">
                    <div class="settings-card-head">
                        <h2>{{ $section['label'] }}</h2>
                    </div>
                    <div class="settings-grid-2">
                        @foreach ($section['fields'] as $field)
                            @php
                                $name = 'answers['.$field['name'].']';
                                $value = old('answers.'.$field['name'], $defaults[$field['name']] ?? '');
                            @endphp
                            <label for="answers-{{ $field['name'] }}">
                                {{ $field['label'] }}
                                @if (($field['type'] ?? '') === 'select')
                                    <select id="answers-{{ $field['name'] }}" name="{{ $name }}">
                                        @foreach ($field['options'] as $option => $label)
                                            <option value="{{ $option }}" @selected((string) $value === (string) $option)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                @elseif (($field['type'] ?? '') === 'date')
                                    <input id="answers-{{ $field['name'] }}" type="date" name="{{ $name }}" value="{{ $value }}">
                                @else
                                    <input id="answers-{{ $field['name'] }}" name="{{ $name }}" value="{{ $value }}">
                                @endif
                            </label>
                        @endforeach
                    </div>
                </section>
            @endforeach
            <div class="settings-actions">
                <button class="btn btn-primary" type="submit">Store this aggregator quote</button>
            </div>
        </form>
    </div>
@endsection

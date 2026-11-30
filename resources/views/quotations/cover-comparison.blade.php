@extends('layouts.app')
@section('content')
    <div class="insight-desk">
    <header class="page-header">
        <div>
            <p><a href="{{ route('quotations.show', $quotation) }}">{{ $quotation->reference }}</a></p>
            <h1>Compare cover</h1>
            <p>Only reviewer-approved statements from the wording in force are shown as verified. This is not an insurer guarantee.</p>
        </div>
    </header>
    <form class="insight-panel insight-picker" method="get">
        @foreach ($options as $option)
            <label>
                <input type="checkbox" name="options[]" value="{{ $option->id }}" @checked(in_array($option->id, $selected, true))>
                <span>
                    <strong>{{ data_get($option->response_data, 'insurer_name') ?: 'Insurer not recorded' }}</strong>
                    {{ data_get($option->response_data, 'scheme') }}
                    {{ \App\Support\Money::format(\App\Support\Money::of($option->total)) }}
                </span>
            </label>
        @endforeach
        <button class="btn btn-primary" type="submit">Compare selected</button>
    </form>
    @if (count($selected) > 0 && count($selected) < 2)
        <p class="insight-note">Select at least two quotations.</p>
    @endif
    <div class="insight-compare">
        @foreach ($columns as $column)
            <article class="insight-panel">
                <h2>{{ $column['insurer'] }} · {{ $column['scheme'] }}</h2>
                <p>Customer price: {{ $column['customer_price'] }} ({{ $column['price_label'] }})</p>
                <p>Compulsory excess: {{ $column['compulsory_excess'] }}. Voluntary excess: {{ $column['voluntary_excess'] }}. Total excess: {{ $column['total_excess'] }}.</p>
                <p>{{ $column['documentation'] }}</p>
                @if ($column['document'])
                    <p><a href="{{ $column['document']['url'] }}">{{ $column['document']['name'] }}</a> · {{ $column['document']['window'] }}</p>
                @endif
                <div class="table-wrap">
                    <table>
                        <tbody>
                            @foreach ($column['features'] as $feature)
                                <tr>
                                    <th>{{ ucfirst($feature['feature']) }}</th>
                                    <td>{{ str_replace('_', ' ', $feature['verdict']) }}</td>
                                    <td>{{ $feature['statement'] }} @if ($feature['source'])<span class="insight-meta">{{ $feature['source'] }}</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="insight-meta">{{ $column['limitations'] }}</p>
            </article>
        @endforeach
    </div>
    </div>
@endsection

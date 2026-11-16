@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div><h1>Quotes & Sales</h1><p>Stored quotations for this brand. Opening a quotation does not contact an insurer.</p></div>
        <div><a class="btn" href="{{ route('quote-buy.index') }}">Quote & Buy administration</a> @can('create', App\Models\Quotation::class)<a class="btn btn-primary" href="{{ route('quotations.new') }}">New Quote</a> <a class="btn" href="{{ route('quotations.create') }}">Manual demonstration</a>@endcan</div>
    </header>
    <form class="filters" method="get">
        <input name="q" value="{{ request('q') }}" placeholder="Reference, customer or insurer" aria-label="Search quotations">
        <input name="insurer" value="{{ request('insurer') }}" placeholder="Selected insurer" aria-label="Selected insurer">
        <select name="status" aria-label="Quotation status">
            <option value="">All statuses</option>
            @foreach ($statuses as $status)
                <option value="{{ $status->value }}" @selected(request('status') === $status->value)>{{ $status->label() }}</option>
            @endforeach
            @foreach ($workflows as $workflow)
                <option value="workflow:{{ $workflow->value }}" @selected(request('status') === 'workflow:'.$workflow->value)>{{ $workflow->label() }}</option>
            @endforeach
        </select>
        <button class="btn btn-secondary" type="submit">Search</button>
    </form>
    <section class="card"><div class="table-wrap"><table>
        <thead><tr>
            <th><a href="{{ request()->fullUrlWithQuery(['sort' => 'reference', 'dir' => request('sort') === 'reference' && request('dir') !== 'asc' ? 'asc' : 'desc', 'page' => null]) }}">Quote reference</a></th>
            <th>Customer</th>
            <th>Vehicle</th>
            <th>Selected insurer</th>
            <th>Premium</th>
            <th>Excess</th>
            <th><a href="{{ request()->fullUrlWithQuery(['sort' => 'status', 'dir' => request('sort') === 'status' && request('dir') !== 'asc' ? 'asc' : 'desc', 'page' => null]) }}">Status</a></th>
        </tr></thead>
        <tbody>
        @forelse ($quotations as $quotation)
            @php
                $selection = $quotation->currentSelection;
                $values = $quotation->latestVersion?->proposal_data['motor_risk']['values'] ?? [];
                $labels = $quotation->latestVersion?->proposal_data['motor_risk']['selections'] ?? [];
                $make = is_array($labels['make'] ?? null) ? trim((string) ($labels['make']['label'] ?? '')) : '';
                $vehicle = trim($make.' '.($values['model'] ?? ''));
            @endphp
            <tr>
                <td><a href="{{ route('quotations.show', $quotation) }}">{{ $quotation->reference }}</a></td>
                <td>{{ $quotation->customer?->display_name ?? 'Not yet provided' }}</td>
                <td>{{ $vehicle !== '' ? $vehicle : ($quotation->product->name ?? '—') }}</td>
                <td>
                    @if ($selection)
                        {{ $selection->insurer_name }}
                    @elseif ($quotation->workflow_state?->value === 'broker_handoff_no_insurer')
                        Insurer not selected — broker quotation required
                    @else
                        Not selected
                    @endif
                </td>
                <td>{{ $selection ? money((string) $selection->annual_premium).' annual premium' : '—' }}</td>
                <td>{{ $selection && $selection->excess !== null ? money((string) $selection->excess).' total excess' : '—' }}</td>
                <td>{{ $quotation->workflowLabel() }}</td>
            </tr>
        @empty
            <tr><td colspan="7" class="empty">No quotations yet.</td></tr>
        @endforelse
        </tbody>
    </table></div>{{ $quotations->links() }}</section>
@endsection

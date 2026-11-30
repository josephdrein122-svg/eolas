@extends('layouts.app')
@section('content')

<style>
    .quotes-desk .quote-view {
        min-width: 70px;
            background: linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) padding-box padding-box, linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) border-box;
    }
    

a.btn.btn-primary {
  border-color: transparent;
  background: linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) padding-box padding-box, linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) border-box;
  color: #fff;
  box-shadow: 0 1px 2px rgba(0, 156, 219, 0.24);
}
a.btn.btn-primary {
  border: 0;
  background: linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) padding-box padding-box, linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) border-box;
  color: #fff;
  box-shadow: 0 16px 30px rgba(0, 156, 219, 0.20);
}

a.btn.btn-primary:hover:not(:disabled) {
  box-shadow: 0 18px 34px rgba(0, 156, 219, 0.28);
}

a.btn.btn-primary {
  position: relative;
  overflow: hidden;
  border: 2px solid transparent;
  background:
    linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) padding-box,
    linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) border-box;
  color: #fff;
  transform: none !important;
  box-shadow: none !important;
  z-index: 0;
  transition: color 0.35s ease;
}

a.btn.btn-primary::before {
  content: "";
  position: absolute;
  inset: 0;
  background: #fff;
  transform: translateX(-101%);
  transition: transform 0.42s ease;
  z-index: -1;
}

a.btn.btn-primary:hover:not(:disabled)::before {
  transform: translateX(0);
}

a.btn.btn-primary:hover:not(:disabled) {
  color: #009cdb;
  border: 2px solid #009cdb;
}

a.btn.btn-primary:hover:not(:disabled) {
  box-shadow: none !important;
  transform: none !important;
}

a.btn.btn-primary.is-disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

button.btn.btn-primary {
  border-color: transparent;
  background: linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) padding-box padding-box, linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) border-box;
  color: #fff;
  box-shadow: 0 1px 2px rgba(0, 156, 219, 0.24);
}
button.btn.btn-primary {
  border: 0;
  background: linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) padding-box padding-box, linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) border-box;
  color: #fff;
  box-shadow: 0 16px 30px rgba(0, 156, 219, 0.20);
}

button.btn.btn-primary:hover:not(:disabled){
  box-shadow: 0 18px 34px rgba(0, 156, 219, 0.28);
}

button.btn.btn-primary {
  position: relative;
  overflow: hidden;
  border: 2px solid transparent;
  background:
    linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) padding-box,
    linear-gradient(135deg, #009cdb 0%, #10b99f 58%, #2a8056 100%) border-box;
  color: #fff;
  transform: none !important;
  box-shadow: none !important;
  z-index: 0;
  transition: color 0.35s ease;
}

button.btn.btn-primary::before {
  content: "";
  position: absolute;
  inset: 0;
  background: #fff;
  transform: translateX(-101%);
  transition: transform 0.42s ease;
  z-index: -1;
}

button.btn.btn-primary:hover:not(:disabled)::before {
  transform: translateX(0);
}

button.btn.btn-primary:hover:not(:disabled) {
  color: #009cdb;
}

button.btn.btn-primary:hover:not(:disabled),
.button.ghost:hover:not(:disabled) {
  box-shadow: none !important;
  transform: none !important;
}

button.btn.btn-primary.is-disabled,
.button.ghost.is-disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

</style>
<div class="quotes-desk">

        <header class="page-header">
            <div>
                <h1>Quotes &amp; Sales <x-info-tip>Opening a quotation does not contact an insurer.</x-info-tip></h1>
                <p>Quotations for this brand.</p>
            </div>
            <div class="header-actions">
                <a class="btn btn-secondary" href="{{ route('quote-buy.index') }}">Quote &amp; Buy</a>
                @can('create', App\Models\Quotation::class)
                    <a class="btn btn-secondary" href="{{ route('quotations.aggregator') }}">Aggregator quote</a>
                    <a class="btn btn-primary" href="{{ route('quotations.new') }}">+ New Quote</a>
                    <a class="btn btn-secondary" href="{{ route('quotations.create') }}" style="display:none;">Manual quotation</a>
                @endcan
            </div>
        </header>

        <form class="quotes-filters" method="get" aria-label="Search and filter quotations">
            <input class="search-main" name="q" value="{{ request('q') }}" placeholder="Reference, name, postcode or insurer" aria-label="Reference, name, postcode or insurer">
            <input type="date" name="quoted_on" value="{{ request('quoted_on') }}" aria-label="Date the quote came in">
            <input name="insurer" value="{{ request('insurer') }}" placeholder="Selected insurer" aria-label="Selected insurer">
            @if ($esignFilter ?? false)
                <select name="esign" aria-label="E-signature">
                    <option value="">All e-signature states</option>
                    <option value="awaiting" @selected(request('esign') === 'awaiting')>Awaiting E-Signatures</option>
                </select>
            @endif
            <select name="status" aria-label="Status">
                <option value="">All statuses</option>
                @foreach ($statuses as $status)
                    <option value="{{ $status->value }}" @selected(request('status') === $status->value)>{{ $status->label() }}</option>
                @endforeach
                @foreach ($workflows as $workflow)
                    <option value="workflow:{{ $workflow->value }}" @selected(request('status') === 'workflow:'.$workflow->value)>{{ $workflow->label() }}</option>
                @endforeach
            </select>
            <button class="btn btn-primary" type="submit">Search</button>
        </form>

        <section class="quotes-table" aria-label="Quotations list">
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th><a href="{{ request()->fullUrlWithQuery(['sort' => 'reference', 'dir' => request('sort') === 'reference' && request('dir') !== 'asc' ? 'asc' : 'desc', 'page' => null]) }}">Quote reference</a></th>
                            <th>Customer</th>
                            <th>Vehicle</th>
                            <th>Selected insurer</th>
                            <th>Premium</th>
                            <th><a href="{{ request()->fullUrlWithQuery(['sort' => 'status', 'dir' => request('sort') === 'status' && request('dir') !== 'asc' ? 'asc' : 'desc', 'page' => null]) }}">Status</a></th>
                            <th class="quote-action">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse ($quotations as $quotation)
                        @php
                            $selection = $quotation->currentSelection;
                            $values = $quotation->latestVersion?->proposal_data['motor_risk']['values'] ?? [];
                            $labels = $quotation->latestVersion?->proposal_data['motor_risk']['selections'] ?? [];
                            $make = is_array($labels['make'] ?? null) ? trim((string) ($labels['make']['label'] ?? '')) : '';
                            $vehicle = trim($make.' '.($values['model'] ?? ''));
                            $recordedVehicle = is_array($quotation->latestVersion?->proposal_data['answers']['vehicle'] ?? null)
                                ? $quotation->latestVersion->proposal_data['answers']['vehicle']
                                : [];

                            if ($vehicle === '') {
                                $vehicle = trim((string) (($recordedVehicle['make'] ?? '').' '.($recordedVehicle['model'] ?? '')));
                            }

                            if ($vehicle === '') {
                                $vehicle = trim((string) ($quotation->latestVersion?->proposal_data['home_risk']['values']['risk_address'] ?? ''));
                            }

                            $tone = match ($quotation->workflow_state?->value) {
                                'quote_selected', 'purchase_simulated', 'broker_transfer_simulated' => 'is-green',
                                'draft', 'ready_for_rating', 'purchase_pending' => 'is-amber',
                                default => 'is-slate',
                            };
                        @endphp
                        <tr>
                            <td>
                                <span class="quote-ref">{{ $quotation->reference }}</span>
                                @if ($broker = $quotation->operationalBrokerReference())
                                    <div class="meta-line">Broker Ref {{ $broker }}</div>
                                @endif
                            </td>
                            <td>{{ $quotation->customer?->display_name ?? 'Not yet provided' }}</td>
                            <td>{{ $vehicle !== '' ? $vehicle : ($quotation->product->name ?? '—') }}</td>
                            <td @class(['is-muted' => ! $selection])>
                                @if ($selection)
                                    {{ $selection->insurer_name }}
                                @elseif ($quotation->workflow_state?->value === 'broker_handoff_no_insurer')
                                    Insurer not selected — broker quotation required
                                @else
                                    Not selected
                                @endif
                            </td>
                            <td>
                                @if ($selection)
                                    <div>{{ money((string) $selection->annual_premium) }}</div>
                                    <div class="meta-line">annual premium</div>
                                @else
                                    —
                                @endif
                            </td>
                            <td><span class="status-chip"><i class="work-dot {{ $tone }}"></i>{{ $quotation->workflowLabel() }}</span></td>
                            <td class="quote-action">
                                <a class="btn btn-primary quote-view" href="{{ route('quotations.show', $quotation) }}">View ↗</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No quotations yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        {{ $quotations->links() }}
    </div>
@endsection

@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Finance <x-info-tip>Premium transactions recorded for {{ $currentBrand->name }}.</x-info-tip></h1><p>Transactions for {{ $currentBrand->name }}.</p></div></header>
    <div class="banner">Eòlas does not store payment card details and does not take payments in this phase.</div>
    <section class="card"><div class="table-wrap"><table>
        <thead><tr><th>Policy</th><th>Type</th><th>Effective</th><th>Net</th></tr></thead>
        <tbody>
        @forelse ($transactions as $transaction)
            <tr><td>{{ $transaction->policy?->policy_number }}</td><td>{{ $transaction->type }}</td><td>{{ uk_date($transaction->effective_date) }}</td><td>{{ money($transaction->net_amount) }}</td></tr>
        @empty
            <tr><td colspan="4" class="empty">No transactions.</td></tr>
        @endforelse
        </tbody>
    </table></div>{{ $transactions->links() }}</section>
@endsection

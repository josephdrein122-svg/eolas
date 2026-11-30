@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div><h1>Policies <x-info-tip>Policies held for this brand. Cover follows the status on each record.</x-info-tip></h1><p>Policies for {{ $currentBrand->name }}.</p></div>
        @can('create', App\Models\InsurancePolicy::class)<a class="btn btn-primary" href="{{ route('policies.create') }}">New policy</a>@endcan
    </header>
    <section class="card"><div class="table-wrap"><table>
        <thead><tr><th>Policy</th><th>Customer</th><th>Product</th><th>Status</th><th>Renewal</th></tr></thead>
        <tbody>
        @forelse ($policies as $policy)
            <tr>
                <td><a href="{{ route('policies.show', $policy) }}">{{ $policy->policy_number }}</a></td>
                <td><a href="{{ route('customers.show', $policy->customer) }}">{{ $policy->customer->display_name }}</a></td>
                <td>{{ $policy->product->name }}</td>
                <td><span @class(['status-pill', 'is-active' => in_array($policy->status->value, ['live', 'simulated'], true), 'is-pending' => $policy->status->value === 'pending', 'is-muted' => in_array($policy->status->value, ['lapsed', 'cancelled'], true)])>{{ $policy->status->label() }}</span></td>
                <td>{{ uk_date($policy->renewal_date) }}</td>
            </tr>
        @empty
            <tr><td colspan="5" class="empty">No policies yet.</td></tr>
        @endforelse
        </tbody>
    </table></div>{{ $policies->links() }}</section>
@endsection

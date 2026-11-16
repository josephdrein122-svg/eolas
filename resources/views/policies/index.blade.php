@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div><h1>Policies</h1><p>Demonstration policies and their versions. No insurer transaction has been sent.</p></div>
        @can('create', App\Models\InsurancePolicy::class)<a class="btn btn-primary" href="{{ route('policies.create') }}">New policy</a>@endcan
    </header>
    <section class="card"><div class="table-wrap"><table>
        <thead><tr><th>Policy</th><th>Customer</th><th>Product</th><th>Status</th><th>Renewal</th></tr></thead>
        <tbody>
        @forelse ($policies as $policy)
            <tr>
                <td><a href="{{ route('policies.show', $policy) }}">{{ $policy->policy_number }}</a></td>
                <td>{{ $policy->customer->display_name }}</td>
                <td>{{ $policy->product->name }}</td>
                <td>{{ $policy->status->label() }}</td>
                <td>{{ uk_date($policy->renewal_date) }}</td>
            </tr>
        @empty
            <tr><td colspan="5" class="empty">No policies yet.</td></tr>
        @endforelse
        </tbody>
    </table></div>{{ $policies->links() }}</section>
@endsection

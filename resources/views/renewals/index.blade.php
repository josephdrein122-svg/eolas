@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Renewals <x-info-tip>Renewals coming due for {{ $currentBrand->name }}.</x-info-tip></h1><p>Upcoming renewal work.</p></div></header>
    <section class="card"><div class="table-wrap"><table>
        <thead><tr><th>Policy</th><th>Customer</th><th>Renewal date</th><th>Status</th></tr></thead>
        <tbody>
        @forelse ($renewals as $renewal)
            <tr>
                <td><a href="{{ route('policies.show', $renewal->policy) }}">{{ $renewal->policy->policy_number }}</a></td>
                <td>{{ $renewal->policy->customer->display_name }}</td>
                <td>{{ uk_date($renewal->renewal_date) }}</td>
                <td>{{ $renewal->status->label() }}</td>
            </tr>
        @empty
            <tr><td colspan="4" class="empty">No renewals in this brand.</td></tr>
        @endforelse
        </tbody>
    </table></div>{{ $renewals->links() }}</section>
@endsection

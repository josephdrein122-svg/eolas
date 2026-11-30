@extends('layouts.portal')
@section('content')
    <h1>My policies <x-info-tip>A policy listed here is the record held for your account.</x-info-tip></h1>
    @if ($policies->isEmpty())
        <p class="empty-state">You have no policies to view.</p>
    @else
        <section class="card"><div class="table-wrap"><table>
            <thead><tr><th>Policy</th><th>Product</th><th>Status</th><th>Start</th></tr></thead>
            <tbody>
            @foreach ($policies as $policy)
                <tr>
                    <td>{{ $policy->policy_number }}</td>
                    <td>{{ $policy->product?->name }}</td>
                    <td>{{ $policy->status->label() }}</td>
                    <td>{{ uk_date($policy->inception_date) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div></section>
    @endif
@endsection

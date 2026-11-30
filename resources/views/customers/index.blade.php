@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div><h1>Customers <x-info-tip>Individuals and organisations for {{ $currentBrand->name }}.</x-info-tip></h1><p>Customer records for {{ $currentBrand->name }}.</p></div>
        @can('create', App\Models\Customer::class)
            <a class="btn btn-primary" href="{{ route('customers.create') }}">New customer</a>
        @endcan
    </header>
    @if ($openGiAllowed)
        <nav class="tabs quote-sections quote-sections-compact" aria-label="Customer search">
            <a @class(['active' => $searchSource !== 'open-gi']) href="{{ route('customers.index') }}">Eòlas</a>
            <a @class(['active' => $searchSource === 'open-gi']) href="{{ route('customers.index', ['source' => 'open-gi']) }}">Open GI</a>
        </nav>
    @endif
    @if ($searchSource === 'open-gi')
        @include('customers.open-gi')
    @else
        <form class="filters" method="get">
            <input name="q" value="{{ request('q') }}" placeholder="Name, email, reference, postcode" aria-label="Search customers">
            <select name="type" aria-label="Customer type">
                <option value="">All types</option>
                @foreach ($types as $type)
                    <option value="{{ $type->value }}" @selected(request('type') === $type->value)>{{ $type->label() }}</option>
                @endforeach
            </select>
            <select name="file" aria-label="Customer file">
                <option value="">All files</option>
                <option value="live" @selected(request('file') === 'live')>Live customers</option>
                <option value="quotes" @selected(request('file') === 'quotes')>Quotes only</option>
            </select>
            <button class="btn btn-secondary" type="submit">Search</button>
        </form>
        <section class="card">
            <div class="table-wrap">
                <table>
                    <thead><tr>
                        <th><a href="{{ request()->fullUrlWithQuery(['sort' => 'display_name', 'dir' => request('sort') === 'display_name' && request('dir') !== 'desc' ? 'desc' : 'asc', 'page' => null]) }}">Customer</a></th>
                        <th><a href="{{ request()->fullUrlWithQuery(['sort' => 'type', 'dir' => request('sort') === 'type' && request('dir') !== 'desc' ? 'desc' : 'asc', 'page' => null]) }}">Type</a></th>
                        <th>Contact</th>
                        <th>File</th>
                        <th><a href="{{ request()->fullUrlWithQuery(['sort' => 'status', 'dir' => request('sort') === 'status' && request('dir') !== 'desc' ? 'desc' : 'asc', 'page' => null]) }}">Status</a></th>
                    </tr></thead>
                    <tbody>
                    @forelse ($customers as $customer)
                        <tr>
                            <td><a href="{{ route('customers.show', $customer) }}">{{ $customer->display_name }}</a><div class="muted">{{ $customer->reference }}</div></td>
                            <td>{{ $customer->type->label() }}</td>
                            <td>{{ $customer->email ?: $customer->phone ?: '—' }}</td>
                            <td>
                                @if ($customer->live_policies_count > 0)
                                    <span class="status-pill is-active">Live · {{ $customer->live_policies_count }} {{ \Illuminate\Support\Str::plural('policy', $customer->live_policies_count) }}</span>
                                @elseif ($customer->quotations_count > 0)
                                    <span class="status-pill is-pending">Quotes only · {{ $customer->quotations_count }}</span>
                                @else
                                    <span class="status-pill is-muted">No quotes</span>
                                @endif
                            </td>
                            <td><span class="status-pill is-muted">{{ $customer->status->label() }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty">No customers match this search.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            {{ $customers->links() }}
        </section>
    @endif
@endsection

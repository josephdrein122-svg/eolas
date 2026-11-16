@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div><h1>Customers</h1><p>Individuals and organisations for {{ $currentBrand->name }}.</p></div>
        @can('create', App\Models\Customer::class)
            <a class="btn btn-primary" href="{{ route('customers.create') }}">New customer</a>
        @endcan
    </header>
    <form class="filters" method="get">
        <input name="q" value="{{ request('q') }}" placeholder="Name, email, reference, postcode" aria-label="Search customers">
        <select name="type" aria-label="Customer type">
            <option value="">All types</option>
            @foreach ($types as $type)
                <option value="{{ $type->value }}" @selected(request('type') === $type->value)>{{ $type->label() }}</option>
            @endforeach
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
                    <th><a href="{{ request()->fullUrlWithQuery(['sort' => 'status', 'dir' => request('sort') === 'status' && request('dir') !== 'desc' ? 'desc' : 'asc', 'page' => null]) }}">Status</a></th>
                </tr></thead>
                <tbody>
                @forelse ($customers as $customer)
                    <tr>
                        <td><a href="{{ route('customers.show', $customer) }}">{{ $customer->display_name }}</a><div class="muted">{{ $customer->reference }}</div></td>
                        <td>{{ $customer->type->label() }}</td>
                        <td>{{ $customer->email ?: $customer->phone ?: '—' }}</td>
                        <td><span class="badge">{{ $customer->status->label() }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="empty">No customers match this search.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $customers->links() }}
    </section>
@endsection

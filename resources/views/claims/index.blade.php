@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>Claims & complaints <x-info-tip>A register of claims and complaints for this brand.</x-info-tip></h1><p>Claims and complaints for {{ $currentBrand->name }}.</p></div></header>
    @can('create', App\Models\Claim::class)
        <form class="card card-pad" method="post" action="{{ route('claims.store') }}">
            @csrf
            <div class="form-grid">
                <div class="field"><label>Type</label><select name="type"><option value="claim">Claim</option><option value="complaint">Complaint</option></select></div>
                <div class="field"><label>Customer</label><select name="customer_id"><option value="">None</option>@foreach ($customers as $customer)<option value="{{ $customer->id }}">{{ $customer->display_name }}</option>@endforeach</select></div>
            </div>
            <div class="field"><label>Summary</label><input name="summary" required></div>
            <button class="btn btn-primary" type="submit">Add record</button>
        </form>
    @endcan
    <section class="card"><div class="table-wrap"><table><tbody>
        @forelse ($claims as $claim)
            <tr><td>{{ $claim->reference }}</td><td>{{ $claim->type }}</td><td>{{ $claim->summary }}</td><td>{{ $claim->status }}</td></tr>
        @empty
            <tr><td class="empty">The register is empty.</td></tr>
        @endforelse
    </tbody></table></div>{{ $claims->links() }}</section>
@endsection

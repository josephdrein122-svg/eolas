@extends('layouts.portal')
@section('content')
    <header class="page-header">
        <div>
            <h1>Hello {{ $customer->display_name }} <x-info-tip>Policies and documents shared with you appear here.</x-info-tip></h1>
            <p>Your policies and documents are listed here.</p>
        </div>
    </header>
    <div class="portal-grid">
        <a class="card card-pad" href="{{ route('portal.policies') }}">
            <h2>Policies</h2>
            @if ($policies->isEmpty())
                <p class="muted">You have no policies to view.</p>
            @else
                <p class="muted">{{ $policies->count() }} {{ \Illuminate\Support\Str::plural('policy', $policies->count()) }}</p>
            @endif
        </a>
        <a class="card card-pad" href="{{ route('portal.documents') }}">
            <h2>Documents</h2>
            <p class="muted">Policy documents available for download.</p>
        </a>
        <a class="card card-pad" href="{{ route('portal.support') }}">
            <h2>Support</h2>
            <p class="muted">Contact the team who arranged your policy.</p>
        </a>
    </div>
    @php $address = $customer->addresses->firstWhere('is_primary', true) ?? $customer->addresses->first(); @endphp
    <section class="card card-pad" style="margin-top:16px">
        <h2>Your address</h2>
        <form method="post" action="{{ route('portal.address') }}">
            @csrf
            <x-address-lookup postcode="postcode" line1="line_1" line2="line_2" town="city" />
            <div class="form-grid">
                <div class="field"><label for="line_1">Address line 1</label><input id="line_1" name="line_1" value="{{ old('line_1', $address?->line_1) }}" required></div>
                <div class="field"><label for="line_2">Address line 2</label><input id="line_2" name="line_2" value="{{ old('line_2', $address?->line_2) }}"></div>
                <div class="field"><label for="city">Town or city</label><input id="city" name="city" value="{{ old('city', $address?->city) }}"></div>
                <div class="field"><label for="postcode">Postcode</label><input id="postcode" name="postcode" value="{{ old('postcode', $address?->postcode) }}"></div>
            </div>
            <button class="btn btn-primary" type="submit">Save address</button>
        </form>
    </section>
    @unless ($policies->isEmpty())
        <section class="card" style="margin-top:16px">
            <div class="table-wrap"><table>
                <thead><tr><th>Policy</th><th>Product</th><th>Status</th></tr></thead>
                <tbody>
                @foreach ($policies as $policy)
                    <tr>
                        <td>{{ $policy->policy_number }}</td>
                        <td>{{ $policy->product?->name }}</td>
                        <td>{{ $policy->status->label() }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
    @endunless
@endsection

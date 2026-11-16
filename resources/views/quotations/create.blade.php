@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>New demonstration quotation</h1><p>Premiums entered here are manual. No rating service or insurer is called.</p></div></header>
    <form class="card card-pad" method="post" action="{{ route('quotations.store') }}">
        @csrf
        <div class="form-grid">
            <div class="field"><label>Customer</label><select name="customer_id" required>@foreach ($customers as $customer)<option value="{{ $customer->id }}" @selected(old('customer_id', $selectedCustomer) == $customer->id)>{{ $customer->display_name }}</option>@endforeach</select></div>
            <div class="field"><label>Product</label><select name="product_id" required>@foreach ($products as $product)<option value="{{ $product->id }}">{{ $product->name }}</option>@endforeach</select></div>
            <div class="field"><label>Inception</label><input type="date" name="inception_date" value="{{ old('inception_date', now()->toDateString()) }}" required></div>
            <div class="field"><label>Expiry</label><input type="date" name="expiry_date" value="{{ old('expiry_date') }}"></div>
            <div class="field"><label>Demonstration insurer</label><select name="insurer_id"><option value="">None</option>@foreach ($insurers as $insurer)<option value="{{ $insurer->id }}">{{ $insurer->name }}</option>@endforeach</select></div>
            <div class="field"><label>Scheme</label><select name="scheme_id"><option value="">None</option>@foreach ($insurers as $insurer)@foreach ($insurer->schemes as $scheme)<option value="{{ $scheme->id }}">{{ $scheme->name }}</option>@endforeach @endforeach</select></div>
            <div class="field"><label>Gross premium</label><input name="gross_premium" inputmode="decimal" value="{{ old('gross_premium') }}"></div>
            <div class="field"><label>IPT</label><input name="ipt" inputmode="decimal" value="{{ old('ipt') }}"></div>
            <div class="field"><label>Fees</label><input name="fees" inputmode="decimal" value="{{ old('fees') }}"></div>
        </div>
        <div class="field"><label>Risk summary</label><textarea name="risk_summary" rows="4">{{ old('risk_summary') }}</textarea></div>
        <div class="field"><label>Vehicle registration</label><input name="vehicle_registration" value="{{ old('vehicle_registration') }}"></div>
        <button class="btn btn-primary" type="submit">Create quotation</button>
    </form>
@endsection

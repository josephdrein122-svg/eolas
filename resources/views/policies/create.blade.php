@extends('layouts.app')
@section('content')
    <header class="page-header"><div><h1>New policy <x-info-tip>Saves the policy on the customer file. No card payment is taken from this screen.</x-info-tip></h1><p>Record a policy for the customer.</p></div></header>
    <form class="card card-pad" method="post" action="{{ route('policies.store') }}">
        @csrf
        @if ($quotation)
            <input type="hidden" name="quotation_id" value="{{ $quotation->id }}">
            <p>From quotation {{ $quotation->reference }} for {{ $quotation->customer?->display_name ?? 'Not yet provided' }}.</p>
        @else
            <div class="field">
                <label for="customer_id">Customer</label>
                <select id="customer_id" name="customer_id" required>
                    @foreach ($customers as $customer)
                        <option value="{{ $customer->id }}" @selected((string) old('customer_id', request('customer')) === (string) $customer->id)>{{ $customer->display_name }}</option>
                    @endforeach
                </select>
                @error('customer_id')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="field">
                <label for="product_id">Product</label>
                <select id="product_id" name="product_id" required>
                    @foreach ($products as $product)
                        <option value="{{ $product->id }}" @selected(old('product_id') === $product->id)>{{ $product->name }}</option>
                    @endforeach
                </select>
                @error('product_id')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
        @endif
        <div class="form-grid">
            <div class="field">
                <label for="insurer_id">Insurer</label>
                <select id="insurer_id" name="insurer_id" required>
                    @foreach ($insurers as $insurer)
                        <option value="{{ $insurer->id }}" @selected(old('insurer_id') === $insurer->id)>{{ $insurer->name }}</option>
                    @endforeach
                </select>
                @error('insurer_id')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="field">
                <label for="scheme_id">Scheme</label>
                <select id="scheme_id" name="scheme_id">
                    <option value="">None</option>
                    @foreach ($insurers as $insurer)
                        @foreach ($insurer->schemes as $scheme)
                            <option value="{{ $scheme->id }}" @selected(old('scheme_id') === $scheme->id)>{{ $scheme->name }}</option>
                        @endforeach
                    @endforeach
                </select>
                @error('scheme_id')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="field">
                <label for="policy_status">Status</label>
                <select id="policy_status" name="status">
                    <option value="pending" @selected(old('status', 'pending') === 'pending')>Pending — customer file record</option>
                    <option value="live" @selected(old('status') === 'live')>Live — existing in-force policy</option>
                    <option value="lapsed" @selected(old('status') === 'lapsed')>Lapsed</option>
                    <option value="cancelled" @selected(old('status') === 'cancelled')>Cancelled</option>
                </select>
                <p class="hint">Pending stores the policy on the customer file. Live records an existing in-force policy. Neither choice contacts an insurer.</p>
                @error('status')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="field">
                <label for="inception_date">Inception date</label>
                <input id="inception_date" type="date" name="inception_date" value="{{ old('inception_date', $quotation?->inception_date?->toDateString()) }}" @error('inception_date') aria-invalid="true" @enderror>
                @error('inception_date')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="field">
                <label for="expiry_date">Expiry date</label>
                <input id="expiry_date" type="date" name="expiry_date" value="{{ old('expiry_date', $quotation?->expiry_date?->toDateString()) }}" @error('expiry_date') aria-invalid="true" @enderror>
                @error('expiry_date')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="field"><label for="gross_premium">Gross premium</label><input id="gross_premium" name="gross_premium" inputmode="decimal" value="{{ old('gross_premium', $quotation?->latestVersion?->gross_premium) }}">@error('gross_premium')<p class="field-error" role="alert">{{ $message }}</p>@enderror</div>
            <div class="field"><label for="ipt">IPT</label><input id="ipt" name="ipt" inputmode="decimal" value="{{ old('ipt', $quotation?->latestVersion?->ipt) }}">@error('ipt')<p class="field-error" role="alert">{{ $message }}</p>@enderror</div>
            <div class="field"><label for="fees">Fees</label><input id="fees" name="fees" inputmode="decimal" value="{{ old('fees', $quotation?->latestVersion?->fees) }}">@error('fees')<p class="field-error" role="alert">{{ $message }}</p>@enderror</div>
        </div>
        @error('quotation_id')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        <button class="btn btn-primary" type="submit">Create policy</button>
    </form>
@endsection

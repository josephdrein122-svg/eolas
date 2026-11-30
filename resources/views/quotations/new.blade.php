@extends('layouts.app')
@section('content')
    <header class="page-header">
        <div>
            <h1>New Quote <x-info-tip>Start a quotation for a telephone enquiry. No insurer is contacted from this screen.</x-info-tip></h1>
            <p>Choose the customer and product.</p>
        </div>
    </header>
    @php
        $matchRows = collect($matches)->map(function (mixed $match): array {
            if (is_string($match)) {
                return ['id' => '', 'name' => $match, 'reference' => '', 'email' => ''];
            }

            return [
                'id' => (string) ($match['id'] ?? ''),
                'name' => (string) ($match['name'] ?? ''),
                'reference' => (string) ($match['reference'] ?? ''),
                'email' => (string) ($match['email'] ?? ''),
            ];
        })->filter(fn (array $match): bool => $match['name'] !== '')->values();
    @endphp
    <form id="new-quote-form" class="card card-pad" method="post" action="{{ route('quotations.new.store') }}" data-wait="Starting the quotation">
        @csrf
        <div class="form-grid">
            <div class="field">
                <label for="product_id">Product</label>
                <select id="product_id" name="product_id" required data-searchable>
                    <option value="">Choose a product</option>
                    @foreach ($products as $product)
                        @php
                            $state = $productStates[$product->id]['state'] ?? 'unavailable';
                            $statusLabel = match ($state) {
                                'switched_off', 'rating_disabled' => 'rating switched off',
                                'provider_not_configured' => 'provider not configured',
                                'ready_to_rate' => 'Live Open GI',
                                'mapping_incomplete' => 'mapping incomplete',
                                'broker_not_authorised' => 'not offered by this broker',
                                'not_internal' => 'priced outside Eòlas',
                                'configured' => 'configured',
                                default => 'draft, rating not connected',
                            };
                        @endphp
                        <option value="{{ $product->id }}" data-status="{{ $productStates[$product->id]['detail'] ?? '' }}" @selected((string) old('product_id', $selectedProductId ?? '') === (string) $product->id)>{{ $product->name }} — {{ $statusLabel }}</option>
                    @endforeach
                </select>
                <p id="product-status" role="status"></p>
                <button class="btn" type="button" data-clear-product>Clear product</button>
                <p class="hint">Products available to this broker and your account.</p>
            </div>
            <div class="field" data-customer-search data-search-url="{{ route('quotations.customers.search') }}">
                <label for="customer_search">Existing customer</label>
                <div class="combo">
                    <input id="customer_search" type="search" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="customer_search_list" placeholder="Type at least four characters" value="{{ $selectedCustomer?->display_name }}">
                    <ul id="customer_search_list" class="combo-list" role="listbox" hidden></ul>
                </div>
                <input type="hidden" name="customer_id" id="customer_id" value="{{ old('customer_id', $selectedCustomer?->id) }}">
                <p class="hint" id="customer_search_status" role="status">@if ($selectedCustomer)Selected: {{ $selectedCustomer->display_name }} · {{ $selectedCustomer->reference }}@if ($selectedCustomer->email) · {{ $selectedCustomer->email }}@endif @else Search by the start of the name, reference, email, or postcode. Leave this blank to create a new customer.@endif</p>
                <button class="btn" type="button" data-customer-clear>Create a new customer</button>
            </div>
            <div class="field">
                <label for="first_name">First name</label>
                <input id="first_name" name="first_name" value="{{ old('first_name') }}" maxlength="80">
            </div>
            <div class="field">
                <label for="last_name">Surname</label>
                <input id="last_name" name="last_name" value="{{ old('last_name') }}" maxlength="80">
            </div>
            <div class="field">
                <label for="email">Email</label>
                <input id="email" name="email" type="email" value="{{ old('email') }}" maxlength="150">
            </div>
            <div class="field">
                <label for="phone">Telephone</label>
                <input id="phone" name="phone" value="{{ old('phone') }}" maxlength="30">
            </div>
        </div>
        @if ($matchRows->isNotEmpty())
            <section class="match-panel" aria-labelledby="possible-customers">
                <h2 id="possible-customers">Possible existing customers found</h2>
                <p>We found existing customer records that may match these details.</p>
                <ul class="match-list">
                    @foreach ($matchRows as $match)
                        <li>
                            <div>
                                <strong>{{ $match['name'] }}</strong>
                                @if ($match['reference'] !== '')
                                    <span>{{ $match['reference'] }}</span>
                                @endif
                                @if ($match['email'] !== '')
                                    <span>{{ $match['email'] }}</span>
                                @endif
                            </div>
                            @if ($match['id'] !== '')
                                <button class="btn" type="submit" name="customer_id" value="{{ $match['id'] }}">Use this customer</button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
        @if ($errors->any())
            <div class="banner">{{ $errors->first() }}</div>
        @endif
        <div class="quote-form-footer">
            @if ($matchRows->isNotEmpty())
                <label class="confirm-different"><input type="checkbox" name="confirm_not_duplicate" value="1"> This is a different customer</label>
            @endif
            <button class="btn btn-primary" type="submit">Start quotation</button>
        </div>
    </form>
@endsection

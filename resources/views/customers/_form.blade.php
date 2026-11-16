@php
    $type = old('type', $customer->type?->value ?? 'individual');
@endphp
<div class="field">
    <label for="type">Record type</label>
    <select id="type" name="type" data-customer-type>
        <option value="individual" @selected($type === 'individual')>Individual</option>
        <option value="organisation" @selected($type === 'organisation')>Organisation</option>
    </select>
</div>
@if ($customer->exists)
    <div class="field">
        <label for="status">Status</label>
        <select id="status" name="status">
            @foreach (\App\Enums\CustomerStatus::cases() as $status)
                <option value="{{ $status->value }}" @selected(old('status', $customer->status?->value) === $status->value)>{{ $status->label() }}</option>
            @endforeach
        </select>
    </div>
@endif
<div data-for-type="individual">
    <div class="form-grid">
        <div class="field"><label for="title">Title</label><input id="title" name="title" value="{{ old('title', $customer->title) }}"></div>
        <div class="field"><label for="first_name">First name</label><input id="first_name" name="first_name" value="{{ old('first_name', $customer->first_name) }}"></div>
        <div class="field"><label for="middle_name">Middle name</label><input id="middle_name" name="middle_name" value="{{ old('middle_name', $customer->middle_name) }}"></div>
        <div class="field"><label for="last_name">Last name</label><input id="last_name" name="last_name" value="{{ old('last_name', $customer->last_name) }}"></div>
        <div class="field"><label for="date_of_birth">Date of birth</label><input id="date_of_birth" name="date_of_birth" type="date" value="{{ old('date_of_birth', $customer->date_of_birth?->toDateString()) }}"></div>
    </div>
</div>
<div data-for-type="organisation">
    <div class="form-grid">
        <div class="field"><label for="organisation_name">Organisation name</label><input id="organisation_name" name="organisation_name" value="{{ old('organisation_name', $customer->organisation_name) }}"></div>
        <div class="field"><label for="trading_name">Trading name</label><input id="trading_name" name="trading_name" value="{{ old('trading_name', $customer->trading_name) }}"></div>
        <div class="field"><label for="company_number">Company number</label><input id="company_number" name="company_number" value="{{ old('company_number', $customer->company_number) }}"></div>
    </div>
</div>
<div class="form-grid">
    <div class="field"><label for="email">Email</label><input id="email" name="email" type="email" value="{{ old('email', $customer->email) }}"></div>
    <div class="field"><label for="phone">Telephone</label><input id="phone" name="phone" value="{{ old('phone', $customer->phone) }}"></div>
    <div class="field"><label for="mobile">Mobile</label><input id="mobile" name="mobile" value="{{ old('mobile', $customer->mobile) }}"></div>
    <div class="field">
        <label for="preferred_contact">Preferred contact</label>
        <select id="preferred_contact" name="preferred_contact">
            <option value="">No preference</option>
            @foreach (['email' => 'Email', 'phone' => 'Telephone', 'mobile' => 'Mobile', 'post' => 'Post'] as $value => $label)
                <option value="{{ $value }}" @selected(old('preferred_contact', $customer->preferred_contact) === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
</div>
@unless ($customer->exists)
    <h2>Correspondence address</h2>
    <x-address-lookup postcode="postcode" line1="line_1" line2="line_2" town="city" />
    <div class="form-grid">
        <div class="field"><label for="line_1">Address line 1</label><input id="line_1" name="line_1" value="{{ old('line_1') }}"></div>
        <div class="field"><label for="line_2">Address line 2</label><input id="line_2" name="line_2" value="{{ old('line_2') }}"></div>
        <div class="field"><label for="city">Town or city</label><input id="city" name="city" value="{{ old('city') }}"></div>
        <div class="field"><label for="county">County</label><input id="county" name="county" value="{{ old('county') }}"></div>
        <div class="field"><label for="postcode">Postcode</label><input id="postcode" name="postcode" value="{{ old('postcode') }}"></div>
        <div class="field"><label for="country">Country</label><input id="country" name="country" value="{{ old('country', 'GB') }}" maxlength="2"></div>
    </div>
@endunless

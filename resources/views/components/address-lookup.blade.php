@props([
    'postcode' => 'postcode',
    'line1' => 'address_line_1',
    'line2' => 'address_line_2',
    'town' => 'city',
    'manual' => false,
])
@php $addressLookupId = 'address-'.substr(md5($line1.$line2.$town.$postcode.spl_object_id($attributes)), 0, 8); @endphp
<div class="address-lookup"
    data-address-lookup
    data-suggest-url="{{ route('addresses.suggestions') }}"
    data-retrieve-url="{{ route('addresses.retrieve') }}"
    data-postcode-field="{{ $postcode }}"
    data-line1-field="{{ $line1 }}"
    data-line2-field="{{ $line2 }}"
    data-town-field="{{ $town }}">
    <button class="btn btn-secondary" type="button" data-address-find>
        <x-icon name="search" /> Search addresses
    </button>
    <p class="hint" data-address-status role="status">Enter the postcode, then search for the address.</p>
    <div class="field" data-address-results hidden>
        <label for="{{ $addressLookupId }}">Select the address</label>
        <select id="{{ $addressLookupId }}" data-address-select data-searchable>
            <option value="">Select an address</option>
        </select>
    </div>
    @if ($manual)
        <button class="btn btn-secondary" type="button" data-address-manual>Enter address manually</button>
    @endif
</div>

@if (($vehicleProvider ?? '') === 'nvt' && ($answers['vehicle']['vehicle_details_source'] ?? '') === 'lookup')
    @if (is_array($nvtVehicle ?? null) && filled($nvtVehicle['abi_code'] ?? null))
        <p class="alert alert-success" data-vehicle-state="nvt">NVT vehicle stored. ABI {{ $nvtVehicle['abi_code'] }} comes from NVT.</p>
    @elseif (is_array($nvtVehicle ?? null))
        <p class="banner" data-vehicle-state="nvt">NVT vehicle details are stored. NVT did not return an ABI code.</p>
    @endif
@endif
@php
    $vehicleState = is_array($vehicleSpecifications ?? null) ? (string) ($vehicleSpecifications['state'] ?? '') : '';
    $vehicleStates = [
        'not_looked_up' => 'Not looked up. Search the registration, then confirm the vehicle.',
        'found' => 'Vehicle found. Use these details, then confirm the Open GI specification.',
        'specification_required' => 'Vehicle details confirmed. The Open GI specification is still required.',
        'verified' => 'Fully verified for rating.',
        'catalogue_unavailable' => 'Open GI has no stored specification for this vehicle. You can save the draft. It is not verified for rating.',
    ];
@endphp
@if (isset($vehicleStates[$vehicleState]))
    <p @class(['alert alert-success' => $vehicleState === 'verified', 'banner' => $vehicleState !== 'verified']) data-vehicle-state="{{ $vehicleState }}">{{ $vehicleStates[$vehicleState] }}</p>
@endif

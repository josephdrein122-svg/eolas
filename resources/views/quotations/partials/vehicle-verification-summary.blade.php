@php
    $confirmedVehicle = is_array($vehicleSpecifications['confirmed'] ?? null) ? $vehicleSpecifications['confirmed'] : null;
@endphp
<section class="vehicle-summary-compact">
    @if (($vehicleProvider ?? '') === 'nvt')
        @if (is_array($nvtVehicle ?? null))
            <p data-vehicle-verified><strong>{{ $nvtVehicle['make'] ?? '' }} {{ $nvtVehicle['model'] ?? '' }}</strong>@if (filled($nvtVehicle['abi_code'] ?? null)) · ABI {{ $nvtVehicle['abi_code'] }}@endif</p>
            <p class="hint">Vehicle lookup and ABI source: NVT.@if (blank($nvtVehicle['abi_code'] ?? null)) NVT did not return an ABI code.@endif</p>
        @else
            <p>Search the registration on the Vehicle step. NVT supplies the vehicle details and ABI code.</p>
        @endif
    @elseif ($confirmedVehicle)
        <p data-vehicle-verified><strong>{{ $confirmedVehicle['body_type'] }}</strong></p>
        <p>{{ $confirmedVehicle['description'] }}</p>
        @if (auth()->user()?->hasPermission('integrations.uat-rate'))
            <details class="quote-integration">
                <summary>Administrator diagnostics</summary>
                <p>ABI {{ $confirmedVehicle['abi_code'] }}. Specification {{ $confirmedVehicle['identifier'] }}.@if (filled($confirmedVehicle['confirmed_by_name'] ?? null)) Confirmed by {{ $confirmedVehicle['confirmed_by_name'] }}.@endif</p>
            </details>
        @endif
    @else
        <p>Choose the vehicle specification on the Vehicle step. Review does not choose a body style.</p>
    @endif
    <p><a class="btn" href="{{ route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'vehicle']) }}" data-quote-nav>Edit vehicle</a></p>
</section>

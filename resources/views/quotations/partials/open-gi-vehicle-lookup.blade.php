@php
    $lookup = is_array($vehicleSpecifications['lookup'] ?? null) ? $vehicleSpecifications['lookup'] : null;
@endphp
@if (is_array($lookup))
    <p>Fresh Open GI lookup performed: {{ ($lookup['fresh'] ?? false) === true ? 'Yes' : 'No' }}</p>
    <p>Timestamp: {{ $lookup['retrieved_at'] ?: 'Not recorded' }}</p>
    <p>Model family searched: {{ ($lookup['families'] ?? []) === [] ? 'None' : implode(', ', $lookup['families']) }}</p>
    <p>Specifications returned: {{ $lookup['returned'] ?? 0 }}</p>
    <p>Provider specification ID: {{ $lookup['identifier'] ?: 'Not confirmed' }}</p>
    <p>Selected ABI: {{ $lookup['abi_code'] ?: 'Not confirmed' }}</p>
    <p>Alternative matching ABIs: {{ ($lookup['alternative_abis'] ?? []) === [] ? 'None' : implode(', ', $lookup['alternative_abis']) }}</p>
    <p>Selected ABI verified against the registration details: {{ ($lookup['registration_verified'] ?? false) === true ? 'Yes' : 'No' }}</p>
@endif

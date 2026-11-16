@php
    $vehicleState = is_array($vehicleSpecifications ?? null) ? (string) ($vehicleSpecifications['state'] ?? '') : '';
    $confirmedVehicle = is_array($vehicleSpecifications['confirmed'] ?? null) ? $vehicleSpecifications['confirmed'] : null;
    $vehicleCandidates = is_array($vehicleSpecifications['candidates'] ?? null) ? $vehicleSpecifications['candidates'] : [];
    $vehicleConflicts = is_array($vehicleSpecifications['conflicts'] ?? null) ? $vehicleSpecifications['conflicts'] : [];
@endphp
@if ($vehicleState === 'catalogue_unavailable')
    <div class="banner" data-vehicle-catalogue>
        <p><strong>Vehicle identified</strong></p>
        <p>{{ (int) ($vehicleSpecifications['lookup']['returned'] ?? 0) > 0 ? 'No specification matched the year, engine, fuel, transmission and body for this registration.' : 'No specification matched yet. Choose the model family for this vehicle.' }}</p>
        @if (is_array($vehicleDiscovery ?? null) && ($vehicleDiscovery['can_retrieve'] ?? false) === true && ($vehicleDiscovery['manual_families'] ?? []) !== [])
            <form method="post" action="{{ route('quotations.agent.vehicle-specs', $quotation) }}" data-wait="Retrieving the vehicle specification">
                @csrf
                <label class="field">Model family
                    <input name="model" list="open-gi-model-families" required maxlength="80" placeholder="Model family">
                </label>
                <datalist id="open-gi-model-families">
                    @foreach ($vehicleDiscovery['manual_families'] as $familyName)
                        <option value="{{ $familyName }}"></option>
                    @endforeach
                </datalist>
                <button class="btn" type="submit">Retrieve this model family</button>
            </form>
        @elseif (is_array($vehicleDiscovery ?? null) && ($vehicleDiscovery['can_retrieve_models'] ?? false) === true)
            <form method="post" action="{{ route('quotations.agent.vehicle-models', $quotation) }}" data-wait="Retrieving model families">
                @csrf
                <button class="btn" type="submit">Retrieve model families</button>
            </form>
        @endif
        @if (auth()->user()?->hasPermission('integrations.uat-rate'))
            <details class="quote-integration">
                <summary>Administrator diagnostics — vehicle specification</summary>
                <p>Open GI has no confirmed specification for this vehicle. The registration details can be saved.</p>
                @if (is_array($vehicleDiscovery ?? null))
                    <p>{{ $vehicleDiscovery['message'] }}</p>
                @endif
                @include('quotations.partials.open-gi-vehicle-lookup', ['vehicleSpecifications' => $vehicleSpecifications])
            </details>
        @endif
    </div>
@endif
@if ($vehicleCandidates !== [] || $vehicleConflicts !== [])
    <div data-vehicle-specifications @if ($confirmedVehicle === null) data-vehicle-specification-required @endif>
        @if ($confirmedVehicle)
            <p class="hint" data-vehicle-verified>Vehicle confirmed</p>
        @else
            <p>{{ count($vehicleCandidates) === 1 ? 'Confirm the matching specification.' : 'Choose the specification that matches this vehicle.' }}</p>
        @endif
        <p class="hint" data-vehicle-reverify hidden>These vehicle details changed. Save the draft to clear the previous specification and confirm it again.</p>
        @error('vehicle_specification')
            <p class="field-error" role="alert">{{ $message }}</p>
        @enderror
        @error('identifier')
            <p class="field-error" role="alert">{{ $message }}</p>
        @enderror
        @if (auth()->user()->hasPermission('quotes.create'))
            @if ($confirmedVehicle)
                <details>
                    <summary>Change specification</summary>
            @endif
            <div class="spec-cards">
            @foreach ($vehicleCandidates as $candidate)
                <label class="spec-card">
                    <input form="open-gi-vehicle-specification" type="radio" name="identifier" value="{{ $candidate['identifier'] }}" @checked($confirmedVehicle !== null && ($confirmedVehicle['identifier'] ?? '') === $candidate['identifier'])>
                    <span>
                        <strong>{{ $candidate['body_type'] ?: 'Specification' }}</strong>
                        <span>{{ $candidate['description'] }}</span>
                        <span>{{ $candidate['doors'] }} doors · {{ $candidate['engine_capacity'] }}cc · {{ $candidate['fuel_type'] }} · {{ $candidate['transmission_type'] }}</span>
                    </span>
                </label>
            @endforeach
            </div>
            @if ($vehicleConflicts !== [])
                <p>These specifications contradict the registration lookup. They are not confirmed unless you deliberately correct the lookup.</p>
                @foreach ($vehicleConflicts as $candidate)
                    <label class="spec-card spec-card-conflict">
                        <input form="open-gi-vehicle-specification" type="radio" name="identifier" value="{{ $candidate['identifier'] }}" @checked($confirmedVehicle !== null && ($confirmedVehicle['identifier'] ?? '') === $candidate['identifier'])>
                        <span>
                            <strong>{{ $candidate['body_type'] ?: 'Specification' }}</strong>
                            <span>{{ implode(' ', $candidate['lookup_conflicts'] ?? []) }}</span>
                            <span>{{ $candidate['description'] }}</span>
                            <span>{{ $candidate['doors'] }} doors · {{ $candidate['engine_capacity'] }}cc · {{ $candidate['fuel_type'] }} · {{ $candidate['transmission_type'] }}</span>
                        </span>
                    </label>
                @endforeach
                <label class="field">
                    <input form="open-gi-vehicle-specification" type="checkbox" name="accept_vehicle_conflict" value="1">
                    <span>The registration details are wrong. Confirm the selected specification anyway.</span>
                </label>
            @endif
            <button class="btn btn-primary" form="open-gi-vehicle-specification" type="submit">Confirm this specification</button>
            @if ($confirmedVehicle)
                </details>
            @endif
        @endif
        @if (auth()->user()?->hasPermission('integrations.uat-rate'))
            <details class="quote-integration">
                <summary>Administrator diagnostics</summary>
                @if ($confirmedVehicle)
                    <p>Confirmed {{ ($confirmedVehicle['confirmation_method'] ?? '') === 'automatic' ? 'automatically from one matching specification' : 'by the agent' }}. Identifier {{ $confirmedVehicle['identifier'] }}. ABI {{ $confirmedVehicle['abi_code'] }}.@if (filled($confirmedVehicle['confirmed_by_name'] ?? null)) Confirmed by {{ $confirmedVehicle['confirmed_by_name'] }}.@endif</p>
                @endif
                @if (filled($vehicleSpecifications['registration_abi'] ?? null))
                    <p>The registration lookup returned reference {{ $vehicleSpecifications['registration_abi'] }}. It is compared with the Open GI specifications and is not written to the rating request until a specification is confirmed.</p>
                @endif
                @foreach (array_merge($vehicleCandidates, $vehicleConflicts) as $candidate)
                    @if (filled($candidate['abi_code'] ?? null))
                        <p>ABI {{ $candidate['abi_code'] }}. Identifier {{ $candidate['identifier'] }}.</p>
                    @endif
                @endforeach
                @if (is_array($vehicleSpecifications['lookup'] ?? null))
                    <p>This is a fresh model and specification lookup. Open GI does not look up a registration ABI directly.</p>
                    @include('quotations.partials.open-gi-vehicle-lookup', ['vehicleSpecifications' => $vehicleSpecifications])
                @endif
            </details>
        @endif
    </div>
@endif

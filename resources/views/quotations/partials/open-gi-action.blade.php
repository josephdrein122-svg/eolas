@php
    $openGiReady = is_array($openGiPreview ?? null) && ($openGiPreview['can_transmit'] ?? false) === true;
    $openGiDone = filled($quotation->provider_broker_reference) || (is_array($openGiPreview ?? null) && ($openGiPreview['transfer_state'] ?? null) === 'confirmed');
@endphp
@if ($openGiDone)
    <button class="{{ $class }}" type="button" data-open-gi-panel>View Open GI transfer</button>
@elseif ($openGiReady)
    <button class="{{ $class }}" type="button" data-open-gi-dialog>{{ $label }}</button>
@else
    <button class="{{ $class }}" type="button" data-open-gi-panel>{{ $label }}</button>
@endif

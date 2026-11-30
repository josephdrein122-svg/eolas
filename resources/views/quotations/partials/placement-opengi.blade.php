@include('quotations.partials.open-gi-transfer')
@if (! empty($market))
    @include('quotations.partials.private-car-market')
@endif
@if ($quotation->product?->code === 'private_car' && $readiness)
    <p><strong>{{ $readiness['headline'] }}</strong></p>
    <p>{{ $readiness['detail'] }}</p>
@endif

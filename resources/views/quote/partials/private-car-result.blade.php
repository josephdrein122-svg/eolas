<section class="card card-pad">
    <p class="journey-kicker">{{ $quotation?->brand?->name ?? 'Got 2 Insure' }}</p>
    <h1>What happens next <x-info-tip>This page records the next step. Cover starts when the policy is issued.</x-info-tip></h1>
    <p>Reference {{ $quotation?->reference }}.</p>
    @php
        $priced = ($quotation?->latestVersion?->options ?? collect())->filter(
            fn ($option) => $option->outcome?->value === 'quoted' && filled($option->gross_premium) && ($option->response_data['customer_visible'] ?? false) === true,
        );
        $held = ($quotation?->latestVersion?->options ?? collect())->contains(
            fn ($option) => in_array($option->outcome?->value, ['referred', 'declined'], true),
        );
    @endphp
    @if ($priced->isNotEmpty())
        <p>These are insurer prices for this quotation. Cover has not started.</p>
        <ul>
            @foreach ($priced as $option)
                <li>{{ $option->response_data['insurer_name'] ?? ($option->insurer?->name ?? 'Insurer') }}@if (filled($option->response_data['scheme'] ?? null)) — {{ $option->response_data['scheme'] }}@endif — {{ money($option->gross_premium) }}</li>
            @endforeach
        </ul>
        @if ($held)
            <p>Other insurers referred or declined this risk. Those decisions are not available to buy.</p>
        @endif
    @elseif ($quotation?->status?->value === 'referred')
        <p>Your quotation request has been received.</p>
        <p>An agent needs to look at this quotation because of the convictions, claims, or disclosure you entered. Cover has not started.</p>
    @else
        <p>Your quotation request has been received.</p>
        <p>We've saved your details and will review your insurance options. Cover has not started.</p>
    @endif
    <p>You can return with this link until {{ $quotation?->resume_expires_at?->timezone('Europe/London')->format('j M Y') }}.</p>
</section>

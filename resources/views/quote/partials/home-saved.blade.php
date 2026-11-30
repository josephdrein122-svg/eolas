<section class="card card-pad">
    <p class="journey-kicker">{{ $quotation?->brand?->name ?? 'Riviera Insurance' }}</p>
    <h1>What happens next <x-info-tip>Online rating is not connected, so there is no premium to show and cover has not started. An agent can continue this quotation.</x-info-tip></h1>
    <p>Reference {{ $quotation?->reference }}.</p>
    <p>Your home details are saved.</p>
    <p>You can return with this link until {{ $quotation?->resume_expires_at?->timezone('Europe/London')->format('j M Y') }}.</p>
</section>

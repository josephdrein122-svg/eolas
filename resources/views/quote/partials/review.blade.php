@php
    $selection = $quotation?->latestVersion?->proposal_data['selection'] ?? [];
    $answers = [];
    foreach ($quotation?->latestVersion?->proposal_data['answers'] ?? [] as $group) {
        if (is_array($group)) {
            $answers = array_merge($answers, $group);
        }
    }
    $premium = (string) ($selection['premium'] ?? '0');
    $plan = isset($terms) && is_numeric($premium) ? $terms->monthly($premium) : null;
@endphp
<section class="compare-sheet">
    <h1>Your summary <x-info-tip>This summary is saved with the quotation. It does not buy a policy.</x-info-tip></h1>
    <p class="hint">Saved in Eòlas as {{ $quotation?->reference }}. This does not buy a policy.</p>
    @if (($quotation?->latestVersion?->proposal_data['reservation']['status'] ?? null) === 'callback_requested')
        <div class="banner" role="status">A callback has been requested. This quotation is reserved for an agent. It is not a bound insurance policy.</div>
    @endif
    <article class="compare-row">
        <div>
            <h2>{{ $selection['insurer'] ?? 'Selected quotation' }}</h2>
            <p>{{ $selection['scheme'] ?: 'Taxi insurance' }}</p>
            @if (! empty($selection['quote_reference']))
                <p class="hint">Insurer reference {{ $selection['quote_reference'] }}</p>
            @endif
        </div>
        <div>
            <strong>{{ money($selection['premium'] ?? null) }}</strong>
            <p>per year</p>
        </div>
        <div>
            @if ($plan)
                <strong class="compare-plan">{{ money($plan['instalment']) }}</strong>
                <p>{{ $plan['count'] }} monthly payments after a {{ $terms->depositPercent }}% deposit</p>
            @endif
        </div>
        <div>
            @if (! empty($selection['voluntary_excess']) || ! empty($selection['policy_excess']))
                <p>Excess {{ money($selection['voluntary_excess'] ?? $selection['policy_excess']) }}</p>
            @endif
        </div>
    </article>
    <dl class="answer-list">
        @foreach (['first_name' => 'First name', 'last_name' => 'Surname', 'registration' => 'Registration', 'make' => 'Make', 'model' => 'Model', 'inception_date' => 'Cover start'] as $name => $label)
            @if (! empty($answers[$name]))
                <div><dt>{{ $label }}</dt><dd>{{ $answers[$name] }}</dd></div>
            @endif
        @endforeach
    </dl>
    <p>Request a callback and an agent will check this quotation with you. It does not buy a policy.</p>
    <form method="post" action="{{ route('quote.resume.update', $token) }}">
        @csrf
        <input type="text" name="company_website" value="" class="sr-only" tabindex="-1" autocomplete="off" aria-hidden="true">
        <div class="form-actions">
            <button class="btn btn-secondary" type="submit" name="direction" value="previous">Back to quotes</button>
            <button class="btn btn-primary" type="submit" name="direction" value="reserve">Request a callback</button>
            @if ($canBuy ?? false)
                <button class="btn btn-primary" type="submit" name="direction" value="buy">Continue to buy</button>
            @endif
        </div>
    </form>
</section>

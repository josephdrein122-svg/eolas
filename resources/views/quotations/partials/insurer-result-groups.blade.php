@php
    $storedEnvironment = $result->response_data['environment'] ?? null;
    $storedEndpoint = $result->response_data['endpoint'] ?? null;
    $showProviderRecord = auth()->user()?->hasPermission('integrations.uat-rate') === true;
    $diagnostic = ($result->response_data['diagnostic'] ?? false) === true && $result->outcome?->value !== 'quoted';
    $customerPrice = (isset($customerPrices) ? $customerPrices : app(\App\Services\Commercial\QuotedCustomerPrice::class))->explain($result);
    $source = 'Not recorded';

    if (! $showProviderRecord) {
        $source = 'Insurer response';
    } elseif (is_string($storedEnvironment) && $storedEnvironment !== '') {
        $source = $storedEnvironment === 'live' ? 'Open GI Live' : 'Open GI';
    } else {
        $source = match ($result->result_source) {
            'fixture', 'mock' => 'Insurer response',
            'uat' => 'Open GI',
            'production' => 'Open GI Live',
            'manual' => 'Manual quotation',
            default => $result->result_source ?: 'Not recorded',
        };
    }
@endphp
<div class="details-sections-grid">
    <section class="detail-group-box">
        <h4 class="detail-group-title">Quote &amp; Scheme</h4>
        <dl class="quote-figures">
            <div><dt>Source</dt><dd>{{ $source }}</dd></div>
            @if ($showProviderRecord && is_string($storedEndpoint) && $storedEndpoint !== '')
                <div><dt>Endpoint</dt><dd>{{ $storedEndpoint }}</dd></div>
            @endif
            <div><dt>Scheme</dt><dd>{{ $result->scheme?->name ?? ($result->response_data['scheme'] ?? 'Not supplied') }}</dd></div>
            @if (filled($result->response_data['scheme_id'] ?? null))
                <div><dt>Scheme ID</dt><dd>{{ $result->response_data['scheme_id'] }}</dd></div>
            @endif
            <div><dt>Cover</dt><dd>{{ $result->cover_type ?: 'Not supplied' }}</dd></div>
            <div><dt>Quote reference</dt><dd>{{ $result->external_reference ?: 'Not supplied' }}</dd></div>
            @if (filled($result->response_data['sequence'] ?? null))
                <div><dt>Insurer sequence</dt><dd>{{ $result->response_data['sequence'] }}</dd></div>
            @endif
            <div><dt>Expiry</dt><dd>{{ $result->expires_at ? uk_datetime($result->expires_at) : 'Not supplied' }}</dd></div>
            <div><dt>Recorded</dt><dd>{{ $result->result_source === 'fixture' ? 'Fixture recorded '.uk_datetime($result->quoted_at) : uk_datetime($result->quoted_at) }}</dd></div>
        </dl>
    </section>
    <section class="detail-group-box">
        <h4 class="detail-group-title">Premium &amp; Fees</h4>
        <dl class="quote-figures">
            <div><dt>Insurer premium</dt><dd>{{ $diagnostic ? 'Not returned' : money($customerPrice['applied'] ? $customerPrice['insurer_premium'] : $result->gross_premium) }}</dd></div>
            <div><dt>IPT</dt><dd>{{ $diagnostic ? 'Not returned' : money($result->ipt) }}</dd></div>
            @if (filled($result->response_data['pre_ipt_premium'] ?? null))
                <div><dt>Premium before IPT</dt><dd>{{ money($result->response_data['pre_ipt_premium']) }}</dd></div>
            @endif
            <div><dt>Insurer fees</dt><dd>{{ money($result->fees) }}</dd></div>
            <div><dt>Broker fee</dt><dd>{{ money($result->broker_fee) }}</dd></div>
            @if ($customerPrice['applied'])
                <div><dt>Returned IPT</dt><dd>{{ money($customerPrice['ipt']) }}</dd></div>
                <div><dt>Published broker fees</dt><dd>{{ money($customerPrice['broker_fees']) }}</dd></div>
                <div><dt>Customer total</dt><dd>{{ money($customerPrice['customer_total']) }}</dd></div>
            @endif
            <div><dt>Total</dt><dd>{{ $diagnostic ? 'Not returned' : money($result->total) }}</dd></div>
            @if (filled($result->response_data['provider_marker'] ?? null))
                <div><dt>Provider marker</dt><dd>{{ $result->response_data['provider_marker'] }}</dd></div>
            @endif
            @if (filled($result->response_data['provider_fail'] ?? null))
                <div><dt>Provider code</dt><dd>{{ $result->response_data['provider_fail'] }}</dd></div>
            @endif
            @foreach ($customerPrice['lines'] as $priceLine)
                <div><dt>Calculation</dt><dd>{{ $priceLine }}</dd></div>
            @endforeach
        </dl>
    </section>
    <section class="detail-group-box">
        <h4 class="detail-group-title">Excess &amp; Summary</h4>
        <dl class="quote-figures">
            <div><dt>Total excess</dt><dd>{{ $result->excess !== null ? money($result->excess) : 'Not returned' }}</dd></div>
            <div><dt>Voluntary excess</dt><dd>{{ money($result->voluntary_excess) }}</dd></div>
            <div><dt>Compulsory excess</dt><dd>{{ money($result->compulsory_excess) }}</dd></div>
            <div><dt>Premium</dt><dd>{{ $diagnostic ? 'Not returned' : money($result->gross_premium) }}</dd></div>
            @if ($result->outcome?->value === 'declined' && blank($result->reason_text))
                <div><dt>Decline reason</dt><dd>Declined — no reason supplied by insurer.</dd></div>
            @elseif (filled($result->reason_text))
                <div><dt>{{ $result->outcome?->value === 'referred' ? 'Referral reason' : 'Reason' }}</dt><dd>{{ $result->reason_text }}@if ($result->reason_code) ({{ $result->reason_code }})@endif</dd></div>
            @endif
            @if ($showProviderRecord && filled($result->response_data['workings'] ?? null))
                <div><dt>Insurer workings</dt><dd>{{ $result->response_data['workings'] }}</dd></div>
            @endif
            @if (filled($result->referral['reference'] ?? null))
                <div><dt>Referral reference</dt><dd>{{ $result->referral['reference'] }}</dd></div>
            @endif
            @if (filled($result->referral['department'] ?? null))
                <div><dt>Department</dt><dd>{{ $result->referral['department'] }}</dd></div>
            @endif
            @if (filled($result->referral['required_information'] ?? null))
                <div><dt>Required information</dt><dd>{{ $result->referral['required_information'] }}</dd></div>
            @endif
            @if (filled($result->referral['instructions'] ?? null) || filled($result->response_data['instructions'] ?? null))
                <div><dt>Underwriting instructions</dt><dd>{{ $result->referral['instructions'] ?? $result->response_data['instructions'] }}</dd></div>
            @endif
            @foreach ($result->conditions ?? [] as $condition)
                <div><dt>Condition</dt><dd>{{ $condition }}</dd></div>
            @endforeach
            @foreach ($result->endorsements ?? [] as $endorsement)
                <div><dt>Endorsement</dt><dd>{{ $endorsement }}</dd></div>
            @endforeach
            @foreach ($result->exclusions ?? [] as $exclusion)
                <div><dt>Exclusion</dt><dd>{{ $exclusion }}</dd></div>
            @endforeach
        </dl>
    </section>
</div>
@if ($customerPrice['applied'] && filled($customerPrice['note']))
    <div class="price-note-banner"><strong>Price note:</strong> {{ $customerPrice['note'] }}</div>
@endif

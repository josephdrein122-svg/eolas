<dl class="quote-figures">
                <div><dt>Source</dt><dd>@php
                    $storedEnvironment = $result->response_data['environment'] ?? null;
                    $storedEndpoint = $result->response_data['endpoint'] ?? null;
                    $storedLabel = $result->response_data['label'] ?? null;
                    $showProviderRecord = auth()->user()?->hasPermission('integrations.uat-rate') === true;
                @endphp
                @if (! $showProviderRecord)
                    Insurer response
                @elseif (is_string($storedEnvironment) && $storedEnvironment !== '')
                    {{ is_string($storedLabel) && $storedLabel !== '' ? $storedLabel : ($storedEnvironment === 'live' ? 'Open GI Live' : ($storedEnvironment === 'uat' ? 'Open GI UAT — Diagnostic Rating' : $storedEnvironment)) }}
                @else
                    @switch($result->result_source)
                        @case('fixture') Test fixture @break
                        @case('mock') Mock @break
                        @case('uat') UAT provider response @break
                        @case('production') Production provider response @break
                        @case('manual') Manual quotation @break
                        @default {{ $result->result_source ?: 'Not recorded' }}
                    @endswitch
                @endif</dd></div>
                @if ($showProviderRecord && is_string($storedEndpoint) && $storedEndpoint !== '')
                    <div><dt>Endpoint</dt><dd>{{ $storedEndpoint }}</dd></div>
                @endif
                <div><dt>Scheme</dt><dd>{{ $result->scheme?->name ?? ($result->response_data['scheme'] ?? 'Not supplied') }}</dd></div>
                @if (filled($result->response_data['scheme_id'] ?? null))
                    <div><dt>Scheme ID</dt><dd>{{ $result->response_data['scheme_id'] }}</dd></div>
                @endif
                <div><dt>Cover</dt><dd>{{ $result->cover_type ?: 'Not supplied' }}</dd></div>
                <div><dt>Premium</dt><dd>{{ ($result->response_data['diagnostic'] ?? false) === true && $result->outcome?->value !== 'quoted' ? 'Not returned' : money($result->gross_premium) }}</dd></div>
                <div><dt>IPT</dt><dd>{{ ($result->response_data['diagnostic'] ?? false) === true && $result->outcome?->value !== 'quoted' ? 'Not returned' : money($result->ipt) }}</dd></div>
                @if (filled($result->response_data['pre_ipt_premium'] ?? null))
                    <div><dt>Premium before IPT</dt><dd>{{ money($result->response_data['pre_ipt_premium']) }}</dd></div>
                @endif
                <div><dt>Insurer fees</dt><dd>{{ money($result->fees) }}</dd></div>
                <div><dt>Broker fee</dt><dd>{{ money($result->broker_fee) }}</dd></div>
                <div><dt>Total</dt><dd>{{ ($result->response_data['diagnostic'] ?? false) === true && $result->outcome?->value !== 'quoted' ? 'Not returned' : money($result->total) }}</dd></div>
                @if (filled($result->response_data['provider_marker'] ?? null))
                    <div><dt>Provider marker</dt><dd>{{ $result->response_data['provider_marker'] }}</dd></div>
                @endif
                @if (filled($result->response_data['provider_fail'] ?? null))
                    <div><dt>Provider code</dt><dd>{{ $result->response_data['provider_fail'] }}</dd></div>
                @endif
                @php $customerPrice = app(\App\Services\Commercial\QuotedCustomerPrice::class)->explain($result); @endphp
                @if ($customerPrice['applied'])
                    <div><dt>Insurer premium</dt><dd>{{ money($customerPrice['insurer_premium']) }}</dd></div>
                    <div><dt>Returned IPT</dt><dd>{{ money($customerPrice['ipt']) }}</dd></div>
                    <div><dt>Published broker fees</dt><dd>{{ money($customerPrice['broker_fees']) }}</dd></div>
                    <div><dt>Customer total</dt><dd>{{ money($customerPrice['customer_total']) }}</dd></div>
                    <div><dt>Price note</dt><dd>{{ $customerPrice['note'] }}</dd></div>
                    @foreach ($customerPrice['lines'] as $priceLine)
                        <div><dt>Calculation</dt><dd>{{ $priceLine }}</dd></div>
                    @endforeach
                @endif
                <div><dt>Compulsory excess</dt><dd>{{ money($result->compulsory_excess) }}</dd></div>
                <div><dt>Voluntary excess</dt><dd>{{ money($result->voluntary_excess) }}</dd></div>
                <div><dt>Quote reference</dt><dd>{{ $result->external_reference ?: 'Not supplied' }}</dd></div>
                @if (filled($result->response_data['sequence'] ?? null))
                    <div><dt>Insurer sequence</dt><dd>{{ $result->response_data['sequence'] }}</dd></div>
                @endif
                <div><dt>Expiry</dt><dd>{{ $result->expires_at ? uk_datetime($result->expires_at) : 'Not supplied' }}</dd></div>
                <div><dt>Recorded</dt><dd>{{ $result->result_source === 'fixture' ? 'Fixture recorded '.uk_datetime($result->quoted_at) : uk_datetime($result->quoted_at) }}</dd></div>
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

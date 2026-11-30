@php
    $aggregator = is_array($quotation->latestVersion?->proposal_data['aggregator'] ?? null)
        ? $quotation->latestVersion->proposal_data['aggregator']
        : null;
    $rates = collect(is_array($aggregator['rates'] ?? null) ? $aggregator['rates'] : [])
        ->sortBy(fn (mixed $rate): float => is_array($rate) ? (float) ($rate['premium'] ?? 0) : 0)
        ->values();
    $best = $rates->first();
    $leading = $rates->take(3);
    $options = $quotation->latestVersion?->options ?? collect();
@endphp
@if (is_array($aggregator) && $rates->isNotEmpty())
    <details class="card aggregator-fold">
        <summary>
            <span>
                <strong>Aggregator prices</strong>
                <small>
                    {{ $aggregator['name'] ?? 'Aggregator' }} {{ $aggregator['reference'] ?? '' }}
                    @if (is_array($best))
                        · Best online {{ money((string) ($best['premium'] ?? '0')) }}
                    @endif
                    · These prices were stored when the quote arrived. They matter less if the answers change on the call.
                </small>
            </span>
        </summary>
        <div class="card-pad">
            @if (filled($aggregator['notice'] ?? null))
                <p class="hint">{{ $aggregator['notice'] }}</p>
            @endif
            <div class="settings-kv is-three">
                @foreach ($leading as $rate)
                    <article @class(['is-best' => ! empty($rate['best'])])>
                        <span>{{ $rate['aggregator'] ?? 'Aggregator' }}@if (! empty($rate['best'])) · Best online price @endif</span>
                        <strong>{{ money((string) ($rate['premium'] ?? '0')) }}</strong>
                        <small>{{ $rate['insurer'] ?? 'Insurer' }}</small>
                    </article>
                @endforeach
            </div>
            <details class="quote-accordion">
                <summary>
                    <span>
                        <strong>More about these prices</strong>
                        <small>Insurer, source, and any later insurer quote</small>
                    </span>
                </summary>
                <div class="aggregator-detail">
                    @foreach ($rates as $rate)
                        <p>
                            <strong>{{ $rate['aggregator'] ?? 'Aggregator' }} · {{ $rate['insurer'] ?? 'Insurer' }}</strong>
                            {{ money((string) ($rate['premium'] ?? '0')) }}
                            @if (! empty($rate['best']))
                                · Best aggregator rate
                            @endif
                        </p>
                    @endforeach
                    @forelse ($options as $option)
                        <p>
                            <strong>Insurer quote · {{ $option->response_data['insurer_name'] ?? $option->provider ?? 'Insurer' }}</strong>
                            {{ money((string) ($option->total ?? '0')) }}
                            @if ((float) $option->agent_fee_adjustment < 0)
                                · Insurer discount {{ money((string) abs((float) $option->agent_fee_adjustment)) }}
                            @endif
                            @if ((float) $option->broker_fee > 0)
                                · Broker fee {{ money((string) $option->broker_fee) }}
                            @endif
                        </p>
                    @empty
                        <p>No insurer quote is stored on this quotation yet.</p>
                    @endforelse
                </div>
            </details>
        </div>
    </details>
@endif

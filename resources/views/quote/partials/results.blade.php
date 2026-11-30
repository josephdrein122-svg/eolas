<section class="compare-sheet">
    @if (($product ?? null) === 'taxi')
        <h1>Your taxi quotes are ready</h1>
        <p class="hint">Compare the prices the insurer panel returned. Choose one to open the summary.</p>
    @else
        <h1>Your quotation</h1>
    @endif
    @if ($quotation?->reference)
        <p class="journey-kicker">Saved in Eòlas as {{ $quotation->reference }}</p>
    @endif
    <div class="banner">{{ $quotation?->latestVersion?->proposal_data['rate_label'] ?? 'Indicative rate. This is not a confirmed insurer quotation.' }} No payment will be taken and no cover will be issued. <x-info-tip>The figure on this page is an indication until an insurer quotation is confirmed.</x-info-tip></div>
    @if (($quotation?->latestVersion?->proposal_data['reservation']['status'] ?? null) === 'callback_requested')
        <div class="banner" role="status">A callback has been requested. This quotation is reserved for an agent. It is not a bound insurance policy.</div>
    @endif
    @php
        $results = $quotation?->latestVersion?->proposal_data['insurer_results'] ?? [];
        $options = $quotation?->latestVersion?->options ?? collect();
        $demonstration = (bool) ($quotation?->latestVersion?->proposal_data['demonstration'] ?? true);
    @endphp
    @if (($product ?? null) === 'taxi' && is_array($results) && $results !== [])
        @php
            $customerPrices = app(\App\Services\Commercial\QuotedCustomerPrice::class);
            $quoted = collect($results)->map(function ($result, $index) use ($customerPrices, $quotation) {
                $result['index'] = $index;
                $priced = $customerPrices->forStoredResult($quotation, is_array($result) ? $result : []);
                $result['customer_total'] = $priced['customer_total'] ?? $result['premium'] ?? '0.00';
                $result['insurer_premium'] = $priced['original_total'] ?? $result['premium'] ?? $result['customer_total'];
                $result['adjustment_applied'] = ($priced['adjustment_applied'] ?? false) === true;
                $result['adjustment_label'] = $priced['adjustment_label'] ?? null;
                $result['excluded'] = ($priced['excluded'] ?? false) === true;
                $result['referral'] = ($priced['referral'] ?? false) === true;
                $result['selection_blocked'] = ($priced['selection_blocked'] ?? $result['referral']) === true;
                $result['customer_review'] = ($priced['customer_review'] ?? false) === true || $result['selection_blocked'];
                $result['badges'] = collect($priced['badges'] ?? [])->reject(fn ($badge) => str_contains((string) $badge, 'Manager referral'))->all();

                return $result;
            })->filter(fn ($result) => ($result['status'] ?? '') === 'quoted' && is_numeric($result['premium'] ?? null) && (float) $result['premium'] > 0 && ($result['excluded'] ?? false) !== true)->values();
            $quoted = request('sort') === 'high' ? $quoted->sortByDesc(fn ($result) => $result['customer_total']) : $quoted->sortBy(fn ($result) => $result['customer_total']);
            $lowest = $quoted->min(fn ($result) => $result['customer_total']);
        @endphp
        <div class="compare-sort">
            <span>Sort by price</span>
            <a href="{{ request()->fullUrlWithQuery(['sort' => 'low']) }}">Lowest first</a>
            <a href="{{ request()->fullUrlWithQuery(['sort' => 'high']) }}">Highest first</a>
        </div>
        @forelse ($quoted as $result)
            @php
                $priced = (string) ($result['customer_total'] ?? $result['premium']);
                $plan = isset($terms) ? $terms->monthly($priced) : null;
            @endphp
            <article @class(['compare-row', 'is-lowest' => $quoted->count() > 1 && (float) $priced === (float) $lowest])>
                <div>
                    @if ($quoted->count() > 1 && (float) $priced === (float) $lowest)
                        <p class="compare-flag">Lowest price</p>
                    @endif
                    <h2>{{ $result['insurer'] ?? 'Unknown insurer' }}</h2>
                    <p>{{ $result['scheme'] ?? 'Taxi insurance' }}</p>
                    @if ($demonstration)
                        <p class="hint">Indicative quotation</p>
                    @endif
                </div>
                <div>
                    <strong>{{ money($priced) }}</strong>
                    <p>per year</p>
                    @if (($result['adjustment_applied'] ?? false) === true)
                        <p class="price-original">Insurer price {{ money((string) $result['insurer_premium']) }}</p>
                        <p class="price-adjustment">{{ $result['adjustment_label'] }}</p>
                    @endif
                    @foreach ($result['badges'] ?? [] as $badge)
                        @if ($badge !== ($result['adjustment_label'] ?? null))
                            <p class="price-adjustment">{{ $badge }}</p>
                        @endif
                    @endforeach
                </div>
                <div>
                    @if ($plan)
                        <strong class="compare-plan">{{ money($plan['instalment']) }}</strong>
                        <p>{{ $plan['count'] }} monthly payments after a {{ $terms->depositPercent }}% deposit</p>
                    @endif
                </div>
                <div>
                    @if (! empty($result['voluntary_excess']) || ! empty($result['policy_excess']))
                        <p>Excess {{ money($result['voluntary_excess'] ?? $result['policy_excess']) }}</p>
                    @endif
                    @if (! empty($result['quote_reference']))
                        <p class="hint">Insurer reference {{ $result['quote_reference'] }}</p>
                    @endif
                </div>
                <form method="post" action="{{ route('quote.resume.update', $token) }}">
                    @csrf
                    <input type="hidden" name="company_website" value="" class="sr-only" tabindex="-1" autocomplete="off" aria-hidden="true">
                    <input type="hidden" name="direction" value="select">
                    <input type="hidden" name="result" value="{{ $result['index'] }}">
                    @if (($result['customer_review'] ?? false) === true)
                        <p class="hint">Your quotation needs a little more information. Our team will review it.</p>
                    @else
                        <button class="btn btn-primary" type="submit">Select quote</button>
                    @endif
                </form>
            </article>
        @empty
            <p class="empty-state">No insurer offered a price.</p>
        @endforelse
        <details class="compare-other">
            <summary>Other insurer responses</summary>
        @foreach (['quoted' => 'Completed quotations', 'referred' => 'Referrals', 'declined' => 'Declines'] as $status => $heading)
            <section class="result-group">
                <h2>{{ $heading }}</h2>
                @php $shown = collect($results)->where('status', $status)->values(); @endphp
                @if ($shown->isEmpty())
                    <p class="hint">{{ $status === 'quoted' ? 'No insurer offered a price.' : 'None returned.' }}</p>
                @endif
                @foreach ($shown as $result)
                    @php $priced = ($result['status'] ?? '') === 'quoted' && is_numeric($result['premium'] ?? null) && (float) $result['premium'] > 0; @endphp
                    <article class="result-card">
                        <p><span class="badge">{{ ucfirst($result['status'] ?? 'Result') }}</span> @if ($demonstration) Indicative quotation @endif</p>
                        <h2>{{ $result['insurer'] ?? 'Unknown insurer' }}</h2>
                        @if (! empty($result['scheme']))
                            <p>{{ $result['scheme'] }}</p>
                        @endif
                        @if ($priced)
                            @php $panelPrice = $customerPrices->forStoredResult($quotation, $result); @endphp
                            <strong>{{ money($panelPrice['customer_total'] ?? $result['premium'] ?? '0.00') }}</strong>
                            @if (($panelPrice['adjustment_applied'] ?? false) === true)
                                <p class="price-original">Insurer price {{ money($panelPrice['original_total'] ?? $panelPrice['customer_total'] ?? '0.00') }}</p>
                                <p class="price-adjustment">{{ $panelPrice['adjustment_label'] ?? '' }}</p>
                            @endif
                        @else
                            <strong class="result-outcome">{{ ucfirst(str_replace('_', ' ', (string) ($result['status'] ?? 'Result'))) }}</strong>
                        @endif
                        @if (! empty($result['voluntary_excess']))
                            <p>Voluntary excess {{ money($result['voluntary_excess']) }}</p>
                        @endif
                        @if (! empty($result['policy_excess']))
                            <p>Policy excess {{ money($result['policy_excess']) }}</p>
                        @endif
                        @if (! empty($result['quote_reference']))
                            <p class="hint">Insurer reference {{ $result['quote_reference'] }}</p>
                        @endif
                        @if (! empty($result['note']))
                            <p class="hint">{{ $result['note'] }}</p>
                        @endif
                    </article>
                @endforeach
            </section>
        @endforeach
        @php $other = collect($results)->whereNotIn('status', ['quoted', 'referred', 'declined']); @endphp
        @if ($other->isNotEmpty())
            <section class="result-group">
                <h2>Other results</h2>
                @foreach ($other as $result)
                    <article class="result-card">
                        <p><span class="badge">{{ ucfirst(str_replace('_', ' ', (string) ($result['status'] ?? 'Result'))) }}</span></p>
                        <h2>{{ $result['insurer'] ?? 'Unknown insurer' }}</h2>
                        <strong class="result-outcome">{{ ucfirst(str_replace('_', ' ', (string) ($result['status'] ?? 'Result'))) }}</strong>
                    </article>
                @endforeach
            </section>
        @endif
        </details>
    @elseif ($options->isNotEmpty())
        @foreach ($options as $option)
            <article class="result-card">
                <p><span class="badge">{{ $option->status->label() }}</span> Indicative quotation</p>
                <h2>{{ $option->insurer->name }}</h2>
                <p>{{ $definition['name'] }}</p>
                <strong>{{ money($option->total) }}</strong>
                @if ($option->excess)
                    <p>Excess {{ money($option->excess) }}</p>
                @endif
                <p class="hint">{{ $option->response_data['note'] ?? 'Indicative result. This is not a confirmed insurer price.' }}</p>
                @if ($quotation?->expiry_date)
                    <p class="hint">Quote expiry {{ uk_date($quotation->expiry_date) }}</p>
                @endif
            </article>
        @endforeach
    @elseif ($quotation?->latestVersion?->total)
        <article class="result-card">
            <p><span class="badge">Indicative</span></p>
            <h2>{{ $definition['name'] }}</h2>
            <strong>{{ money($quotation->latestVersion->total) }}</strong>
            <p>Net {{ money($quotation->latestVersion->net_premium) }}. IPT {{ money($quotation->latestVersion->ipt) }}. Commission {{ money($quotation->latestVersion->commission) }}. Fees {{ money($quotation->latestVersion->fees) }}.</p>
            @if ($quotation->expiry_date)
                <p class="hint">Quote expiry {{ uk_date($quotation->expiry_date) }}</p>
            @endif
        </article>
    @else
        <p class="empty-state">No quotation could be produced from these answers.</p>
    @endif
    <details>
        <summary>Your answers</summary>
        <dl class="answer-list">
            @foreach ($quotation?->latestVersion?->proposal_data['answers'] ?? [] as $group)
                @continue(! is_array($group))
                @foreach ($group as $name => $value)
                    @if ($value !== null && $value !== '' && ! in_array($name, ['abi_code', 'wheel_plan', 'vehicle_entry', 'vehicle_details_source', 'vehicle_lookup_snapshot'], true))
                        <div><dt>{{ str_replace('_', ' ', $name) }}</dt><dd>{{ $value }}</dd></div>
                    @endif
                @endforeach
            @endforeach
        </dl>
    </details>
    @if ($quotation?->reference)
        <p class="hint">Quotation reference {{ $quotation->reference }}.</p>
    @endif
    @if (($product ?? null) === 'taxi')
        <form method="post" action="{{ route('quote.resume.update', $token) }}">
            @csrf
            <input type="text" name="company_website" value="" class="sr-only" tabindex="-1" autocomplete="off" aria-hidden="true">
            <button class="btn btn-secondary" type="submit" name="direction" value="previous">Back</button>
        </form>
    @elseif (($definition['outcome'] ?? 'buy') === 'reserve')
        <p>This product is arranged by an agent. Request a callback and we will save this quotation. It does not buy a policy.</p>
        <form method="post" action="{{ route('quote.resume.update', $token) }}">
            @csrf
            <input type="text" name="company_website" value="" class="sr-only" tabindex="-1" autocomplete="off" aria-hidden="true">
            <div class="form-actions">
                <button class="btn btn-secondary" type="submit" name="direction" value="previous">Back</button>
                <button class="btn btn-primary" type="submit" name="direction" value="reserve">Request a callback</button>
            </div>
        </form>
    @else
        <p>Online purchase is not available. This quotation has been saved. No payment has been taken and no policy has been issued.</p>
        <form method="post" action="{{ route('quote.resume.update', $token) }}">
            @csrf
            <input type="text" name="company_website" value="" class="sr-only" tabindex="-1" autocomplete="off" aria-hidden="true">
            <button class="btn btn-secondary" type="submit" name="direction" value="previous">Back</button>
        </form>
    @endif
</section>

@php
    $testMode = ($sourcing['brief']['historical_test'] ?? false) === true;
    $brief = is_array($sourcing['brief']['rows'] ?? null) || is_array($sourcing['brief']['recommendations'] ?? null)
        ? $sourcing['brief']
        : null;
    $insightInline = ($insightInline ?? false) === true;
    $requested = request('analysis');

    if ($brief === null && isset($quotation) && ($insightInline || ($requested !== null && $requested !== ''))) {
        $viewer = auth()->user();
        $versionId = $quotation->latestVersion?->id ?? 'none';
        $viewerId = $viewer instanceof \App\Models\User ? $viewer->id : 'guest';
        $brief = \Illuminate\Support\Facades\Cache::remember(
            'quotation-brief.v2.'.$quotation->brand_id.'.'.$quotation->id.'.'.$versionId.'.'.$viewerId,
            now()->addMinutes(10),
            fn (): array => app(\App\Services\Intelligence\UnderwriterMarketBrief::class)->forQuotation(
                $quotation,
                $viewer instanceof \App\Models\User ? $viewer : null,
            ),
        );
    }

    $brief = is_array($brief) ? $brief : [];
    $mode = $requested === 'comparable' ? 'comparable' : ($requested === 'broad' || $testMode ? 'broad' : 'comparable');
    $insightOpen = ! $insightInline && $requested !== null && $requested !== '';
    $broad = $brief['broad']['markets'] ?? [];
    $comparableRows = collect($brief['rows'] ?? [])->merge($brief['recommendations'] ?? []);
    $answerVehicle = (isset($answers) && is_array($answers['vehicle'] ?? null)) ? $answers['vehicle'] : [];
    $vehicleBits = trim((string) (($answerVehicle['make'] ?? '').' '.($answerVehicle['model'] ?? '')));
    $registrationBit = trim((string) ($answerVehicle['registration'] ?? ''));
    $insightContext = trim(implode(' · ', array_filter([
        $quotation->brand?->name,
        $quotation->product?->name,
        trim($vehicleBits.($registrationBit !== '' ? ' ('.$registrationBit.')' : '')),
    ])));
@endphp
@if (! $insightInline)
    <div class="insight-backdrop @if ($insightOpen) is-open @endif" data-insight-backdrop></div>
    <aside @class(['insight-drawer', 'is-open' => $insightOpen]) data-insight-drawer aria-label="Ask Eòlas insight analysis" @if (! $insightOpen) inert @endif @if ($insightOpen) aria-modal="true" @endif>
        <header class="insight-drawer-head">
            <div>
                <p class="insight-drawer-kicker">Ask Eòlas · {{ $quotation->reference }}</p>
                <h2>Risk and market insight</h2>
                @if ($insightContext !== '')
                    <p>{{ $insightContext }}</p>
                @endif
            </div>
            <button class="insight-drawer-close" type="button" data-insight-close aria-label="Close insight panel">×</button>
        </header>
        <div class="insight-drawer-tabs" role="tablist">
            <button class="insight-drawer-tab @if ($mode === 'comparable') is-selected @endif" type="button" data-insight-tab="comparable" role="tab" aria-selected="{{ $mode === 'comparable' ? 'true' : 'false' }}">Comparable Risks</button>
            <button class="insight-drawer-tab @if ($mode === 'broad') is-selected @endif" type="button" data-insight-tab="broad" role="tab" aria-selected="{{ $mode === 'broad' ? 'true' : 'false' }}">Broad Historical Analysis</button>
        </div>
        <div class="insight-drawer-body">
@else
<section class="card card-pad ask-analysis">
    <header class="panel-head">
        <div>
            <h2>Ask Eòlas</h2>
            <p>{{ $mode === 'broad' ? 'Broad Historical Analysis' : 'Comparable Risks' }}</p>
        </div>
        <div class="analysis-switch">
            <a @class(['is-selected' => $mode === 'broad']) href="{{ route('quotations.show', ['quotation' => $quotation, 'analysis' => 'broad']) }}">Broad Historical Analysis</a>
            <a @class(['is-selected' => $mode === 'comparable']) href="{{ route('quotations.show', ['quotation' => $quotation, 'analysis' => 'comparable']) }}">Comparable Risks</a>
        </div>
    </header>
@endif
    @if ($testMode)
        <p class="sourcing-note">Historical test data. Original 2017–2018 correspondence dates are unchanged. These records are not recent underwriting evidence.</p>
    @endif
    <p class="sourcing-note">Unverified historical observations — not a predicted premium. A missing value stays unknown. It is not treated as zero, No, or a match.</p>

    <div data-insight-panel="broad" @if ($mode !== 'broad') hidden @endif>
        @foreach ($brief['broad']['guidance'] ?? [] as $line)
            <p>{{ $line }}</p>
        @endforeach
        @forelse ($broad as $market)
            <article class="analysis-market">
                <h3>{{ $market['insurer'] }}</h3>
                <p>{{ $market['quoted'] }} historical quotations · {{ $market['declined'] }} declines
                    @if ($market['lowest'] !== null) · {{ money((string) $market['lowest']) }} to {{ money((string) $market['highest']) }}, median {{ money((string) $market['median']) }} @endif
                </p>
                <p>{{ $market['quality'] }}. {{ implode(', ', $market['sources'] ?? []) ?: 'Source not recorded' }}. {{ $market['label'] }}</p>
                <p>
                    Strong comparison {{ $market['levels']['strong'] ?? 0 }},
                    partial comparison {{ $market['levels']['partial'] ?? 0 }},
                    broad market observation {{ $market['levels']['broad'] ?? 0 }}.
                </p>
                @if (($market['sports'] ?? []) !== [])
                    <ul>
                        @foreach ($market['sports'] as $sport)
                            <li>{{ $sport['sport'] }}: {{ $sport['quoted'] }} historical quoted conversations</li>
                        @endforeach
                    </ul>
                @endif
                <ul>
                    @foreach ($market['evidence'] ?? [] as $item)
                        <li>
                            {{ $item['date'] ?: 'Date not recorded' }} · {{ $item['outcome'] }}
                            @if ($item['premium'] !== null) · {{ money((string) $item['premium']) }} @endif
                            · {{ $item['source'] }}
                            @if (filled($item['evidence'] ?? null))
                                · <a href="{{ $item['evidence'] }}">Source</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </article>
        @empty
            <p>No historical observation is stored for this period.</p>
        @endforelse
    </div>
    <div data-insight-panel="comparable" @if ($mode !== 'comparable') hidden @endif>
        <h3>Recommended underwriters to approach</h3>
        <p>Comparable Risks looks for the sporting profession, vehicle, vehicle value, driver age, no-claims bonus, licence duration, claims, convictions, cover, usage and mileage. A missing value stays unknown. It is not treated as zero, No, or a match.</p>
        @forelse ($comparableRows as $row)
            <article class="analysis-market">
                <h3>{{ $row['insurer'] }}</h3>
                <p>{{ $row['message'] ?? '' }}</p>
                @if (is_numeric($row['indicative'] ?? null))
                    <p>Indicative premium from verified comparable cases: {{ money((string) $row['indicative']) }}. This is still a historical observation.</p>
                @else
                    <p>No predicted premium. The stored comparisons are not enough verified comparable evidence.</p>
                @endif
                @if (empty($row['contact_id']))
                    <p>Add an underwriter contact</p>
                @endif
                @if (collect($row['supports'] ?? [])->contains(fn (array $support): bool => blank($support['evidence'] ?? null)))
                    <p>Source is available to a reviewer</p>
                @endif
                @foreach ($row['differences'] ?? [] as $difference)
                    <p>Excluded or partial: {{ $difference }}</p>
                @endforeach
            </article>
        @empty
            <p>No strong or partial comparison is stored. Broad market observations stay in Broad Historical Analysis.</p>
        @endforelse
    </div>
@if (! $insightInline)
        </div>
        <footer class="insight-drawer-foot">
            <span>@if (isset($filled, $total)){{ $filled }}/{{ $total }} risk fields recorded @endif</span>
            <button class="btn btn-primary" type="button" data-insight-close>Back to the quotation</button>
        </footer>
    </aside>
@else
    <p><a href="{{ route('quotations.show', $quotation) }}">Back to the quotation</a></p>
</section>
@endif

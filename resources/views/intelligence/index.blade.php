@extends('layouts.app')
@section('content')
    <div class="intel-desk">
    <header class="page-header">
        <div>
            <h1>Eòlas Intelligence <x-info-tip>Figures counted from the work stored for this brand.</x-info-tip></h1>
            <p>Stored broker activity counts, conversion definitions, and model governance.</p>
        </div>
        <div class="intel-status">
            @if ($modelConfigured)
                <span class="chip"><span class="dot dot-green"></span>Model configured</span>
            @else
                <span class="chip"><span class="dot dot-slate"></span>Model not configured</span>
            @endif
            @if ($liveCoachingApproved)
                <span class="chip"><span class="dot dot-green"></span>Live coaching approved</span>
            @elseif ($modelConfigured)
                <span class="chip"><span class="dot dot-amber"></span>Live coaching awaiting approval</span>
            @endif
        </div>
    </header>
    <section class="intel-banner" aria-label="Model and privacy governance">
        <p>{{ $transmission }}</p>
        <div class="intel-pills">
            <span class="chip">Customer names excluded</span>
            <span class="chip">Contact details excluded</span>
            <span class="chip">Addresses excluded</span>
            <span class="chip">Correspondence excluded</span>
        </div>
    </section>
    <nav class="intel-tabs" aria-label="Eòlas Intelligence">
        @foreach ($sections as $key => $label)
            <a href="{{ route('intelligence.index', ['section' => $key]) }}" @class(['active' => $section === $key])>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($section === 'overview')
        <section class="intel-kpis" aria-label="Stored broker counts">
            <article class="card">
                <p>Quotations in the live book <span class="dot dot-blue"></span></p>
                <strong>{{ $book['quotations'] }}</strong>
                <span>Active stored quotations</span>
            </article>
            <article class="card">
                <p>Quotations held aside <span class="dot dot-slate"></span></p>
                <strong>{{ $book['demonstration_quotations'] }}</strong>
                <span>Excluded from the active book <x-info-tip>These quotations are kept separate from the live book.</x-info-tip></span>
            </article>
            <article class="card">
                <p>Stored policies <span class="dot dot-green"></span></p>
                <strong>{{ $book['policies'] }}</strong>
                <span>Policies recorded in Eòlas</span>
            </article>
            <article class="card">
                <p>Verified historical replies <span class="dot dot-slate"></span></p>
                <strong>{{ $underwriters['compared'] }}</strong>
                <span>Benchmark comparisons</span>
            </article>
            <article class="card">
                <p>Items on today's plan <span class="dot dot-amber"></span></p>
                <strong>{{ count($plan) }}</strong>
                <span>Stored follow-ups</span>
            </article>
        </section>
        <div class="intel-detail">
            <section class="card" aria-label="Methodology and definitions">
                <div class="intel-card-head">
                    <h2>What these figures are</h2>
                    <span class="chip">Audit and methodology</span>
                </div>
                <p>Every number is a count of stored records for the selected broker. A model has {{ $modelConfigured ? 'been configured' : 'not been configured' }}. No renewal probability, conversion uplift, or insurer recommendation is invented when the sample is too small.</p>
                <div class="intel-formula">
                    <p class="intel-kicker">Quote-to-sale calculation</p>
                    <p>Quote to sale uses converted quotations divided by quotations that reached quoted, accepted, referred, declined, expired, or converted.</p>
                    <p>Drafts are left out. {{ $book['quote_to_sale_numerator'] }} of {{ $book['quote_to_sale_denominator'] }} completed quotations.</p>
                </div>
            </section>
            <section class="card" aria-label="Quote to sale">
                <div class="intel-card-head">
                    <h2>Quote to sale</h2>
                    <span class="chip">Stored outcome</span>
                </div>
                <div class="intel-ratio">
                    <div>
                        @if ($book['quote_to_sale'] === null)
                            <strong>Withheld</strong>
                            <p>Fewer than five completed quotations are stored, so no percentage is shown.</p>
                        @else
                            <strong>{{ $book['quote_to_sale'] }}%</strong>
                            <p>{{ $book['quote_to_sale_numerator'] }} of {{ $book['quote_to_sale_denominator'] }} non-draft quotations converted.</p>
                        @endif
                    </div>
                    <span class="chip">Not a prediction</span>
                </div>
                <p>This is a description of stored outcomes, not a prediction.</p>
                @if (auth()->user()->hasPermission('manager.command_center.view'))
                    <a class="btn btn-primary intel-coach" href="{{ route('intelligence.coach-feedback') }}">Review sales coach feedback</a>
                @else
                    <a class="btn btn-primary intel-coach" href="{{ route('intelligence.index', ['section' => 'coach']) }}">Open AI Sales Coach</a>
                @endif
            </section>
        </div>
    @endif

    @if ($section === 'plan')
        <section class="card">
            <div class="card-pad"><h2>Today's plan</h2><p>Priorities use due dates, follow-up dates, renewal dates, and quotation status. They do not estimate who will renew or buy.</p></div>
            <table>
                <thead><tr><th>Priority</th><th>Item</th><th>Why</th><th>When</th><th></th></tr></thead>
                <tbody>
                    @forelse ($plan as $item)
                        <tr>
                            <td>{{ ucfirst($item['priority']) }}</td>
                            <td>{{ $item['title'] }}</td>
                            <td>{{ $item['reason'] }}</td>
                            <td>{{ $item['when'] }}</td>
                            <td>@if ($item['href'])<a href="{{ $item['href'] }}">Open</a>@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">Nothing in the stored work lists needs a priority today.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    @endif

    @if ($section === 'development')
        <section class="card card-pad">
            <h2>Business development</h2>
            <p>{{ $book['quotations'] }} quotations are in the live book. {{ $book['policies'] }} policies are stored. A segment recommendation is not shown, because a difference between groups is not treated as a cause and the verified book is not large enough to support one.</p>
            <p>Postcode, channel, and vehicle comparisons will use these same counts once enough completed sales exist. No illustrative market is presented as this broker's result.</p>
        </section>
    @endif

    @if ($section === 'conversion')
        <section class="card card-pad">
            <h2>Sales and conversion</h2>
            <p>Quote to sale numerator: policies or quotations marked converted ({{ $book['quote_to_sale_numerator'] }}). Denominator: quotations that left draft ({{ $book['quote_to_sale_denominator'] }}). Referred and declined quotations stay in the denominator so they are not hidden inside a success rate.</p>
            @if ($book['quote_to_sale'] === null)
                <p>The rate is withheld until at least five completed quotations exist. A customer's reason for not buying is shown only when someone has recorded it.</p>
            @else
                <p>{{ $book['quote_to_sale'] }}% of completed quotations are converted. This does not explain why any one customer stopped.</p>
            @endif
        </section>
    @endif

    @if ($section === 'underwriters')
        <section class="card card-pad">
            <h2>Verified underwriter replies</h2>
            <p>The figures below are calculated in Eòlas. A written explanation is not requested from the model, because that category is not approved. Historical prices are not current quotations.</p>
            <p>{{ $underwriters['excluded_samples'] }} sample replies are held aside. {{ $underwriters['compared'] }} replies match the filters. A suggestion needs at least {{ config('eolas_ai.minimum_comparable_quotes') }} returned quotations for that insurer. Historical premiums are not current quotations.</p>
            <form method="get" action="{{ route('intelligence.index') }}">
                <input type="hidden" name="section" value="underwriters">
                <div class="form-grid">
                    <label class="field">Product<input name="product" value="{{ $filters['product'] ?? '' }}" placeholder="private_car"></label>
                    <label class="field">Insurer<input name="insurer" value="{{ $filters['insurer'] ?? '' }}"></label>
                    <label class="field">Underwriter<input name="underwriter" value="{{ $filters['underwriter'] ?? '' }}"></label>
                    <label class="field">Sporting profession<input name="sporting_profession" value="{{ $filters['sporting_profession'] ?? '' }}"></label>
                    <label class="field">Vehicle type<input name="vehicle_type" value="{{ $filters['vehicle_type'] ?? '' }}"></label>
                    <label class="field">Cover<input name="cover_type" value="{{ $filters['cover_type'] ?? '' }}"></label>
                    <label class="field">Location<input name="location" value="{{ $filters['location'] ?? '' }}"></label>
                    <label class="field">From<input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></label>
                    <label class="field">To<input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></label>
                </div>
                <div class="form-actions"><button class="btn btn-secondary" type="submit">Apply filters</button></div>
            </form>
        </section>
        <section class="card">
            <table>
                <thead><tr><th>Insurer</th><th>Underwriter</th><th>Replies</th><th>Quotations</th><th>Referrals</th><th>Declines</th><th>Average</th><th>Lowest</th><th>Highest</th><th>Response days</th></tr></thead>
                <tbody>
                    @forelse ($underwriters['rows'] as $row)
                        <tr>
                            <td>{{ $row['insurer'] }}</td>
                            <td>{{ $row['underwriter'] }}</td>
                            <td>{{ $row['responses'] }}</td>
                            <td>{{ $row['quotations_returned'] }}</td>
                            <td>{{ $row['referrals'] }}</td>
                            <td>{{ $row['declines'] }}</td>
                            <td>{{ money($row['average_premium']) }}</td>
                            <td>{{ money($row['lowest_premium']) }}</td>
                            <td>{{ money($row['highest_premium']) }}</td>
                            <td>{{ $row['average_response_days'] ?? 'Not recorded' }}</td>
                        </tr>
                        @if ($canReadEvidence)
                            <tr>
                                <td colspan="10">
                                    @foreach ($row['evidence'] as $messageId)
                                        <a href="{{ route('email-intelligence.index', ['section' => 'review', 'message' => $messageId]) }}">Evidence</a>
                                    @endforeach
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="10">No verified production reply matches these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    @endif

    @if ($section === 'insurers')
        <section class="card card-pad">
            <h2>Stored policies by insurer</h2>
            <p>These are counts of policies recorded in Eòlas. A concentration is not treated as a negotiating position until the book is large enough, and premium differences are not assumed to be the cause.</p>
            @forelse ($insurers as $insurer)
                <p>{{ $insurer['name'] }}: {{ $insurer['policies'] }} {{ $insurer['policies'] === 1 ? 'policy' : 'policies' }}.</p>
            @empty
                <p>No policy is stored for this broker, so there is no insurer distribution to discuss.</p>
            @endforelse
            @if (collect($insurers)->sum('policies') < 5)
                <p>Fewer than five policies are stored, so no share of the book is published.</p>
            @endif
        </section>
        <section class="card card-pad">
            <h2>Provider quotation responses</h2>
            <p>{{ $providerResponses['responses'] }} insurer responses are recorded for this broker. <x-info-tip>Manual quotations are not included in commercial performance.</x-info-tip></p>
            <p>Insurer responses: {{ $providerResponses['genuine_uat'] + $providerResponses['genuine_production'] }}. Referrals: {{ $providerResponses['referrals'] }}. Declines: {{ $providerResponses['declines'] }}. Technical errors: {{ $providerResponses['technical_errors'] }}.</p>
            <p>Re-quoted risks with a genuine result: {{ $providerResponses['requotes'] }}. Accepted quotations: {{ $providerResponses['accepted_quotations'] }}. Issued policies: {{ $providerResponses['issued_policies'] }}. An insurer quotation is not a completed sale.</p>
            <p>Results held aside: {{ $providerResponses['excluded_results'] }}.</p>
            @forelse ($providerResponses['by_outcome'] as $outcome => $total)
                <p>{{ $outcome }}: {{ $total }}.</p>
            @empty
                <p>No genuine provider response is stored yet.</p>
            @endforelse
            @foreach ($providerResponses['decline_reasons'] as $reason)
                <p>Decline reason supplied by an insurer: {{ $reason['reason'] }} ({{ $reason['total'] }}).</p>
            @endforeach
            @if ($providerResponses['declines_without_reason'] > 0)
                <p>{{ $providerResponses['declines_without_reason'] }} decline{{ $providerResponses['declines_without_reason'] === 1 ? '' : 's' }} had no reason supplied by the insurer.</p>
            @endif
        </section>
    @endif

    @if ($section === 'coach')
        <section class="card card-pad">
            @include('sales-coach.panel')
        </section>
    @endif

    @if ($section === 'ask')
        <section class="card card-pad">
            <h2>Ask Eòlas</h2>
            @if ($canAsk)
                <p>Questions stay inside Eòlas until approved data categories are recorded. Operational actions remain refused.</p>
                <p><a href="{{ route('ai.index') }}">Open Ask Eòlas</a></p>
            @else
                <p>Your role can see this briefing. Asking a question needs separate permission, and no record is sent to a model from this page.</p>
            @endif
        </section>
    @endif
    </div>
@endsection

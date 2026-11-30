<?php

namespace App\Services\Intelligence;

use App\Enums\InsurerOutcome;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\ExternalMarketQuote;
use App\Models\HistoricalMarketResponse;
use App\Models\InsurerQuoteOption;
use App\Models\Quotation;
use App\Models\UnderwriterResponse;
use App\Models\User;
use App\Services\Motor\MotorRiskProfile;
use App\Services\Quotes\OfferedMotorQuote;
use App\Support\AllSportMarkets;
use App\Support\UnderwriterContactLookup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Counts stored quotations. It does not estimate a price unless the stored sample is large enough.
 */
class UnderwriterMarketBrief
{
    /**
     * @return array{months: int, widened: bool, sufficient: bool, message: string, rows: list<array<string, mixed>>}
     */
    public function forQuotation(Quotation $quotation, ?User $viewer = null): array
    {
        $quotation->loadMissing(['latestVersion', 'product']);
        $proposal = is_array($quotation->latestVersion?->proposal_data) ? $quotation->latestVersion->proposal_data : [];

        if (($proposal['sample_record'] ?? false) === true) {
            return $this->withRecommendations($this->emptyBrief(6, false, 'This quotation is a demonstration record. It is excluded from the historical comparison.'), $quotation, $viewer);
        }

        $current = $this->risk($proposal);
        $sixMonths = $this->observations($quotation, $current, 6, $viewer);
        $comparable = array_values(array_filter($sixMonths, fn (array $row): bool => $row['comparable'] === true));

        if (count($comparable) < 3) {
            $wider = $this->observations($quotation, $current, 18, $viewer);
            $widerComparable = array_values(array_filter($wider, fn (array $row): bool => $row['comparable'] === true));

            if (count($widerComparable) > count($comparable)) {
                return $this->finish($quotation, $current, $wider, 18, true, $viewer);
            }
        }

        return $this->finish($quotation, $current, $sixMonths, 6, false, $viewer);
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function finish(Quotation $quotation, array $current, array $rows, int $months, bool $widened, ?User $viewer): array
    {
        $since = CarbonImmutable::now()->subMonths($months);
        $brief = $this->summarise($rows, $months, $widened);
        $catalogue = app(AllSportMarkets::class);
        $historical = array_values(array_filter(
            array_merge($rows, $this->correspondence($quotation, $current, $since, $months)),
            function (array $row) use ($quotation, $catalogue): bool {
                if (($row['quotation_id'] ?? '') === $quotation->id) {
                    return false;
                }

                return ! $catalogue->excluded((string) ($row['insurer'] ?? ''));
            },
        ));
        $brief['broad'] = $this->broaden($historical, $months);

        return $this->withRecommendations($brief, $quotation, $viewer);
    }

    /**
     * @param  array<string, mixed>  $brief
     * @return array<string, mixed>
     */
    private function withRecommendations(array $brief, Quotation $quotation, ?User $viewer): array
    {
        $brief['recommendations'] = app(UnderwriterApproach::class)->forQuotation($quotation, $viewer);

        if (($brief['historical_test'] ?? false) === true) {
            $present = array_map(
                fn (array $recommendation): string => strtolower((string) $recommendation['insurer']),
                $brief['recommendations'],
            );
            $brief['correspondence_gaps'] = array_values(array_filter(
                config('eolas_ai.correspondence_markets', []),
                fn (string $market): bool => ! in_array(strtolower($market), $present, true),
            ));
        }

        return $brief;
    }

    /**
     * @param  array<string, mixed>  $current
     * @return list<array<string, mixed>>
     */
    private function observations(Quotation $quotation, array $current, int $months, ?User $viewer): array
    {
        $since = CarbonImmutable::now()->subMonths($months);
        $showAgents = $viewer instanceof User && $viewer->hasPermission('users.manage');
        $rows = [];

        $options = InsurerQuoteOption::query()
            ->with(['insurer', 'quoteVersion.quotation.creator'])
            ->where('created_at', '>=', $since)
            ->whereIn('outcome', [InsurerOutcome::Quoted, InsurerOutcome::Declined, InsurerOutcome::Referred])
            ->where(function ($query): void {
                $query->whereNull('currency')->orWhere('currency', 'GBP');
            })
            ->whereHas('quoteVersion.quotation', function ($query) use ($quotation): void {
                $query->where('brand_id', $quotation->brand_id)
                    ->whereHas('product', fn ($product) => $product->where('code', 'private_car'));
            })
            ->limit(400)
            ->get();

        foreach ($options as $option) {
            $version = $option->quoteVersion;
            $owner = $version?->quotation;

            if ($owner === null) {
                continue;
            }

            $storedName = is_array($option->response_data) ? ($option->response_data['insurer_name'] ?? null) : null;
            $insurerName = trim((string) ($option->insurer?->name ?: $storedName));

            if ($insurerName === '') {
                continue;
            }

            $priced = $option->outcome === InsurerOutcome::Quoted && OfferedMotorQuote::allows($option);
            $historical = $this->risk(is_array($version->proposal_data) ? $version->proposal_data : []);
            $historical['cover_type'] = (string) ($option->cover_type ?: $historical['cover_type']);
            $comparison = $this->compare($current, $historical);

            $rows[] = $this->observation(
                insurer: $insurerName,
                premium: $priced ? (float) $option->total : null,
                outcome: $option->outcome->value,
                source: 'Open GI',
                reference: (string) $owner->reference,
                quotationId: (string) $owner->id,
                date: $option->created_at?->toDateString() ?? '',
                comparison: $comparison,
                agent: $showAgents ? (string) ($owner->creator?->name ?? '') : '',
            );
        }

        $external = ExternalMarketQuote::query()
            ->with(['quotation.creator', 'version', 'recorder'])
            ->where('brand_id', $quotation->brand_id)
            ->where('created_at', '>=', $since)
            ->limit(200)
            ->get();

        foreach ($external as $quote) {
            $owner = $quote->quotation;

            if ($owner === null || ! $this->genuineAmount($quote->annual_premium)) {
                continue;
            }

            $historical = $this->risk(is_array($quote->version?->proposal_data) ? $quote->version->proposal_data : []);
            $historical['cover_type'] = (string) ($quote->cover_type ?: $historical['cover_type']);
            $rows[] = $this->observation(
                insurer: $quote->displayInsurer(),
                premium: (float) $quote->annual_premium,
                outcome: 'quoted',
                source: $quote->sourceLabel(),
                reference: (string) $owner->reference,
                quotationId: (string) $owner->id,
                date: ($quote->quoted_on ?? $quote->created_at)?->toDateString() ?? '',
                comparison: $this->compare($current, $historical),
                agent: $showAgents ? (string) ($quote->recorder?->name ?? '') : '',
            );
        }

        $responses = UnderwriterResponse::query()
            ->with(['submission.quotation.creator', 'submission.organisation', 'submission.version', 'submission.assignee'])
            ->where('brand_id', $quotation->brand_id)
            ->where('created_at', '>=', $since)
            ->whereIn('status', [
                UnderwriterSubmissionStatus::Quoted,
                UnderwriterSubmissionStatus::Declined,
                UnderwriterSubmissionStatus::Referred,
                UnderwriterSubmissionStatus::InformationRequested,
            ])
            ->limit(200)
            ->get();

        foreach ($responses as $response) {
            $owner = $response->submission?->quotation;

            if ($owner === null || $owner->brand_id !== $quotation->brand_id) {
                continue;
            }

            $priced = $response->status === UnderwriterSubmissionStatus::Quoted && $this->genuineAmount($response->premium);
            $historical = $this->risk(is_array($response->submission?->version?->proposal_data) ? $response->submission->version->proposal_data : []);
            $historical['cover_type'] = (string) ($response->cover_type ?: $historical['cover_type']);
            $rows[] = $this->observation(
                insurer: (string) ($response->insurer_name ?: $response->submission?->organisation?->name ?: 'Underwriter not recorded'),
                premium: $priced ? (float) $response->premium : null,
                outcome: $response->status->value,
                source: 'Direct underwriter',
                reference: (string) $owner->reference,
                quotationId: (string) $owner->id,
                date: $response->created_at?->toDateString() ?? '',
                comparison: $this->compare($current, $historical),
                agent: $showAgents ? (string) ($response->submission?->assignee?->name ?? '') : '',
            );
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{months: int, widened: bool, sufficient: bool, message: string, rows: list<array<string, mixed>>}
     */
    private function summarise(array $rows, int $months, bool $widened): array
    {
        $broad = $this->broaden($rows, $months);
        $comparable = array_values(array_filter($rows, fn (array $row): bool => $row['comparable'] === true));

        if ($comparable === []) {
            return array_merge(
                $this->emptyBrief($months, $widened, 'There are not enough comparable quotations in the last '.$months.' months to suggest an underwriter or a price.'),
                ['broad' => $broad],
            );
        }

        $grouped = collect($comparable)->groupBy(function (array $row): string {
            $family = $this->isCorrespondence($row) ? 'correspondence' : 'market';

            return strtolower($row['insurer']).'|'.$family;
        });
        $summary = $grouped->map(function (Collection $group) use ($months): array {
            $priced = $group->filter(fn (array $row): bool => $row['premium'] !== null)->sortBy('premium')->values();
            $premiums = $priced->pluck('premium')->map(fn (mixed $premium): float => (float) $premium)->all();
            $quoted = $group->where('outcome', 'quoted')->count();
            $declined = $group->where('outcome', 'declined')->count();
            $referred = $group->where('outcome', 'referred')->count();
            $count = count($premiums);
            $lowest = $count > 0 ? min($premiums) : null;
            $highest = $count > 0 ? max($premiums) : null;
            $median = $count > 0 ? $this->median($premiums) : null;
            $sources = $group->pluck('source')->unique()->values()->all();
            $differences = $group->flatMap(fn (array $row): array => $row['differences'])->unique()->values()->all();
            $factors = $group->flatMap(fn (array $row): array => $row['factors'])->unique()->values()->all();
            $sufficient = $count >= 5;
            $insurer = (string) $group->first()['insurer'];

            return [
                'insurer' => $insurer,
                'count' => $count,
                'quoted' => $quoted,
                'declined' => $declined,
                'referred' => $referred,
                'lowest' => $lowest,
                'highest' => $highest,
                'median' => $median,
                'indicative' => $sufficient ? $median : null,
                'sufficient' => $sufficient,
                'sources' => $sources,
                'factors' => $factors,
                'differences' => $differences,
                'references' => $group->take(4)->map(fn (array $row): array => [
                    'reference' => $row['reference'],
                    'quotation_id' => $row['quotation_id'],
                    'premium' => $row['premium'],
                    'outcome' => $row['outcome'],
                    'source' => $row['source'],
                    'date' => $row['date'],
                    'agent' => $row['agent'],
                    'evidence' => $row['evidence'] ?? null,
                ])->all(),
                'message' => $this->sentence($insurer, $count, $quoted, $declined, $referred, $median, $months, $sufficient, $differences, $sources, $factors),
                'contact_id' => $this->contactId($insurer),
            ];
        })->sortBy([
            ['sufficient', 'desc'],
            ['quoted', 'desc'],
            ['median', 'asc'],
        ])->values();

        $correspondence = $summary->filter(fn (array $row): bool => $this->isCorrespondence($row))->values();
        $market = $summary->reject(fn (array $row): bool => $this->isCorrespondence($row))->take(5)->values();
        $summary = $correspondence->concat($market)->values()->all();

        $anyPrice = collect($summary)->contains(fn (array $row): bool => $row['sufficient'] === true);

        return [
            'months' => $months,
            'widened' => $widened,
            'sufficient' => $anyPrice,
            'message' => $anyPrice
                ? 'These figures are counts and medians of stored quotations. They are historical observations, not a prediction of the next underwriting decision.'
                : 'The stored comparisons are too few to estimate a price. The references below are the records that were found.',
            'rows' => $summary,
            'historical_test' => (bool) config('eolas_ai.historical_test_mode'),
            'correspondence_gaps' => $this->gaps($rows),
            'recommendations' => [],
            'broad' => $broad,
        ];
    }

    /**
     * Every stored observation in the window, including records whose risk detail is incomplete.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{label: string, markets: list<array<string, mixed>>, guidance: list<string>}
     */
    private function broaden(array $rows, int $months): array
    {
        $markets = collect($rows)
            ->groupBy(fn (array $row): string => strtolower((string) $row['insurer']))
            ->map(function (Collection $group) use ($months): array {
                $premiums = $group
                    ->filter(fn (array $row): bool => $row['outcome'] === 'quoted' && is_numeric($row['premium'] ?? null))
                    ->pluck('premium')
                    ->map(fn (mixed $premium): float => (float) $premium)
                    ->sort()
                    ->values();
                $sports = $group->groupBy(function (array $row): string {
                    $sport = trim((string) ($row['sport'] ?? ''));

                    return $sport !== '' ? ucfirst($sport) : 'Sport not recorded';
                })->map(fn (Collection $items, string $sport): array => [
                    'sport' => $sport,
                    'quoted' => $items->where('outcome', 'quoted')->count(),
                    'total' => $items->count(),
                ])->values()->all();
                $verified = $group->every(fn (array $row): bool => ($row['verified'] ?? false) === true);
                $quoted = $group->where('outcome', 'quoted')->count();

                return [
                    'insurer' => (string) $group->first()['insurer'],
                    'quoted' => $quoted,
                    'declined' => $group->where('outcome', 'declined')->count(),
                    'referred' => $group->where('outcome', 'referred')->count(),
                    'lowest' => $premiums->isEmpty() ? null : $premiums->min(),
                    'highest' => $premiums->isEmpty() ? null : $premiums->max(),
                    'median' => $premiums->isEmpty() ? null : $this->median($premiums->all()),
                    'indicative' => null,
                    'verified' => $verified && $quoted > 0,
                    'quality' => $verified ? 'Verified' : 'Provisional',
                    'label' => 'Unverified historical observations — not a predicted premium.',
                    'sources' => $group->pluck('source')->unique()->values()->all(),
                    'sports' => $sports,
                    'levels' => [
                        'strong' => $group->where('level', 'strong')->count(),
                        'partial' => $group->where('level', 'partial')->count(),
                        'broad' => $group->where('level', 'broad')->count(),
                    ],
                    'evidence' => $group->take(4)->map(fn (array $row): array => [
                        'reference' => $row['reference'],
                        'date' => $row['date'],
                        'premium' => $row['premium'],
                        'outcome' => $row['outcome'],
                        'source' => $row['source'],
                        'evidence' => $row['evidence'] ?? null,
                        'level' => $row['level'] ?? 'broad',
                        'differences' => $row['differences'] ?? [],
                    ])->all(),
                    'months' => $months,
                    'historical_test' => collect($group)->contains(fn (array $row): bool => $this->isCorrespondence($row) && (bool) config('eolas_ai.historical_test_mode')),
                ];
            })
            ->sortByDesc('quoted')
            ->values()
            ->all();

        return [
            'label' => 'Unverified historical observations — not a predicted premium.',
            'markets' => $markets,
            'guidance' => $this->guidance($markets),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $markets
     * @return list<string>
     */
    private function guidance(array $markets): array
    {
        $lines = [];

        foreach (array_values($markets) as $index => $market) {
            $name = (string) $market['insurer'];
            $quoted = (int) $market['quoted'];
            $low = is_numeric($market['lowest'] ?? null) ? (float) $market['lowest'] : null;
            $high = is_numeric($market['highest'] ?? null) ? (float) $market['highest'] : null;
            $range = $low !== null && $high !== null
                ? ' from £'.number_format($low, 2).' to £'.number_format($high, 2)
                : '';
            $sports = collect($market['sports'] ?? [])
                ->reject(fn (array $sport): bool => $sport['sport'] === 'Sport not recorded' || (int) $sport['quoted'] === 0)
                ->pluck('sport');
            $window = ($market['historical_test'] ?? false) === true ? 'in this test dataset' : 'in the selected analysis period';

            if ($quoted === 0 && (int) $market['declined'] === 0) {
                continue;
            }

            if ($quoted === 0) {
                $lines[] = $name.' has '.(int) $market['declined'].' recorded decline'.((int) $market['declined'] === 1 ? '' : 's').' and no quoted premium '.$window.'. The volume of correspondence is not a pricing recommendation.';

                continue;
            }

            if ($quoted === 1) {
                $lines[] = $name.' has only one historical observation'.($low !== null ? ', at £'.number_format($low, 2) : '').', so its pricing history is limited. This is not a predicted premium.';

                continue;
            }

            if ($index === 0) {
                $sportNote = $sports->isNotEmpty()
                    ? ' and has previously provided quotations involving '.$sports->implode(' and ')
                    : '';
                $lines[] = $name.' has the largest amount of historical correspondence '.$window.$sportNote.'. Its '.$quoted.' provisional quoted conversations have observed prices'.$range.'. These are not directly comparable to the current risk.';

                continue;
            }

            $first = $markets[0] ?? null;
            $firstSpread = is_array($first) && is_numeric($first['lowest'] ?? null) && is_numeric($first['highest'] ?? null)
                ? (float) $first['highest'] - (float) $first['lowest']
                : 0.0;
            $spread = $low !== null && $high !== null ? $high - $low : 0.0;
            $width = $spread > $firstSpread && $spread > 0
                ? ', with a much wider observed premium range'
                : ($range !== '' ? ', with an observed premium range'.$range : '');
            $lines[] = $name.' has '.$quoted.' provisional historical offers'.$width.'.';
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array{cover_type: string, ncb_years: string, vehicle_value: string, claims: string, convictions: string}
     */
    private function risk(array $proposal): array
    {
        $values = MotorRiskProfile::fromProposal('private_car', $proposal)->values;

        return [
            'cover_type' => strtolower(trim((string) ($values['cover_type'] ?? ''))),
            'ncb_years' => trim((string) ($values['ncb_years'] ?? '')),
            'vehicle_value' => trim((string) ($values['vehicle_value'] ?? '')),
            'claims' => strtolower(trim((string) ($values['claims'] ?? ''))),
            'convictions' => strtolower(trim((string) ($values['convictions'] ?? ''))),
            'sporting_profession' => strtolower(trim((string) ($values['sporting_profession'] ?? ''))),
        ];
    }

    /**
     * @param  array{cover_type: string, ncb_years: string, vehicle_value: string, claims: string, convictions: string}  $current
     * @param  array{cover_type: string, ncb_years: string, vehicle_value: string, claims: string, convictions: string}  $historical
     * @return array{comparable: bool, factors: list<string>, differences: list<string>}
     */
    private function compare(array $current, array $historical): array
    {
        $factors = ['Private Car'];
        $differences = [];

        $historicalSport = strtolower(trim((string) ($historical['sporting_profession'] ?? '')));

        if ($current['cover_type'] !== '' && $historical['cover_type'] !== $current['cover_type']) {
            return [
                'comparable' => false,
                'factors' => [],
                'differences' => ['Cover type differs or was not recorded'],
                'level' => 'broad',
                'sport' => $historicalSport,
                'verified' => false,
            ];
        }

        if ($current['cover_type'] !== '' && $current['cover_type'] === $historical['cover_type']) {
            $factors[] = 'Cover type matches';
        }

        if ($current['ncb_years'] !== '' && $historical['ncb_years'] !== '' && is_numeric($current['ncb_years']) && is_numeric($historical['ncb_years'])) {
            if (abs((float) $current['ncb_years'] - (float) $historical['ncb_years']) <= 2) {
                $factors[] = 'No-claims bonus is within two years';
            } else {
                $differences[] = 'No-claims bonus differs by more than two years';
            }
        }

        if ($this->numeric($current['vehicle_value']) && $this->numeric($historical['vehicle_value'])) {
            $currentValue = (float) $current['vehicle_value'];
            $historicalValue = (float) $historical['vehicle_value'];

            if ($currentValue > 0 && $historicalValue > 0 && abs($currentValue - $historicalValue) / $currentValue <= 0.3) {
                $factors[] = 'Vehicle value is within 30 percent';
            } else {
                $differences[] = 'Vehicle value differs by more than 30 percent';
            }
        }

        $currentSport = strtolower(trim((string) ($current['sporting_profession'] ?? '')));

        if ($currentSport !== '' && $historicalSport !== '' && $currentSport === $historicalSport) {
            $factors[] = 'Sporting profession matches';
        } elseif ($currentSport !== '' && $historicalSport !== '' && $currentSport !== $historicalSport) {
            $differences[] = 'Sporting profession differs';
        }

        foreach (['claims' => 'Claims answer', 'convictions' => 'Convictions answer'] as $key => $label) {
            if ($current[$key] !== '' && $historical[$key] !== '' && $current[$key] !== $historical[$key]) {
                $differences[] = $label.' differs';
            } elseif ($current[$key] !== '' && $current[$key] === $historical[$key]) {
                $factors[] = $label.' matches';
            }
        }

        $meaningful = count(array_filter($factors, fn (string $factor): bool => $factor !== 'Private Car'));
        $level = 'broad';

        if ($meaningful >= 3 && $differences === []) {
            $level = 'strong';
        } elseif ($meaningful >= 1) {
            $level = 'partial';
        }

        return [
            'comparable' => true,
            'factors' => $factors,
            'differences' => $differences,
            'level' => $level,
            'sport' => $historicalSport,
            'verified' => false,
        ];
    }

    /**
     * @param  array{comparable: bool, factors: list<string>, differences: list<string>}  $comparison
     * @return array<string, mixed>
     */
    private function observation(string $insurer, ?float $premium, string $outcome, string $source, string $reference, string $quotationId, string $date, array $comparison, string $agent, ?string $evidence = null): array
    {
        return [
            'insurer' => $insurer,
            'brand_id' => '',
            'premium' => $premium,
            'outcome' => $outcome,
            'source' => $source,
            'reference' => $reference,
            'quotation_id' => $quotationId,
            'evidence' => $evidence,
            'date' => $date,
            'comparable' => $comparison['comparable'],
            'factors' => $comparison['factors'],
            'differences' => $comparison['differences'],
            'level' => (string) ($comparison['level'] ?? 'broad'),
            'sport' => trim((string) ($comparison['sport'] ?? '')),
            'verified' => ($comparison['verified'] ?? false) === true,
            'agent' => $agent,
        ];
    }

    /**
     * @param  list<string>  $differences
     * @param  list<string>  $sources
     * @param  list<string>  $factors
     */
    private function sentence(string $insurer, int $count, int $quoted, int $declined, int $referred, ?float $median, int $months, bool $sufficient, array $differences, array $sources = [], array $factors = []): string
    {
        $decisions = $quoted + $declined + $referred;
        $window = $this->isCorrespondence(['sources' => $sources]) && (bool) config('eolas_ai.historical_test_mode')
            ? 'in the imported historical correspondence'
            : 'in the last '.$months.' months';
        $sport = collect($factors)->first(fn (string $factor): bool => str_contains($factor, 'Sporting profession'));
        $sportNote = is_string($sport) ? ' '.$sport.'.' : '';

        if ($decisions >= 3 && $declined > $quoted) {
            return $insurer.' declined '.$declined.' of '.$decisions.' comparable Private Car risks '.$window.'. This is a count of stored decisions, not a prediction.'.$sportNote;
        }

        if (! $sufficient || $median === null) {
            return $insurer.' has '.$count.' comparable priced quotation'.($count === 1 ? '' : 's').' '.$window.'. That is not enough to estimate a price.'.$sportNote;
        }

        $difference = $differences === [] ? '' : ' The historical risks differ: '.implode('; ', $differences).'.';

        return $insurer.' has returned prices for '.$count.' similar Private Car risks '.$window.'. The observed median was £'.number_format($median, 2).'.'.$difference.' These are stored observations, not a guaranteed current price.'.$sportNote;
    }

    /**
     * @param  list<float>  $premiums
     */
    private function median(array $premiums): float
    {
        sort($premiums);
        $count = count($premiums);
        $middle = intdiv($count, 2);

        if ($count % 2 === 1) {
            return $premiums[$middle];
        }

        return ($premiums[$middle - 1] + $premiums[$middle]) / 2;
    }

    private function contactId(string $insurer): ?string
    {
        return app(UnderwriterContactLookup::class)->idFor($insurer);
    }

    private function genuineAmount(mixed $amount): bool
    {
        if (! is_numeric($amount)) {
            return false;
        }

        $value = (float) $amount;

        return $value > 0 && $value !== 1.0 && $value !== 9999.0;
    }

    private function numeric(string $value): bool
    {
        return $value !== '' && is_numeric($value);
    }

    /**
     * @return array{months: int, widened: bool, sufficient: bool, message: string, rows: list<array<string, mixed>>}
     */
    private function emptyBrief(int $months, bool $widened, string $message): array
    {
        return [
            'months' => $months,
            'widened' => $widened,
            'sufficient' => false,
            'message' => $message,
            'rows' => [],
            'historical_test' => (bool) config('eolas_ai.historical_test_mode'),
            'correspondence_gaps' => config('eolas_ai.historical_test_mode') ? config('eolas_ai.correspondence_markets', []) : [],
            'recommendations' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $current
     * @return list<array<string, mixed>>
     */
    private function correspondence(Quotation $quotation, array $current, CarbonImmutable $since, int $months): array
    {
        $testMode = (bool) config('eolas_ai.historical_test_mode');
        $responses = HistoricalMarketResponse::query()
            ->with(['quote', 'email', 'organisation'])
            ->where('brand_id', $quotation->brand_id)
            ->where('include_in_intelligence', true)
            ->get()
            ->filter(function (HistoricalMarketResponse $response) use ($testMode, $since): bool {
                if ($response->quote?->product_code === 'other') {
                    return false;
                }

                if ($testMode) {
                    return true;
                }

                return $response->quoted_on !== null && $response->quoted_on->greaterThanOrEqualTo($since);
            })
            ->groupBy('historical_market_quote_id');

        $rows = [];

        foreach ($responses as $thread) {
            $priced = $thread->filter(fn (HistoricalMarketResponse $response): bool => in_array($response->outcome, ['quoted', 'revised'], true) && $this->genuineAmount($response->premium))
                ->sortBy(fn (HistoricalMarketResponse $response): string => ($response->quoted_on?->format('Y-m-d') ?? '').str_pad((string) $response->sequence, 4, '0', STR_PAD_LEFT));
            $selected = $priced->last();
            $outcome = 'quoted';

            if (! $selected instanceof HistoricalMarketResponse) {
                $selected = $thread->first(fn (HistoricalMarketResponse $response): bool => in_array($response->outcome, ['declined', 'referred'], true));
                $outcome = $selected instanceof HistoricalMarketResponse ? (string) $selected->outcome : '';
            }

            if (! $selected instanceof HistoricalMarketResponse || $outcome === '') {
                continue;
            }

            $risk = is_array($selected->quote?->risk) ? $selected->quote->risk : [];
            $historical = [
                'cover_type' => strtolower(trim((string) ($selected->cover_type ?? ''))),
                'ncb_years' => '',
                'vehicle_value' => trim((string) ($risk['vehicle_value'] ?? '')),
                'claims' => '',
                'convictions' => '',
                'sporting_profession' => strtolower(trim((string) ($risk['sporting_profession'] ?? ''))),
            ];
            $comparison = $this->compareCorrespondence($current, $historical);
            $comparison['sport'] = trim((string) ($risk['sporting_profession'] ?? ''));
            $comparison['verified'] = $selected->confirmation === 'verified';

            if ($priced->count() > 1) {
                $comparison['factors'][] = 'A revised premium is kept on the same risk. The latest offer is the one counted';
            }

            $emailId = (string) $selected->imported_email_id;
            $rows[] = $this->observation(
                insurer: (string) ($selected->organisation?->name ?: $selected->insurer_name),
                premium: $outcome === 'quoted' ? (float) $selected->premium : null,
                outcome: $outcome,
                source: $testMode ? 'Historical test data' : 'Underwriter correspondence',
                reference: 'Imported evidence',
                quotationId: '',
                date: $selected->quoted_on?->toDateString() ?? '',
                comparison: $comparison,
                agent: '',
                evidence: route('email-intelligence.index', ['section' => 'review', 'message' => $emailId]),
            );
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $historical
     * @return array{comparable: bool, factors: list<string>, differences: list<string>}
     */
    private function compareCorrespondence(array $current, array $historical): array
    {
        $statedCover = (string) $historical['cover_type'];
        $currentCover = trim((string) ($current['cover_type'] ?? ''));

        if ($statedCover === '') {
            $current['cover_type'] = '';
        }

        $comparison = $this->compare($current, $historical);

        if ($statedCover === '' && $currentCover !== '') {
            $comparison['differences'][] = 'Cover was not stated in the correspondence';
        }

        return $comparison;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function isCorrespondence(array $row): bool
    {
        foreach ($row['sources'] ?? [$row['source'] ?? ''] as $source) {
            if (str_contains((string) $source, 'Historical') || str_contains((string) $source, 'correspondence')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function gaps(array $rows): array
    {
        if (! (bool) config('eolas_ai.historical_test_mode')) {
            return [];
        }

        $present = [];

        foreach ($rows as $row) {
            if ($this->isCorrespondence($row)) {
                $present[] = strtolower((string) $row['insurer']);
            }
        }

        return array_values(array_filter(
            config('eolas_ai.correspondence_markets', []),
            fn (string $market): bool => ! in_array(strtolower($market), $present, true),
        ));
    }
}

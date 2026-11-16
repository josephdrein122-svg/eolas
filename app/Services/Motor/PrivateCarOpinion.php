<?php

namespace App\Services\Motor;

use App\Models\HistoricalMarketQuote;
use App\Models\Quotation;
use App\Models\UnderwriterContact;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterResponse;
use Illuminate\Support\Carbon;

/**
 * Counts and averages stored Private Car outcomes. It does not call a model and does not invent a price.
 */
class PrivateCarOpinion
{
    public const MINIMUM_CASES = 3;

    public const RELIABLE_CASES = 10;

    /**
     * @return array<string, mixed>
     */
    public function assess(Quotation $quotation): array
    {
        $quotation->loadMissing('latestVersion');
        $proposal = is_array($quotation->latestVersion?->proposal_data) ? $quotation->latestVersion->proposal_data : [];

        if (($proposal['sample_record'] ?? false) === true) {
            return $this->emptyResult('This quotation is a demonstration record. It is excluded from Eòlas Opinion.');
        }

        $current = MotorRiskProfile::fromProposal('private_car', $proposal)->values;
        $profession = $this->text($current['sporting_profession'] ?? null);
        $occupation = $this->text($current['occupation'] ?? null);

        if ($profession === null && $occupation === null) {
            return $this->emptyResult('Occupation and sporting profession are not recorded, so a comparable set was not chosen. No average was calculated.');
        }

        $from = now()->subYear()->startOfDay();
        $to = now();
        $cases = $this->historicalCases($quotation, $current, $profession, $occupation, $from);
        $groups = [];

        foreach ($cases as $case) {
            $key = $case['insurer'];
            $groups[$key] ??= [
                'insurer' => $case['insurer'],
                'quotes' => [],
                'quoted_premiums' => [],
                'sold_premiums' => [],
                'accepted' => 0,
                'declined' => 0,
                'referred' => 0,
                'quoted' => 0,
            ];

            if (isset($groups[$key]['quotes'][$case['quote_key']])) {
                continue;
            }

            $groups[$key]['quotes'][$case['quote_key']] = true;
            $groups[$key][$case['bucket']]++;

            if ($case['bucket'] === 'quoted' && $case['premium'] !== null) {
                $groups[$key]['quoted_premiums'][] = $case['premium'];
            }

            if ($case['bucket'] === 'accepted' && $case['premium'] !== null) {
                $groups[$key]['sold_premiums'][] = $case['premium'];
            }
        }

        $comparable = 0;

        foreach ($groups as $group) {
            $comparable += count($group['quotes']);
        }

        $recommendations = [];

        foreach ($groups as $group) {
            $count = count($group['quotes']);
            $recommendations[] = [
                'insurer' => $group['insurer'],
                'cases' => $count,
                'accepted' => $group['accepted'],
                'declined' => $group['declined'],
                'referred' => $group['referred'],
                'quoted' => $group['quoted'],
                'average_quoted_premium' => count($group['quoted_premiums']) >= self::MINIMUM_CASES ? $this->average($group['quoted_premiums']) : null,
                'average_sold_premium' => count($group['sold_premiums']) >= self::MINIMUM_CASES ? $this->average($group['sold_premiums']) : null,
                'limited' => $count < self::RELIABLE_CASES,
                'evidence' => 'historical_results',
                'reasons' => $this->reasons($group, $count),
            ];
        }

        usort($recommendations, function (array $left, array $right): int {
            $rank = [$right['accepted'], $right['quoted']] <=> [$left['accepted'], $left['quoted']];

            return $rank !== 0
                ? $rank
                : (($left['average_quoted_premium'] ?? PHP_FLOAT_MAX) <=> ($right['average_quoted_premium'] ?? PHP_FLOAT_MAX));
        });

        $recommendations = array_slice($recommendations, 0, 4);

        $primaryAssigned = false;

        foreach ($recommendations as $index => $recommendation) {
            if ($recommendation['cases'] >= self::RELIABLE_CASES && ! $primaryAssigned) {
                $recommendations[$index]['role'] = 'primary';
                $primaryAssigned = true;
            } elseif ($recommendation['cases'] >= self::RELIABLE_CASES) {
                $recommendations[$index]['role'] = 'alternative';
            } else {
                $recommendations[$index]['role'] = 'observation';
            }

            $recommendations[$index]['contact_id'] = $this->contactId($quotation, $recommendation['insurer']);
        }

        $reliable = array_filter($recommendations, fn (array $row): bool => $row['role'] !== 'observation');
        $guidance = $reliable === [] ? $this->guidance($quotation) : [];
        $message = $recommendations === []
            ? 'No comparable stored quotations were found in the last 12 months. No average was calculated. Approved appetite guidance is shown where this broker has recorded it.'
            : ($reliable === []
                ? 'Limited data — not a prediction. The counts below are stored outcomes. An average is shown only when at least '.self::MINIMUM_CASES.' premiums of that kind are stored. Historical average — not a live quote.'
                : 'These figures are calculated from stored outcomes. Historical average — not a live quote. A stored average is not an offer of terms.');

        return [
            'sufficient' => $recommendations !== [],
            'message' => $message,
            'comparable_quotations' => $comparable,
            'period_from' => $from->toDateString(),
            'period_to' => $to->toDateString(),
            'recommendations' => $recommendations,
            'guidance' => $guidance,
            'selection' => $this->selectionNote($profession, $occupation),
        ];
    }

    /**
     * @param  array<string, mixed>  $current
     * @return list<array{insurer: string, quote_key: string, bucket: string, premium: ?float}>
     */
    private function historicalCases(Quotation $quotation, array $current, ?string $profession, ?string $occupation, Carbon $from): array
    {
        $cases = [];
        $quotes = HistoricalMarketQuote::query()
            ->where('brand_id', $quotation->brand_id)
            ->where('product_code', 'private_car')
            ->where('id', '!=', $quotation->id)
            ->with(['responses' => fn ($query) => $query->where('include_in_intelligence', true)->where('confirmation', 'verified')->where('quoted_on', '>=', $from->toDateString())])
            ->get();

        foreach ($quotes as $quote) {
            if (! $this->riskMatches(is_array($quote->risk) ? $quote->risk : [], $current, $profession, $occupation)) {
                continue;
            }

            foreach ($quote->responses as $response) {
                $case = $this->case('historical:'.$quote->id, (string) $response->insurer_name, (string) $response->outcome, $response->premium);

                if ($case !== null) {
                    $cases[] = $case;
                }
            }
        }

        $responses = UnderwriterResponse::query()
            ->where('brand_id', $quotation->brand_id)
            ->where('created_at', '>=', $from)
            ->with(['submission.organisation', 'submission.quotation.product', 'submission.quotation.latestVersion'])
            ->get();

        foreach ($responses as $response) {
            $source = $response->submission?->quotation;

            if (! $source instanceof Quotation || $source->id === $quotation->id || $source->product?->code !== 'private_car') {
                continue;
            }

            $proposal = is_array($source->latestVersion?->proposal_data) ? $source->latestVersion->proposal_data : [];

            if (($proposal['sample_record'] ?? false) === true) {
                continue;
            }

            $values = MotorRiskProfile::fromProposal('private_car', $proposal)->values;

            if (! $this->riskMatches($values, $current, $profession, $occupation)) {
                continue;
            }

            $case = $this->case(
                'submission:'.$response->underwriter_submission_id,
                (string) ($response->insurer_name ?: $response->submission?->organisation?->name),
                $response->status->value,
                $response->premium,
            );

            if ($case !== null) {
                $cases[] = $case;
            }
        }

        return array_values(array_filter($cases, fn (array $case): bool => $case['insurer'] !== ''));
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $current
     */
    private function riskMatches(array $candidate, array $current, ?string $profession, ?string $occupation): bool
    {
        if ($profession !== null && $this->text($candidate['sporting_profession'] ?? null) !== $profession) {
            return false;
        }

        if ($profession === null && $occupation !== null && $this->text($candidate['occupation'] ?? null) !== $occupation) {
            return false;
        }

        foreach (['cover_type', 'claims', 'convictions'] as $field) {
            $wanted = $this->text($current[$field] ?? null);
            $found = $this->text($candidate[$field] ?? null);

            if ($wanted !== null && $found !== null && $wanted !== $found) {
                return false;
            }
        }

        $wantedValue = $this->number($current['vehicle_value'] ?? null);
        $foundValue = $this->number($candidate['vehicle_value'] ?? null);

        if ($wantedValue !== null && $foundValue !== null && $wantedValue > 0) {
            $gap = abs($foundValue - $wantedValue) / $wantedValue;

            if ($gap > 0.25) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{insurer: string, quote_key: string, bucket: string, premium: ?float}|null
     */
    private function case(string $quoteKey, string $insurer, string $outcome, mixed $premium): ?array
    {
        $bucket = match ($outcome) {
            'accepted' => 'accepted',
            'declined' => 'declined',
            'referred', 'information_requested' => 'referred',
            'quoted' => 'quoted',
            default => null,
        };

        if ($bucket === null || trim($insurer) === '') {
            return null;
        }

        return [
            'insurer' => trim($insurer),
            'quote_key' => $quoteKey,
            'bucket' => $bucket,
            'premium' => is_numeric($premium) ? (float) $premium : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $group
     * @return list<string>
     */
    private function reasons(array $group, int $count): array
    {
        $reasons = [$count.' comparable stored cases in the last 12 months.'];

        if ($count < self::RELIABLE_CASES) {
            $reasons[] = 'Limited data — not a prediction.';
        }

        if ($group['accepted'] > 0) {
            $reasons[] = $group['accepted'].' of those cases were accepted.';
        }

        if ($group['quoted'] > 0) {
            $reasons[] = $group['quoted'].' returned a quotation.';
        }

        if ($group['declined'] > 0) {
            $reasons[] = $group['declined'].' were declined.';
        }

        $reasons[] = 'Historical average — not a live quote.';

        return $reasons;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function guidance(Quotation $quotation): array
    {
        return UnderwriterOrganisation::query()
            ->where('brand_id', $quotation->brand_id)
            ->whereHas('products', fn ($query) => $query->where('code', 'private_car'))
            ->with(['appetites.product', 'contacts'])
            ->get()
            ->map(function (UnderwriterOrganisation $organisation): array {
                $appetite = $organisation->appetites->first(fn ($item): bool => $item->product?->code === 'private_car');

                return [
                    'insurer' => $organisation->name,
                    'evidence' => 'approved_appetite',
                    'text' => $appetite?->risk_appetite ?: 'No approved appetite note is stored.',
                    'contact_id' => $organisation->contacts->first()?->id,
                ];
            })
            ->filter(fn (array $row): bool => $row['text'] !== 'No approved appetite note is stored.')
            ->values()
            ->all();
    }

    private function contactId(Quotation $quotation, string $insurer): ?string
    {
        $contact = UnderwriterContact::query()
            ->where('brand_id', $quotation->brand_id)
            ->whereHas('organisation', fn ($query) => $query->where('name', $insurer))
            ->first();

        return $contact?->id;
    }

    /**
     * @param  list<float>  $amounts
     */
    private function average(array $amounts): ?float
    {
        if ($amounts === []) {
            return null;
        }

        return round(array_sum($amounts) / count($amounts), 2);
    }

    private function selectionNote(?string $profession, ?string $occupation): string
    {
        $anchor = $profession ?? $occupation;

        return 'Comparable cases match this broker, Private Car, the last 12 months, and '.($profession !== null ? 'sporting profession' : 'occupation').' “'.$anchor.'”. Cover, claims, convictions and vehicle value are also matched when both records contain them. Another broker’s history is not included.';
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyResult(string $message): array
    {
        return [
            'sufficient' => false,
            'message' => $message,
            'comparable_quotations' => 0,
            'period_from' => now()->subYear()->toDateString(),
            'period_to' => now()->toDateString(),
            'recommendations' => [],
            'guidance' => [],
            'selection' => $message,
        ];
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}

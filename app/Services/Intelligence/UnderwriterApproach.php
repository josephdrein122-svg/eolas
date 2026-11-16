<?php

namespace App\Services\Intelligence;

use App\Models\HistoricalMarketResponse;
use App\Models\Quotation;
use App\Models\UnderwriterContact;
use App\Models\User;
use App\Services\Motor\MotorRiskProfile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Recommends which underwriter to approach. A provisional extract is not a confirmed price.
 */
class UnderwriterApproach
{
    public function __construct(private ComparisonStrength $strength) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function forQuotation(Quotation $quotation, ?User $viewer = null): array
    {
        $quotation->loadMissing('latestVersion');
        $proposal = is_array($quotation->latestVersion?->proposal_data) ? $quotation->latestVersion->proposal_data : [];

        if (($proposal['sample_record'] ?? false) === true) {
            return [];
        }

        $current = $this->current($proposal);
        $testMode = (bool) config('eolas_ai.historical_test_mode');
        $since = CarbonImmutable::now()->subMonths(6);
        $canReadEvidence = $viewer instanceof User && $viewer->hasPermission('email_intelligence.view');

        $threads = HistoricalMarketResponse::query()
            ->with(['quote', 'organisation'])
            ->where('brand_id', $quotation->brand_id)
            ->where('include_in_intelligence', true)
            ->whereIn('confirmation', ['provisional', 'verified', 'needs_review'])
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
            ->groupBy(fn (HistoricalMarketResponse $response): string => (string) ($response->organisation?->name ?: $response->insurer_name));

        $recommendations = [];

        foreach ($threads as $insurer => $responses) {
            if ($insurer === '') {
                continue;
            }

            $recommendations[] = $this->market($insurer, $responses, $current, $canReadEvidence, $testMode);
        }

        usort($recommendations, function (array $left, array $right): int {
            return [$right['comparable'], $right['quoted']] <=> [$left['comparable'], $left['quoted']];
        });

        return $recommendations;
    }

    /**
     * @param  Collection<int, HistoricalMarketResponse>  $responses
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    private function market(string $insurer, Collection $responses, array $current, bool $canReadEvidence, bool $testMode): array
    {
        $conversations = $responses->groupBy('historical_market_quote_id');
        $quoted = 0;
        $declined = 0;
        $verifiedComparable = [];
        $provisionalPrices = [];
        $sports = [];
        $strengths = ['strong' => 0, 'partial' => 0, 'insufficient' => 0];
        $supports = [];

        foreach ($conversations as $thread) {
            $priced = $thread->filter(fn (HistoricalMarketResponse $response): bool => in_array($response->outcome, ['quoted', 'revised'], true) && is_numeric($response->premium) && (float) $response->premium > 1)
                ->sortBy(fn (HistoricalMarketResponse $response): string => ($response->quoted_on?->format('Y-m-d') ?? '').str_pad((string) $response->sequence, 4, '0', STR_PAD_LEFT));
            $selected = $priced->last();

            if (! $selected instanceof HistoricalMarketResponse) {
                if ($thread->contains(fn (HistoricalMarketResponse $response): bool => $response->outcome === 'declined')) {
                    $declined++;
                }

                continue;
            }

            $quoted++;
            $risk = is_array($selected->quote?->risk) ? $selected->quote->risk : [];
            $historical = $this->historical($selected, $risk);
            $comparison = $this->strength->classify($current, $historical);
            $strengths[$comparison['strength']]++;
            $sport = trim((string) ($risk['sporting_profession'] ?? ''));
            $sportLabel = $sport === '' ? 'Not recorded' : $sport;
            $sports[$sportLabel] = ($sports[$sportLabel] ?? 0) + 1;
            $confirmed = $selected->confirmation === 'verified';
            $premium = (float) $selected->premium;

            if ($confirmed && in_array($comparison['strength'], ['strong', 'partial'], true)) {
                $verifiedComparable[] = $premium;
            }

            if (! $confirmed) {
                $provisionalPrices[] = $premium;
            }

            if (count($supports) < 4) {
                $supports[] = [
                    'premium' => $premium,
                    'confirmed' => $confirmed,
                    'sport' => $sportLabel,
                    'vehicle' => $this->vehicleLabel($risk),
                    'date' => $selected->quoted_on?->toDateString() ?? '',
                    'excess' => $selected->compulsory_excess,
                    'strength' => $comparison['strength'],
                    'differences' => $comparison['differences'],
                    'factors' => $comparison['factors'],
                    'evidence' => $canReadEvidence ? route('email-intelligence.index', ['section' => 'quotations', 'observation' => $selected->id]) : null,
                    'historical_test' => $testMode || (($risk['historical_test'] ?? false) === true),
                ];
            }
        }

        $comparable = $strengths['strong'] + $strengths['partial'];
        $indicative = count($verifiedComparable) >= 5 ? $this->median($verifiedComparable) : null;
        $organisationId = (string) ($responses->first()?->underwriter_organisation_id ?? '');

        return [
            'insurer' => $insurer,
            'quoted' => $quoted,
            'declined' => $declined,
            'comparable' => $comparable,
            'strong' => $strengths['strong'],
            'partial' => $strengths['partial'],
            'insufficient' => $strengths['insufficient'],
            'verified_comparable' => count($verifiedComparable),
            'indicative' => $indicative,
            'confirmed_low' => $verifiedComparable === [] ? null : min($verifiedComparable),
            'confirmed_high' => $verifiedComparable === [] ? null : max($verifiedComparable),
            'provisional_low' => $provisionalPrices === [] ? null : min($provisionalPrices),
            'provisional_high' => $provisionalPrices === [] ? null : max($provisionalPrices),
            'provisional_count' => count($provisionalPrices),
            'sports' => $sports,
            'reasons' => $this->reasons($insurer, $quoted, $declined, $comparable, $sports, $current),
            'limitations' => $this->limitations($quoted, $comparable, count($verifiedComparable), $testMode, $strengths['insufficient']),
            'historical_test' => $testMode,
            'contact_id' => $this->contactId($insurer),
            'organisation_id' => $organisationId,
            'supports' => $supports,
        ];
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    private function current(array $proposal): array
    {
        $values = MotorRiskProfile::fromProposal('private_car', $proposal)->values;
        $age = null;
        $dob = $values['date_of_birth'] ?? null;

        if (is_string($dob) && strtotime($dob) !== false) {
            $age = (string) CarbonImmutable::parse($dob)->diffInYears(CarbonImmutable::now());
        }

        return [
            'sporting_profession' => strtolower(trim((string) ($values['sporting_profession'] ?? ''))),
            'cover_type' => strtolower(trim((string) ($values['cover_type'] ?? ''))),
            'vehicle_value' => trim((string) ($values['vehicle_value'] ?? '')),
            'ncb_years' => trim((string) ($values['ncb_years'] ?? '')),
            'claims' => strtolower(trim((string) ($values['claims'] ?? ''))),
            'convictions' => strtolower(trim((string) ($values['convictions'] ?? ''))),
            'driver_age' => $age ?? '',
            'driving_experience' => trim((string) ($values['licence_held'] ?? '')),
            'annual_mileage' => trim((string) ($values['annual_mileage'] ?? '')),
            'business_use' => $this->yesNo((string) ($values['employer_business'] ?? '')),
            'location_area' => $this->outward((string) ($values['overnight_postcode'] ?? '')),
        ];
    }

    /**
     * @param  array<string, mixed>  $risk
     * @return array<string, mixed>
     */
    private function historical(HistoricalMarketResponse $response, array $risk): array
    {
        return [
            'sporting_profession' => strtolower(trim((string) ($risk['sporting_profession'] ?? ''))),
            'cover_type' => strtolower(trim((string) ($response->cover_type ?: ($risk['cover_type'] ?? '')))),
            'vehicle_value' => trim((string) ($risk['vehicle_value'] ?? '')),
            'ncb_years' => trim((string) ($risk['ncb_years'] ?? '')),
            'claims' => strtolower(trim((string) ($risk['claims'] ?? ''))),
            'convictions' => strtolower(trim((string) ($risk['convictions'] ?? ''))),
            'driver_age' => trim((string) ($risk['driver_age'] ?? '')),
            'driving_experience' => trim((string) ($risk['driving_experience'] ?? '')),
            'annual_mileage' => trim((string) ($risk['annual_mileage'] ?? '')),
            'business_use' => $this->yesNo((string) ($risk['business_use'] ?? '')),
            'location_area' => $this->outward((string) ($risk['location_area'] ?? '')),
        ];
    }

    /**
     * @param  array<string, int>  $sports
     * @param  array<string, mixed>  $current
     * @return list<string>
     */
    private function reasons(string $insurer, int $quoted, int $declined, int $comparable, array $sports, array $current): array
    {
        $reasons = [];

        if ($quoted > 0) {
            $reasons[] = $insurer.' has '.$quoted.' quoted conversation'.($quoted === 1 ? '' : 's').' in the imported correspondence.';
        }

        if ($declined > 0) {
            $reasons[] = $declined.' conversation'.($declined === 1 ? '' : 's').' ended in a decline.';
        }

        $recorded = array_filter($sports, fn (int $count, string $sport): bool => $sport !== 'Not recorded', ARRAY_FILTER_USE_BOTH);

        if ($recorded !== []) {
            $parts = [];

            foreach ($recorded as $sport => $count) {
                $parts[] = $count.' '.$sport;
            }

            $reasons[] = 'Sporting profession was recorded as '.implode(', ', $parts).'.';
        }

        if ($quoted === 0 && $declined === 0) {
            $reasons[] = 'No annual premium or decline was extracted, so there is no price to compare.';
        } elseif ($comparable === 0) {
            $reasons[] = 'None of the recorded risks is close enough to estimate a premium for this quotation.';
        } else {
            $reasons[] = $comparable.' recorded risk'.($comparable === 1 ? ' is' : 's are').' at least a partial comparison.';
        }

        if (($current['sporting_profession'] ?? '') !== '' && ($sports['Not recorded'] ?? 0) === array_sum($sports)) {
            $reasons[] = 'The imported conversations do not record a sporting profession, so that part of this risk cannot be compared.';
        }

        return $reasons;
    }

    /**
     * @return list<string>
     */
    private function limitations(int $quoted, int $comparable, int $verifiedComparable, bool $testMode, int $insufficient): array
    {
        $limits = [];

        if ($testMode) {
            $limits[] = 'Historical test data. The original correspondence dates are unchanged.';
        }

        if ($verifiedComparable < 5) {
            $limits[] = 'There are not five verified comparable quotations, so no indicative premium is given.';
        }

        if ($insufficient > 0) {
            $limits[] = $insufficient.' quoted conversation'.($insufficient === 1 ? ' does' : 's do').' not contain enough risk detail for a meaningful comparison.';
        }

        if ($quoted > 0 && $comparable === 0) {
            $limits[] = 'A market can still be approached. The missing comparison is not a decline.';
        }

        return $limits;
    }

    /**
     * @param  array<string, mixed>  $risk
     */
    private function vehicleLabel(array $risk): string
    {
        $vehicle = trim((string) ($risk['vehicle'] ?? ''));
        $vehicle = preg_replace('/\b[A-Z]{2}\d{2}\s?[A-Z]{3}\b/i', '', $vehicle) ?? $vehicle;

        return trim($vehicle);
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

    private function yesNo(string $value): string
    {
        $value = strtolower(trim($value));

        return match ($value) {
            'y', 'yes' => 'yes',
            'n', 'no' => 'no',
            default => $value,
        };
    }

    private function outward(string $postcode): string
    {
        $postcode = strtoupper(trim($postcode));

        if (preg_match('/^([A-Z]{1,2}\d[A-Z\d]?)/', $postcode, $match) !== 1) {
            return '';
        }

        return $match[1];
    }

    private function contactId(string $insurer): ?string
    {
        $contact = UnderwriterContact::query()
            ->where('status', 'active')
            ->whereHas('organisation', function ($query) use ($insurer): void {
                $query->where('status', 'active')->whereRaw('lower(name) = ?', [strtolower($insurer)]);
            })
            ->value('id');

        return is_string($contact) ? $contact : null;
    }
}

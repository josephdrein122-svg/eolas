<?php

namespace App\Services\Underwriting;

use App\Enums\UnderwriterSubmissionStatus;
use App\Models\UnderwriterResponse;
use App\Models\UnderwriterSubmission;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Counts stored submissions and responses. It does not rank or predict an underwriter.
 */
class SubmissionEvidence
{
    /**
     * @return array{note: string, responses: int, rows: list<array<string, mixed>>}
     */
    public function recorded(): array
    {
        $submissions = UnderwriterSubmission::query()
            ->with(['organisation', 'responses'])
            ->whereNotNull('submitted_on')
            ->get()
            ->groupBy('underwriter_organisation_id');

        $rows = [];

        foreach ($submissions as $group) {
            $premiums = [];
            $responseDays = [];
            $counts = [
                'quoted' => 0,
                'declined' => 0,
                'referred' => 0,
                'information_requested' => 0,
                'accepted' => 0,
                'awaiting' => 0,
            ];

            foreach ($group as $submission) {
                $counts[$this->bucket($submission->status)] = ($counts[$this->bucket($submission->status)] ?? 0) + 1;
                $first = $submission->responses->sortBy('sequence')->first();

                if ($submission->submitted_on !== null && $first instanceof UnderwriterResponse) {
                    $responseDays[] = (int) $submission->submitted_on->startOfDay()->diffInDays($first->created_at->copy()->startOfDay());
                }

                foreach ($submission->responses as $response) {
                    if ($response->premium === null) {
                        continue;
                    }

                    if (! in_array($response->status, [UnderwriterSubmissionStatus::Quoted, UnderwriterSubmissionStatus::Accepted], true)) {
                        continue;
                    }

                    $premiums[] = (string) $response->premium;
                }
            }

            $rows[] = [
                'organisation' => $group->first()?->organisation?->name ?? 'Underwriter',
                'submitted' => $group->count(),
                'awaiting' => $counts['awaiting'],
                'quoted' => $counts['quoted'],
                'declined' => $counts['declined'],
                'referred' => $counts['referred'],
                'information_requested' => $counts['information_requested'],
                'accepted' => $counts['accepted'],
                'minimum_premium' => $this->extreme($premiums, true),
                'median_premium' => $this->median($premiums),
                'average_premium' => $this->average($premiums),
                'maximum_premium' => $this->extreme($premiums, false),
                'average_response_days' => $responseDays === [] ? null : (int) round(array_sum($responseDays) / count($responseDays)),
            ];
        }

        return [
            'note' => 'These figures count stored responses. They are not a prediction and they are not a current quotation.',
            'responses' => UnderwriterResponse::query()->count(),
            'rows' => $rows,
        ];
    }

    private function bucket(UnderwriterSubmissionStatus $status): string
    {
        return match ($status) {
            UnderwriterSubmissionStatus::Quoted => 'quoted',
            UnderwriterSubmissionStatus::Declined => 'declined',
            UnderwriterSubmissionStatus::Referred => 'referred',
            UnderwriterSubmissionStatus::InformationRequested => 'information_requested',
            UnderwriterSubmissionStatus::Accepted => 'accepted',
            UnderwriterSubmissionStatus::AwaitingResponse => 'awaiting',
            default => 'other',
        };
    }

    /**
     * @param  list<string>  $premiums
     */
    private function median(array $premiums): ?string
    {
        if ($premiums === []) {
            return null;
        }

        usort($premiums, fn (string $left, string $right): int => BigDecimal::of($left)->compareTo($right));
        $count = count($premiums);
        $middle = intdiv($count, 2);

        if ($count % 2 === 1) {
            return Money::of($premiums[$middle]);
        }

        return Money::of((string) BigDecimal::of($premiums[$middle - 1])->plus($premiums[$middle])->dividedBy(2, 2, RoundingMode::HalfUp));
    }

    /**
     * @param  list<string>  $premiums
     */
    private function average(array $premiums): ?string
    {
        if ($premiums === []) {
            return null;
        }

        $total = BigDecimal::zero();

        foreach ($premiums as $premium) {
            $total = $total->plus($premium);
        }

        return (string) $total->dividedBy(count($premiums), 2, RoundingMode::HalfUp);
    }

    /**
     * @param  list<string>  $premiums
     */
    private function extreme(array $premiums, bool $minimum): ?string
    {
        if ($premiums === []) {
            return null;
        }

        $chosen = $premiums[0];

        foreach ($premiums as $premium) {
            $comparison = BigDecimal::of($premium)->compareTo($chosen);
            $chosen = ($minimum ? $comparison < 0 : $comparison > 0) ? $premium : $chosen;
        }

        return Money::of($chosen);
    }
}

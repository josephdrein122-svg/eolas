<?php

namespace App\Services\Ai;

use App\Enums\AgreementStatus;
use App\Enums\QuoteStatus;
use App\Enums\RuleStatus;
use App\Models\Brand;
use App\Models\CommercialRule;
use App\Models\InsurancePolicy;
use App\Models\Insurer;
use App\Models\InsurerAgreement;
use App\Models\Quotation;
use App\Models\UnderwriterOrganisation;
use App\Models\User;
use App\Services\Intelligence\DailyPlan;
use App\Services\Intelligence\VerifiedUnderwriterStatistics;
use Illuminate\Support\Facades\Context;

/**
 * Permission-scoped counts for Ask Eòlas. The packet has no customer identity and no SQL.
 */
class OperationalBrief
{
    public function __construct(
        private DailyPlan $plan,
        private VerifiedUnderwriterStatistics $underwriters,
    ) {}

    /**
     * @return array<string, string>
     */
    public static function fields(): array
    {
        return [
            'broker' => 'The selected broker’s name.',
            'topic' => 'The kind of question, such as daily priorities, outstanding quotations, renewals or insurer distribution. The words of the question are not included.',
            'work' => 'Counts only: open tasks, overdue tasks, outstanding quotations, outstanding underwriter replies, renewals within 30 days, quotations approaching their start date, and open referrals. Task titles are not included.',
            'commercial' => 'Quotation, conversion, referral, agreement and rule counts, plus directory insurer names with policy counts. Included only for a role that can open the command centre. Customer records are not included.',
            'underwriters' => 'Verified historical counts for Private Car. A directory insurer name is included only when it matches the underwriter directory. Demonstration records are excluded, and the prices are described as historical.',
        ];
    }

    public function matches(string $prompt): bool
    {
        return preg_match('/\b(focus|today|priorit\w*|outstanding|quotations?|distribution|management|pipeline|chas\w*|overdue|tasks?|renewals?|insurers?|conversion|underwriters?|referrals?|agreements?|expir\w*|commercial|approvals?)\b/i', $prompt) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    public function forQuestion(User $user, string $prompt): array
    {
        $brandId = Context::get('brand_id');
        $broker = is_string($brandId) ? Brand::query()->whereKey($brandId)->value('name') : null;
        $packet = [
            'personal_data' => false,
            'category' => 'operational_brief',
            'broker' => is_string($broker) && $broker !== '' ? $broker : 'not stored',
            'topic' => $this->topic($prompt),
            'work' => $this->work($user),
        ];

        if ($user->hasPermission('manager.command_center.view')) {
            $packet['commercial'] = $this->commercial();
        } else {
            $packet['commercial'] = 'Withheld. This role does not have the command centre.';
        }

        if (preg_match('/\bunderwriters?\b/i', $prompt) === 1 && $user->hasPermission('intelligence.view')) {
            $packet['underwriters'] = $this->underwriterSummary();
        }

        return $packet;
    }

    /**
     * @param  array<string, mixed>  $packet
     */
    public function narrate(array $packet): string
    {
        $work = is_array($packet['work'] ?? null) ? $packet['work'] : [];
        $lines = [
            $this->topicIntro((string) ($packet['topic'] ?? 'daily_priorities')),
            'Counted in Eòlas for this broker and your permissions.',
            'Open tasks: '.(int) ($work['open_tasks'] ?? 0).'.',
            'Overdue tasks: '.(int) ($work['overdue_tasks'] ?? 0).'.',
            'Outstanding quotations: '.(int) ($work['quotations_outstanding'] ?? 0).'.',
            'Underwriter replies outstanding: '.(int) ($work['underwriter_replies_outstanding'] ?? 0).'.',
            'Renewals within 30 days: '.(int) ($work['renewals_within_30_days'] ?? 0).'.',
            'Quotations approaching their start date: '.(int) ($work['quotations_approaching_start'] ?? 0).'.',
            'Open referrals: '.(int) ($work['open_referrals'] ?? 0).'.',
        ];

        if (is_array($packet['commercial'] ?? null)) {
            $commercial = $packet['commercial'];
            $lines[] = 'Quotations excluding demonstration records: '.(int) ($commercial['quotations'] ?? 0).'.';
            $lines[] = 'Converted: '.(int) ($commercial['converted'] ?? 0).' of '.(int) ($commercial['completed'] ?? 0).' completed quotations.';
            $lines[] = $commercial['quote_to_sale'] === null
                ? 'The conversion percentage is withheld because fewer than five completed quotations are stored.'
                : 'Quote to sale: '.$commercial['quote_to_sale'].'%. This is a stored ratio, not a predicted change.';
            $lines[] = 'Agreements awaiting approval: '.(int) ($commercial['agreements_awaiting_approval'] ?? 0).'.';
            $lines[] = 'Published agreements expiring within 30 days: '.(int) ($commercial['agreements_expiring'] ?? 0).'.';
            $lines[] = 'Commercial rules awaiting approval: '.(int) ($commercial['rules_awaiting_approval'] ?? 0).'.';
            $lines[] = 'Referral reasons are not stored as a separate list. Open referrals are counted above.';
            foreach (is_array($commercial['insurers_by_policies'] ?? null) ? $commercial['insurers_by_policies'] : [] as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $lines[] = (string) ($row['insurer'] ?? 'Not recorded').': '.(int) ($row['policies'] ?? 0).' stored policies.';
            }
        } else {
            $lines[] = 'Insurer, conversion and agreement figures stay in the command centre for roles that can view it.';
        }

        if (is_array($packet['underwriters'] ?? null)) {
            $lines[] = (string) ($packet['underwriters']['message'] ?? 'No underwriter comparison was available.');
            $lines[] = 'Historical premiums are not current quotations.';
        }

        $lines[] = 'The records themselves stay on Eòlas Intelligence, Tasks and Renewals.';

        return implode(' ', $lines);
    }

    /**
     * @return array<string, int>
     */
    private function work(User $user): array
    {
        $counts = [
            'open_tasks' => 0,
            'overdue_tasks' => 0,
            'quotations_outstanding' => Quotation::query()
                ->whereIn('status', [QuoteStatus::Quoted->value, QuoteStatus::Referred->value])
                ->whereDoesntHave('versions', fn ($query) => $query->where('proposal_data->sample_record', true))
                ->count(),
            'underwriter_replies_outstanding' => 0,
            'renewals_within_30_days' => 0,
            'quotations_approaching_start' => 0,
            'open_referrals' => 0,
        ];

        foreach ($this->plan->forUser($user) as $item) {
            $reason = (string) ($item['reason'] ?? '');
            $title = (string) ($item['title'] ?? '');

            if (str_contains($reason, 'task due date has passed')) {
                $counts['overdue_tasks']++;
                $counts['open_tasks']++;
            } elseif (str_contains($reason, 'task is open')) {
                $counts['open_tasks']++;
            } elseif ($title === 'Underwriter reply outstanding') {
                $counts['underwriter_replies_outstanding']++;
            } elseif ($title === 'Renewal approaching') {
                $counts['renewals_within_30_days']++;
            } elseif ($title === 'Referral still open') {
                $counts['open_referrals']++;
            } elseif ($title === 'Quotation approaching its start date') {
                $counts['quotations_approaching_start']++;
            }
        }

        return $counts;
    }

    private function topic(string $prompt): string
    {
        $text = strtolower($prompt);

        return match (true) {
            str_contains($text, 'underwriter') => 'underwriters',
            str_contains($text, 'renewal') => 'renewals',
            str_contains($text, 'insurer') || str_contains($text, 'distribution') => 'insurer_distribution',
            str_contains($text, 'conversion') || str_contains($text, 'quote to sale') => 'conversion',
            str_contains($text, 'agreement') || str_contains($text, 'expir') => 'agreements',
            str_contains($text, 'outstanding') || str_contains($text, 'quotation') => 'outstanding_quotations',
            str_contains($text, 'commercial') || str_contains($text, 'approval') || str_contains($text, 'management') => 'management',
            default => 'daily_priorities',
        };
    }

    private function topicIntro(string $topic): string
    {
        return match ($topic) {
            'outstanding_quotations' => 'Outstanding quotations are the stored quotations still quoted or referred.',
            'renewals' => 'Renewals below are those due within 30 days.',
            'insurer_distribution' => 'Insurer distribution below counts stored policies by directory insurer.',
            'underwriters' => 'Underwriter figures below are historical and are not current quotations.',
            'conversion' => 'Conversion below uses stored completed quotations. It is not a forecast.',
            'agreements' => 'Agreement figures below are stored records awaiting approval or nearing their end date.',
            'management' => 'Management figures below are stored counts. A missing figure is not estimated.',
            default => 'Today\'s priorities below are counts of stored work.',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function commercial(): array
    {
        $quotations = Quotation::query()
            ->whereDoesntHave('versions', fn ($query) => $query->where('proposal_data->sample_record', true))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $converted = (int) ($quotations['converted'] ?? 0);
        $completed = (int) $quotations->only(['quoted', 'accepted', 'declined', 'referred', 'expired', 'converted'])->sum();
        $insurers = InsurancePolicy::query()
            ->with('insurer')
            ->get()
            ->groupBy(fn (InsurancePolicy $policy): string => $policy->insurer?->name ?? 'Not recorded')
            ->map(fn ($policies, string $name): array => ['insurer' => $name, 'policies' => $policies->count()])
            ->sortByDesc('policies')
            ->take(5)
            ->values()
            ->all();

        return [
            'quotations' => (int) $quotations->sum(),
            'converted' => $converted,
            'completed' => $completed,
            'referred' => (int) ($quotations['referred'] ?? 0),
            'quote_to_sale' => $completed >= 5 ? round(($converted / $completed) * 100, 1) : null,
            'insurers_by_policies' => $insurers,
            'agreements_awaiting_approval' => InsurerAgreement::query()->where('status', AgreementStatus::PendingApproval)->count(),
            'agreements_expiring' => InsurerAgreement::query()
                ->where('status', AgreementStatus::Published)
                ->whereNotNull('effective_until')
                ->whereDate('effective_until', '>=', now()->toDateString())
                ->whereDate('effective_until', '<=', now()->addDays(30)->toDateString())
                ->count(),
            'rules_awaiting_approval' => CommercialRule::query()->where('status', RuleStatus::PendingApproval)->count(),
        ];
    }

    /**
     * @return array{sufficient: bool, compared: int, message: string}
     */
    private function underwriterSummary(): array
    {
        $summary = $this->underwriters->summarise(['product' => 'private_car']);
        $minimum = (int) config('eolas_ai.minimum_comparable_quotes');
        $eligible = array_values(array_filter(
            $summary['rows'],
            fn (array $row): bool => ($row['quotations_returned'] ?? 0) >= $minimum && ($row['average_premium'] ?? null) !== null,
        ));

        if ($eligible === []) {
            return [
                'sufficient' => false,
                'compared' => $summary['compared'],
                'message' => 'There are '.$summary['compared'].' verified comparable Private Car replies and none reach '.$minimum.' returned quotations. No underwriter is suggested.',
            ];
        }

        $known = Insurer::query()->pluck('name')
            ->merge(UnderwriterOrganisation::query()->pluck('name'))
            ->filter(fn (mixed $name): bool => is_string($name) && $name !== '')
            ->all();
        $named = array_values(array_filter(
            $eligible,
            fn (array $row): bool => is_string($row['insurer'] ?? null) && in_array($row['insurer'], $known, true),
        ));

        if ($named === []) {
            return [
                'sufficient' => false,
                'compared' => $summary['compared'],
                'message' => 'Verified replies exist, but none of the insurer names match the directory, so no name is included and no underwriter is suggested.',
            ];
        }

        $first = $named[0];

        return [
            'sufficient' => true,
            'compared' => $summary['compared'],
            'message' => $first['insurer'].' has '.$first['quotations_returned'].' historical quotations in the verified set. These prices are historical, not current quotations. Demonstration records are excluded.',
        ];
    }
}

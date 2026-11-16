<?php

namespace App\Services\Intelligence;

use App\Enums\QuoteStatus;
use App\Enums\TaskStatus;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Quotation;
use App\Models\Renewal;
use App\Models\Task;
use App\Models\UnderwriterSubmission;
use App\Models\User;

class DailyPlan
{
    /**
     * @return list<array{priority: string, title: string, reason: string, href: ?string, when: string}>
     */
    public function forUser(User $user): array
    {
        $team = $user->hasPermission('manager.command_center.view');
        $items = [];

        $tasks = Task::query()
            ->with('customer')
            ->whereNotIn('status', [TaskStatus::Completed, TaskStatus::Cancelled])
            ->when(! $team, fn ($query) => $query->where('assigned_user_id', $user->id))
            ->whereNotNull('due_at')
            ->orderBy('due_at')
            ->limit(20)
            ->get();

        foreach ($tasks as $task) {
            $overdue = $task->due_at !== null && $task->due_at->isPast();
            $items[] = [
                'priority' => $overdue ? 'urgent' : 'normal',
                'title' => $task->title,
                'reason' => $overdue
                    ? 'The task due date has passed. This priority uses the stored due date only.'
                    : 'The task is open and has a due date.',
                'href' => route('tasks.show', $task),
                'when' => $task->due_at?->timezone('Europe/London')->format('d/m/Y H:i') ?? 'Not recorded',
            ];
        }

        $submissions = UnderwriterSubmission::query()
            ->with('quotation')
            ->whereIn('status', [UnderwriterSubmissionStatus::AwaitingResponse, UnderwriterSubmissionStatus::InformationRequested])
            ->when(! $team, fn ($query) => $query->where(function ($query) use ($user): void {
                $query->where('assigned_user_id', $user->id)->orWhere('created_by', $user->id);
            }))
            ->limit(20)
            ->get();

        foreach ($submissions as $submission) {
            $overdue = $submission->follow_up_on !== null && $submission->follow_up_on->isBefore(today());
            $items[] = [
                'priority' => $overdue ? 'urgent' : 'soon',
                'title' => 'Underwriter reply outstanding',
                'reason' => $overdue
                    ? 'The recorded follow-up date has passed and the submission is still open.'
                    : 'The submission is waiting for an underwriter. No response time has been guessed.',
                'href' => $submission->quotation ? route('quotations.show', $submission->quotation) : null,
                'when' => $submission->follow_up_on?->format('d/m/Y') ?? 'No follow-up date',
            ];
        }

        $renewals = Renewal::query()
            ->with('policy')
            ->whereDate('renewal_date', '>=', now()->toDateString())
            ->whereDate('renewal_date', '<=', now()->addDays(30)->toDateString())
            ->when(! $team, fn ($query) => $query->where('assigned_user_id', $user->id))
            ->orderBy('renewal_date')
            ->limit(20)
            ->get();

        foreach ($renewals as $renewal) {
            $soon = $renewal->renewal_date !== null && $renewal->renewal_date->lte(now()->addDays(7));
            $items[] = [
                'priority' => $soon ? 'urgent' : 'soon',
                'title' => 'Renewal approaching',
                'reason' => 'The stored renewal date is within 30 days. No renewal probability has been calculated.',
                'href' => route('renewals.index'),
                'when' => $renewal->renewal_date?->format('d/m/Y') ?? 'Not recorded',
            ];
        }

        $quotes = Quotation::query()
            ->with('latestVersion')
            ->whereIn('status', [QuoteStatus::Quoted, QuoteStatus::Referred])
            ->whereDate('inception_date', '<=', now()->addDays(14)->toDateString())
            ->when(! $team, fn ($query) => $query->where('created_by', $user->id))
            ->orderBy('inception_date')
            ->limit(20)
            ->get()
            ->reject(fn (Quotation $quotation): bool => (bool) ($quotation->latestVersion?->proposal_data['sample_record'] ?? false));

        foreach ($quotes as $quotation) {
            $items[] = [
                'priority' => $quotation->status === QuoteStatus::Referred ? 'soon' : 'urgent',
                'title' => $quotation->status === QuoteStatus::Referred ? 'Referral still open' : 'Quotation approaching its start date',
                'reason' => 'The quotation status and inception date are stored. A reason for any customer delay is not inferred.',
                'href' => route('quotations.show', $quotation),
                'when' => $quotation->inception_date?->format('d/m/Y') ?? 'Not recorded',
            ];
        }

        usort($items, function (array $left, array $right): int {
            $rank = ['urgent' => 0, 'soon' => 1, 'normal' => 2];

            return ($rank[$left['priority']] ?? 3) <=> ($rank[$right['priority']] ?? 3);
        });

        return $items;
    }
}

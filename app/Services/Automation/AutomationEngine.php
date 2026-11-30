<?php

namespace App\Services\Automation;

use App\Enums\AutomationStatus;
use App\Enums\QuoteStatus;
use App\Enums\RecoveryStatus;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\BrokerReferral;
use App\Models\DiscountApproval;
use App\Models\InsurancePolicy;
use App\Models\PolicyDocumentRequirement;
use App\Models\Quotation;
use App\Models\Task;
use App\Models\User;
use App\Notifications\StaffNotification;
use App\Services\ActivityRecorder;
use App\Services\Recovery\QuoteRecoveryService;
use App\Services\Tasks\TaskService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;

class AutomationEngine
{
    /** @var array<string, string> */
    public const TRIGGERS = [
        'quotation_created' => 'Quotation created',
        'quotation_updated' => 'Quotation updated',
        'quotation_unsold' => 'Quotation not sold after a period',
        'quotation_lost' => 'Quotation marked lost',
        'lead_assigned' => 'New quotation assigned to an agent',
        'approval_requested' => 'Manager approval requested',
        'approval_completed' => 'Manager approval completed',
        'referral_created' => 'Underwriting referral created',
        'referral_overdue' => 'Underwriting referral overdue',
        'document_outstanding' => 'Required document outstanding',
        'task_overdue' => 'Customer task overdue',
        'renewal_due' => 'Policy approaching renewal',
    ];

    /** @var list<string> */
    public const SCHEDULED = [
        'quotation_unsold',
        'referral_overdue',
        'document_outstanding',
        'task_overdue',
        'renewal_due',
    ];

    public function __construct(
        private TaskService $tasks,
        private ActivityRecorder $activity,
        private QuoteRecoveryService $recovery,
    ) {}

    public function dispatchFor(string $trigger, Model $subject): void
    {
        if (Context::get('automation_running') === true) {
            return;
        }

        $brandId = (string) $subject->getAttribute('brand_id');

        if ($brandId === '') {
            return;
        }

        Automation::query()
            ->withoutGlobalScopes()
            ->where('brand_id', $brandId)
            ->where('status', AutomationStatus::Active->value)
            ->where('trigger_key', $trigger)
            ->orderBy('id')
            ->each(function (Automation $automation) use ($subject): void {
                \App\Jobs\ExecuteAutomation::dispatch($automation->id, $subject::class, (string) $subject->getKey())
                    ->delay(now()->addMinutes(max(0, $automation->delay_minutes)));
            });
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(Automation $automation, Model $subject, bool $preview = false, bool $defer = false): ?array
    {
        $previous = Context::get('brand_id');
        Context::add('brand_id', $automation->brand_id);
        $quotation = $this->quotation($subject);
        $matched = $this->triggerMatches($automation, $subject, $quotation);
        $conditions = $this->conditions($automation->conditions ?? [], $quotation, $subject);
        $passed = $matched && ($conditions['passed'] ?? true);

        if ($preview || ! $passed) {
            Context::add('brand_id', $previous);

            return [
                'status' => $passed ? 'matched' : 'skipped',
                'trigger_matched' => $matched,
                'conditions' => $conditions,
                'actions' => $passed ? $this->describe($automation) : [],
                'reason' => $matched ? ($passed ? 'The workflow matches.' : 'A condition failed.') : 'The trigger does not match this record.',
            ];
        }

        if ($defer && $automation->delay_minutes > 0) {
            Context::add('brand_id', $previous);

            return ['status' => 'deferred'];
        }

        $existing = AutomationRun::query()->withoutGlobalScopes()->where([
            'automation_id' => $automation->id,
            'subject_type' => $subject::class,
            'subject_id' => (string) $subject->getKey(),
            'trigger_key' => $automation->trigger_key,
        ])->first();

        if ($existing instanceof AutomationRun && $existing->status === 'succeeded') {
            Context::add('brand_id', $previous);

            return [
                'status' => 'skipped',
                'trigger_matched' => true,
                'conditions' => $conditions,
                'actions' => [],
                'reason' => 'This automation has already run for this record.',
            ];
        }

        Context::add('automation_running', true);
        $results = [];
        $error = null;

        try {
            foreach ($automation->actions ?? [] as $action) {
                $results[] = $this->act($automation, $quotation, $subject, $action);
            }

            $status = 'succeeded';
        } catch (\Throwable $exception) {
            $status = 'failed';
            $error = $exception->getMessage();
        } finally {
            Context::add('automation_running', false);
        }

        $payload = [
            'brand_id' => $automation->brand_id,
            'mode' => 'live',
            'status' => $status,
            'trigger_matched' => true,
            'condition_results' => $conditions,
            'action_results' => $results,
            'error' => $error,
            'occurred_at' => now(),
        ];

        if ($existing instanceof AutomationRun) {
            $existing->update($payload);
        } else {
            $automation->runs()->create([
                'subject_type' => $subject::class,
                'subject_id' => (string) $subject->getKey(),
                'trigger_key' => $automation->trigger_key,
                ...$payload,
            ]);
        }

        $automation->forceFill(['last_run_at' => now()])->save();
        Context::add('brand_id', $previous);

        return [
            'status' => $status,
            'trigger_matched' => true,
            'conditions' => $conditions,
            'actions' => $results,
            'reason' => $error ?? 'The workflow ran.',
        ];
    }

    public function scan(): int
    {
        $count = 0;

        Automation::query()
            ->withoutGlobalScopes()
            ->where('status', AutomationStatus::Active->value)
            ->whereIn('trigger_key', self::SCHEDULED)
            ->each(function (Automation $automation) use (&$count): void {
                Context::add('brand_id', $automation->brand_id);

                foreach ($this->dueSubjects($automation) as $subject) {
                    $this->execute($automation, $subject);
                    $count++;
                }

                $automation->forceFill([
                    'last_run_at' => now(),
                    'next_check_at' => now()->addHour(),
                ])->save();
            });

        return $count;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{trigger_key: string, trigger_config: array<string, mixed>, conditions: array<string, mixed>, actions: list<array<string, mixed>>, delay_minutes: int}
     */
    public function definition(array $input): array
    {
        $trigger = (string) ($input['trigger_key'] ?? '');

        if (! array_key_exists($trigger, self::TRIGGERS)) {
            throw ValidationException::withMessages(['trigger_key' => 'Choose a trigger Eòlas can detect.']);
        }

        $hours = max(1, (int) ($input['hours'] ?? 24));
        $conditions = $this->normaliseGroup($input['conditions'] ?? ['operator' => 'and', 'rules' => []]);
        $actions = $this->normaliseActions($input['actions'] ?? []);

        if ($actions === []) {
            throw ValidationException::withMessages(['actions' => 'Add at least one action.']);
        }

        return [
            'trigger_key' => $trigger,
            'trigger_config' => ['hours' => $hours, 'days' => max(1, (int) ($input['days'] ?? 7))],
            'conditions' => $conditions,
            'actions' => $actions,
            'delay_minutes' => max(0, (int) ($input['delay_minutes'] ?? 0)),
        ];
    }

    /**
     * @return list<Model>
     */
    private function dueSubjects(Automation $automation): array
    {
        $hours = (int) ($automation->trigger_config['hours'] ?? 24);
        $days = (int) ($automation->trigger_config['days'] ?? 7);

        return match ($automation->trigger_key) {
            'quotation_unsold' => Quotation::query()
                ->where('created_at', '<=', now()->subHours($hours))
                ->whereNotIn('status', [QuoteStatus::Converted->value, QuoteStatus::Declined->value, QuoteStatus::Expired->value])
                ->whereDoesntHave('policy')
                ->limit(50)
                ->get()
                ->all(),
            'referral_overdue' => BrokerReferral::query()
                ->whereNull('decided_at')
                ->where('created_at', '<=', now()->subDays($days))
                ->limit(50)
                ->get()
                ->all(),
            'document_outstanding' => PolicyDocumentRequirement::query()
                ->whereNull('received_at')
                ->whereDate('due_on', '<', today())
                ->limit(50)
                ->get()
                ->all(),
            'task_overdue' => Task::query()
                ->whereIn('status', [TaskStatus::Open->value, TaskStatus::InProgress->value, TaskStatus::Waiting->value])
                ->whereNotNull('due_at')
                ->where('due_at', '<', now())
                ->limit(50)
                ->get()
                ->all(),
            'renewal_due' => InsurancePolicy::query()
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '>=', today())
                ->whereDate('expiry_date', '<=', today()->addDays($days))
                ->limit(50)
                ->get()
                ->all(),
            default => [],
        };
    }

    private function triggerMatches(Automation $automation, Model $subject, ?Quotation $quotation): bool
    {
        $hours = (int) ($automation->trigger_config['hours'] ?? 24);
        $days = (int) ($automation->trigger_config['days'] ?? 7);

        return match ($automation->trigger_key) {
            'quotation_unsold' => $quotation instanceof Quotation
                && ! $this->recovery->sold($quotation)
                && $quotation->created_at !== null
                && $quotation->created_at->lte(now()->subHours($hours)),
            'quotation_lost' => $quotation instanceof Quotation && ($quotation->lostReason !== null || $quotation->status === QuoteStatus::Declined),
            'referral_overdue' => $subject instanceof BrokerReferral && $subject->decided_at === null && $subject->created_at?->lte(now()->subDays($days)) === true,
            'document_outstanding' => $subject instanceof PolicyDocumentRequirement && $subject->received_at === null,
            'task_overdue' => $subject instanceof Task && $subject->due_at !== null && $subject->due_at->isPast() && in_array($subject->status, [TaskStatus::Open, TaskStatus::InProgress, TaskStatus::Waiting], true),
            'renewal_due' => $subject instanceof InsurancePolicy
                && $subject->expiry_date !== null
                && $subject->expiry_date->between(today(), today()->addDays($days)),
            'approval_completed' => $subject instanceof DiscountApproval && $subject->status !== 'pending',
            'approval_requested' => $subject instanceof DiscountApproval,
            'referral_created' => $subject instanceof BrokerReferral,
            default => $quotation instanceof Quotation || $subject instanceof Task || $subject instanceof InsurancePolicy,
        };
    }

    /**
     * @param  array<string, mixed>  $group
     * @return array{passed: bool, operator: string, rules: list<array<string, mixed>>}
     */
    private function conditions(array $group, ?Quotation $quotation, Model $subject): array
    {
        $operator = ($group['operator'] ?? 'and') === 'or' ? 'or' : 'and';
        $rules = [];

        foreach ($group['rules'] ?? [] as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $rules[] = isset($rule['rules'])
                ? $this->conditions($rule, $quotation, $subject)
                : $this->rule($rule, $quotation, $subject);
        }

        $passed = $rules === []
            || ($operator === 'or'
                ? collect($rules)->contains(fn (array $rule): bool => $rule['passed'] === true)
                : collect($rules)->every(fn (array $rule): bool => $rule['passed'] === true));

        return ['passed' => $passed, 'operator' => $operator, 'rules' => $rules];
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return array{passed: bool, field: string, reason: string}
     */
    private function rule(array $rule, ?Quotation $quotation, Model $subject): array
    {
        $field = (string) ($rule['field'] ?? '');
        $operator = (string) ($rule['operator'] ?? 'eq');
        $expected = (string) ($rule['value'] ?? '');
        $actual = $this->fact($field, $quotation, $subject);
        $passed = match ($operator) {
            'neq' => $actual !== $expected,
            'gte' => is_numeric($actual) && is_numeric($expected) && (float) $actual >= (float) $expected,
            'lte' => is_numeric($actual) && is_numeric($expected) && (float) $actual <= (float) $expected,
            default => $actual === $expected,
        };

        return [
            'passed' => $passed,
            'field' => $field,
            'reason' => $field.' is '.($actual === '' ? 'not recorded' : $actual).($passed ? ', which matches.' : ', which does not match '.$expected.'.'),
        ];
    }

    private function fact(string $field, ?Quotation $quotation, Model $subject): string
    {
        $selection = $quotation?->currentSelection;

        return match ($field) {
            'product' => (string) ($quotation?->product?->code ?? ''),
            'insurer' => (string) ($selection?->insurer_name ?? ''),
            'scheme' => (string) data_get($selection?->snapshot, 'scheme', ''),
            'agent' => (string) ($quotation?->created_by ?? ''),
            'team' => (string) ($quotation?->creator?->teams()->value('teams.id') ?? ''),
            'status' => (string) ($quotation?->status?->value ?? ''),
            'premium' => (string) (Money::of(data_get($selection?->snapshot, 'customer_total')) ?? Money::of($selection?->annual_premium) ?? ''),
            'days_since' => (string) ($quotation?->created_at?->diffInDays(now()) ?? ''),
            'renewal_within_days' => $subject instanceof InsurancePolicy && $subject->expiry_date !== null
                ? (string) today()->diffInDays($subject->expiry_date, false)
                : '',
            'follow_up' => $quotation?->tasks()->whereIn('status', ['open', 'in_progress', 'waiting'])->exists() ? 'yes' : 'no',
            'approval_status' => $subject instanceof DiscountApproval ? (string) $subject->status : (string) (DiscountApproval::query()->where('quotation_id', $quotation?->id)->latest()->value('status') ?? ''),
            'document_status' => $subject instanceof PolicyDocumentRequirement
                ? ($subject->received_at === null ? 'outstanding' : 'received')
                : ($quotation?->documents()->exists() ? 'received' : 'outstanding'),
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array{type: string, result: string}
     */
    private function act(Automation $automation, ?Quotation $quotation, Model $subject, array $action): array
    {
        $type = (string) ($action['type'] ?? '');
        $title = str_replace('{{reference}}', (string) ($quotation?->reference ?? 'record'), (string) ($action['title'] ?? 'Follow up'));

        $result = match ($type) {
            'create_task', 'assign_task' => $this->createTask($quotation, $subject, $title, (string) ($action['assigned_user_id'] ?? '')),
            'notify' => $this->notify($quotation, $title),
            'activity' => $this->note($quotation ?? $subject, $title),
            'mark_follow_up' => $quotation instanceof Quotation ? $this->markFollowUp($quotation) : 'No quotation is attached.',
            'draft_email' => 'Draft held for agent review. Not sent. '.$title,
            'escalate_task' => $this->escalate($subject),
            'add_recovery' => $quotation instanceof Quotation ? $this->addRecovery($quotation) : 'No quotation is attached.',
            default => 'That action is not available.',
        };

        return ['type' => $type, 'result' => $result];
    }

    private function createTask(?Quotation $quotation, Model $subject, string $title, string $assignee): string
    {
        $quotationId = $quotation?->id ?? ($subject instanceof Task ? $subject->quotation_id : null);
        $existing = Task::query()
            ->where('quotation_id', $quotationId)
            ->where('title', $title)
            ->whereIn('status', [TaskStatus::Open->value, TaskStatus::InProgress->value, TaskStatus::Waiting->value])
            ->exists();

        if ($existing) {
            return 'An open task with this title already exists, so another was not created.';
        }

        $task = $this->tasks->create([
            'quotation_id' => $quotationId,
            'customer_id' => $quotation?->customer_id,
            'assigned_user_id' => $assignee !== '' ? $assignee : ($quotation?->created_by),
            'title' => $title,
            'description' => 'Created by an automation. This does not contact the customer.',
            'due_at' => now()->addDay(),
        ], $quotation?->customer);

        return 'Task created: '.$task->title;
    }

    private function notify(?Quotation $quotation, string $title): string
    {
        $user = User::query()->find($quotation?->created_by);

        if (! $user instanceof User) {
            return 'No agent is stored, so no notification was sent.';
        }

        $user->notify(new StaffNotification(
            'Automation',
            $title,
            $quotation instanceof Quotation ? route('quotations.show', $quotation) : route('tasks.index'),
        ));

        return 'Internal notification sent to '.$user->name.'.';
    }

    private function note(Model $subject, string $title): string
    {
        $this->activity->record($subject, 'automation.activity', $title, $subject->getAttribute('customer_id'));

        return 'Activity recorded.';
    }

    private function markFollowUp(Quotation $quotation): string
    {
        $recovery = $this->recovery->ensure($quotation, 'automation', [
            'status' => RecoveryStatus::ContactPending,
            'next_action' => 'Marked for follow-up by an automation.',
        ]);

        if ($recovery->status->open()) {
            $recovery->status = RecoveryStatus::ContactPending;
            $recovery->save();
        }

        return 'The quotation is marked for follow-up in Quote Recovery.';
    }

    private function escalate(Model $subject): string
    {
        if (! $subject instanceof Task) {
            return 'This record is not a task, so nothing was escalated.';
        }

        $subject->priority = TaskPriority::High;
        $subject->save();

        return 'Task priority set to high.';
    }

    private function addRecovery(Quotation $quotation): string
    {
        $this->recovery->ensure($quotation, 'automation', [
            'status' => RecoveryStatus::NewOpportunity,
            'next_action' => 'Added by an automation.',
        ]);

        return 'Added to Quote Recovery.';
    }

    /**
     * @return list<array{type: string, result: string}>
     */
    private function describe(Automation $automation): array
    {
        return array_map(fn (array $action): array => [
            'type' => (string) ($action['type'] ?? ''),
            'result' => 'Would '.(string) ($action['type'] ?? 'run').': '.($action['title'] ?? 'no title').'. Nothing is created in a preview.',
        ], $automation->actions ?? []);
    }

    private function quotation(Model $subject): ?Quotation
    {
        if ($subject instanceof Quotation) {
            return $subject;
        }

        if ($subject instanceof DiscountApproval || $subject instanceof BrokerReferral || $subject instanceof Task || $subject instanceof InsurancePolicy || $subject instanceof PolicyDocumentRequirement) {
            return $subject->quotation;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    private function normaliseGroup(array $group): array
    {
        $allowed = ['product', 'insurer', 'scheme', 'agent', 'team', 'status', 'premium', 'days_since', 'renewal_within_days', 'follow_up', 'approval_status', 'document_status'];
        $rules = [];

        foreach ($group['rules'] ?? [] as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            if (isset($rule['rules'])) {
                $rules[] = $this->normaliseGroup($rule);

                continue;
            }

            $field = (string) ($rule['field'] ?? '');

            if (! in_array($field, $allowed, true)) {
                throw ValidationException::withMessages(['conditions' => 'That condition is not available.']);
            }

            $operator = in_array($rule['operator'] ?? 'eq', ['eq', 'neq', 'gte', 'lte'], true) ? $rule['operator'] : 'eq';
            $rules[] = [
                'field' => $field,
                'operator' => $operator,
                'value' => mb_substr(trim((string) ($rule['value'] ?? '')), 0, 80),
            ];
        }

        return [
            'operator' => ($group['operator'] ?? 'and') === 'or' ? 'or' : 'and',
            'rules' => $rules,
        ];
    }

    /**
     * @param  list<mixed>  $actions
     * @return list<array<string, mixed>>
     */
    private function normaliseActions(array $actions): array
    {
        $allowed = ['create_task', 'assign_task', 'notify', 'activity', 'mark_follow_up', 'draft_email', 'escalate_task', 'add_recovery'];
        $normalised = [];

        foreach ($actions as $action) {
            if (! is_array($action) || ! in_array($action['type'] ?? '', $allowed, true)) {
                continue;
            }

            $normalised[] = [
                'type' => $action['type'],
                'title' => mb_substr(trim((string) ($action['title'] ?? 'Follow up {{reference}}')), 0, 160),
                'assigned_user_id' => (string) ($action['assigned_user_id'] ?? ''),
            ];
        }

        return $normalised;
    }
}

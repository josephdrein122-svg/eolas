<?php

namespace App\Services\Automation;

use App\Enums\AutomationStatus;
use App\Models\Automation;
use App\Models\Brand;

class AutomationCatalogue
{
    public function __construct(private AutomationEngine $engine) {}

    public function install(Brand $brand): void
    {
        foreach ($this->starters() as $starter) {
            $exists = Automation::query()
                ->withoutGlobalScopes()
                ->where('brand_id', $brand->id)
                ->where('name', $starter['name'])
                ->where('starter', true)
                ->exists();

            if ($exists) {
                continue;
            }

            $definition = $this->engine->definition($starter);

            Automation::query()->create([
                'brand_id' => $brand->id,
                'name' => $starter['name'],
                'description' => $starter['description'],
                'status' => AutomationStatus::Draft,
                'starter' => true,
                ...$definition,
            ]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function starters(): array
    {
        return [
            [
                'name' => 'Unsold quotation follow-up after 24 hours',
                'description' => 'Creates one follow-up task when a quotation is still unsold after 24 hours.',
                'trigger_key' => 'quotation_unsold',
                'hours' => 24,
                'conditions' => ['operator' => 'and', 'rules' => []],
                'actions' => [['type' => 'create_task', 'title' => 'Follow up unsold quotation {{reference}}']],
            ],
            [
                'name' => 'Missing documents follow-up',
                'description' => 'Creates a task when a required document is past its due date and has not been received.',
                'trigger_key' => 'document_outstanding',
                'days' => 1,
                'conditions' => ['operator' => 'and', 'rules' => [['field' => 'document_status', 'operator' => 'eq', 'value' => 'outstanding']]],
                'actions' => [['type' => 'create_task', 'title' => 'Chase outstanding document for {{reference}}']],
            ],
            [
                'name' => 'Manager approval overdue',
                'description' => 'Notifies the agent when a manager approval is still pending. It does not approve the discount.',
                'trigger_key' => 'approval_requested',
                'conditions' => ['operator' => 'and', 'rules' => [['field' => 'approval_status', 'operator' => 'eq', 'value' => 'pending']]],
                'actions' => [['type' => 'notify', 'title' => 'Manager approval is still waiting on {{reference}}']],
            ],
            [
                'name' => 'Renewal review preparation',
                'description' => 'Creates a task when a stored policy expiry is inside the chosen number of days. It does not renew the policy.',
                'trigger_key' => 'renewal_due',
                'days' => 30,
                'conditions' => ['operator' => 'and', 'rules' => []],
                'actions' => [['type' => 'create_task', 'title' => 'Prepare renewal review for {{reference}}']],
            ],
            [
                'name' => 'Lost quotation review',
                'description' => 'Adds a lost quotation to Quote Recovery and creates one review task.',
                'trigger_key' => 'quotation_lost',
                'conditions' => ['operator' => 'and', 'rules' => []],
                'actions' => [
                    ['type' => 'add_recovery', 'title' => 'Review lost quotation {{reference}}'],
                    ['type' => 'create_task', 'title' => 'Review lost quotation {{reference}}'],
                ],
            ],
        ];
    }
}

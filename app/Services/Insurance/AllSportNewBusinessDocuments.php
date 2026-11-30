<?php

namespace App\Services\Insurance;

use App\Enums\PolicyStatus;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Brand;
use App\Models\Document;
use App\Models\InsurancePolicy;
use App\Models\PolicyDocumentRequirement;
use App\Models\Task;
use App\Models\User;
use App\Services\ActivityRecorder;
use App\Services\Tasks\TaskService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

/**
 * All Sport Private Car new business asks for licence and no-claims documents
 * within seven days, and opens a chase three days after the sale.
 */
class AllSportNewBusinessDocuments
{
    public function __construct(
        private TaskService $tasks,
        private ActivityRecorder $activity,
    ) {}

    public function request(InsurancePolicy $policy): void
    {
        $policy->loadMissing(['product', 'customer', 'quotation.latestVersion']);

        if (! $this->applies($policy) || $policy->documentRequirements()->exists()) {
            return;
        }

        $zone = (string) config('eolas.display_timezone', 'Europe/London');
        $sold = CarbonImmutable::now($zone);
        $dueOn = $sold->addDays(7)->toDateString();
        $chaseOn = $sold->addDays(3)->startOfDay();
        $drivers = $this->drivers($policy);
        $rows = [];

        foreach ($drivers as $driver) {
            $rows[] = ['kind' => 'licence_front', 'driver_key' => $driver['key'], 'driver_name' => $driver['name'], 'label' => 'Driving licence — front — '.$driver['name']];
            $rows[] = ['kind' => 'licence_back', 'driver_key' => $driver['key'], 'driver_name' => $driver['name'], 'label' => 'Driving licence — back — '.$driver['name']];
            $rows[] = ['kind' => 'licence_summary', 'driver_key' => $driver['key'], 'driver_name' => $driver['name'], 'label' => 'Licence summary — '.$driver['name']];
        }

        $rows[] = ['kind' => 'ncb_proof', 'driver_key' => 'policy', 'driver_name' => 'Policy', 'label' => 'Proof of no claim bonus'];

        $brandId = (string) $policy->brand_id;
        $previous = Context::get('brand_id');
        Context::add('brand_id', $brandId);

        try {
            DB::transaction(function () use ($policy, $rows, $dueOn, $chaseOn, $brandId): void {
                $task = $this->tasks->create([
                    'customer_id' => $policy->customer_id,
                    'policy_id' => $policy->id,
                    'quotation_id' => $policy->quotation_id,
                    'assigned_user_id' => auth()->id() ?: $policy->created_by,
                    'title' => 'Chase outstanding documents — '.$policy->policy_number,
                    'description' => 'All Sport new business Private Car needs the front and back of the driving licence and the licence summary for every driver, and proof of no claim bonus, within 7 days of the sale. Chase the customer on this date if any of those documents have not been received. Documents are due by '.$dueOn.'.',
                    'priority' => TaskPriority::Normal,
                    'due_at' => $chaseOn,
                ]);

                foreach ($rows as $row) {
                    PolicyDocumentRequirement::query()->create([
                        ...$row,
                        'brand_id' => $brandId,
                        'policy_id' => $policy->id,
                        'quotation_id' => $policy->quotation_id,
                        'customer_id' => $policy->customer_id,
                        'task_id' => $task->id,
                        'due_on' => $dueOn,
                    ]);
                }
            });
        } finally {
            if (is_string($previous) && $previous !== '') {
                Context::add('brand_id', $previous);
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function present(?InsurancePolicy $policy, ?string $kind = null, ?string $state = null, ?string $search = null): ?array
    {
        if (! $policy instanceof InsurancePolicy) {
            return null;
        }

        $requirements = $policy->documentRequirements()->with(['document.uploader', 'task'])->orderBy('created_at')->get();

        if ($requirements->isEmpty()) {
            return null;
        }

        $counts = [
            'all' => $requirements->count(),
            'licence_front' => $requirements->where('kind', 'licence_front')->count(),
            'licence_back' => $requirements->where('kind', 'licence_back')->count(),
            'licence_summary' => $requirements->where('kind', 'licence_summary')->count(),
            'ncb_proof' => $requirements->where('kind', 'ncb_proof')->count(),
        ];
        $needle = mb_strtolower(trim((string) $search));
        $visible = $requirements->filter(function (PolicyDocumentRequirement $requirement) use ($kind, $state, $needle): bool {
            if (is_string($kind) && $kind !== '' && $requirement->kind !== $kind) {
                return false;
            }

            if ($state === 'outstanding' && $requirement->received()) {
                return false;
            }

            if ($state === 'stored' && ! $requirement->received()) {
                return false;
            }

            if ($needle === '') {
                return true;
            }

            $haystack = mb_strtolower(implode(' ', array_filter([
                $requirement->label,
                $requirement->driver_name,
                $requirement->document?->name,
                $requirement->document?->reference,
            ])));

            return str_contains($haystack, $needle);
        })->values();
        $task = $requirements->first()?->task;

        return [
            'policy' => $policy,
            'requirements' => $requirements,
            'visible' => $visible,
            'counts' => $counts,
            'outstanding' => $requirements->reject(fn (PolicyDocumentRequirement $requirement): bool => $requirement->received())->count(),
            'due_on' => $requirements->first()?->due_on,
            'task' => $task,
            'kind' => $kind,
            'state' => $state,
            'search' => $search,
        ];
    }

    public function store(InsurancePolicy $policy, PolicyDocumentRequirement $requirement, UploadedFile $file, ?string $reference, bool $shared, User $user): Document
    {
        $path = $file->store('documents/'.$policy->brand_id, 'local');

        return DB::transaction(function () use ($policy, $requirement, $file, $reference, $shared, $user, $path): Document {
            $document = Document::query()->create([
                'brand_id' => $policy->brand_id,
                'customer_id' => $policy->customer_id,
                'policy_id' => $policy->id,
                'quotation_id' => $policy->quotation_id,
                'uploaded_by' => $user->id,
                'name' => $requirement->label,
                'reference' => $reference,
                'disk' => 'local',
                'path' => $path,
                'mime' => $file->getClientMimeType(),
                'size' => $file->getSize() ?: 0,
                'shared_on_portal' => $shared,
            ]);
            $requirement->document_id = $document->id;
            $requirement->received_at = now();
            $requirement->save();
            $this->activity->record($document, 'document.uploaded', 'Document uploaded: '.$document->name, $policy->customer_id);
            $this->completeChase($policy->fresh());

            return $document;
        });
    }

    public function applies(InsurancePolicy $policy): bool
    {
        if ($policy->status !== PolicyStatus::Live || $policy->simulated || $policy->product?->code !== 'private_car') {
            return false;
        }

        $brand = $policy->relationLoaded('brand') ? $policy->brand : Brand::query()->find($policy->brand_id);

        return $brand?->code === 'HBR';
    }

    private function completeChase(InsurancePolicy $policy): void
    {
        $outstanding = $policy->documentRequirements()->whereNull('document_id')->exists();

        if ($outstanding) {
            return;
        }

        $taskId = $policy->documentRequirements()->value('task_id');
        $task = is_string($taskId) ? Task::query()->find($taskId) : null;

        if (! $task instanceof Task || in_array($task->status, [TaskStatus::Completed, TaskStatus::Cancelled], true)) {
            return;
        }

        $this->tasks->updateStatus($task, TaskStatus::Completed);
    }

    /**
     * @return list<array{key: string, name: string}>
     */
    private function drivers(InsurancePolicy $policy): array
    {
        $customer = $policy->customer;
        $proposer = trim((string) $customer?->first_name.' '.(string) $customer?->last_name);
        $drivers = [[
            'key' => 'proposer',
            'name' => $proposer !== '' ? $proposer : (string) ($customer?->display_name ?: 'Proposer'),
        ]];
        $proposal = $policy->quotation?->latestVersion?->proposal_data;
        $additional = is_array($proposal['motor_risk']['additional_drivers'] ?? null) ? $proposal['motor_risk']['additional_drivers'] : [];

        foreach (array_values($additional) as $index => $driver) {
            if (! is_array($driver)) {
                continue;
            }

            $name = trim((string) ($driver['name'] ?? ''));

            if ($name === '') {
                $name = trim(((string) ($driver['first_name'] ?? '')).' '.((string) ($driver['surname'] ?? '')));
            }

            $drivers[] = [
                'key' => 'additional-'.$index,
                'name' => $name !== '' ? $name : 'Additional driver '.($index + 1),
            ];
        }

        return $drivers;
    }
}

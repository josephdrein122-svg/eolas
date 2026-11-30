<?php

namespace App\Services\Underwriting;

use App\Enums\ESignPackStatus;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Activity;
use App\Models\ESignPack;
use App\Models\Quotation;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use App\Notifications\StaffNotification;
use App\Services\ActivityRecorder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;

/**
 * Records one completion or correction event and notifies All Sport staff in the application.
 */
class ESignStaffAlerts
{
    public function __construct(private ActivityRecorder $activity) {}

    public function completed(ESignPack $pack): void
    {
        if ($pack->status !== ESignPackStatus::Signed) {
            return;
        }

        $quotation = $this->quotation($pack);

        if (! $quotation instanceof Quotation) {
            return;
        }

        $snapshot = is_array($pack->snapshot) ? $pack->snapshot : [];

        if (($snapshot['test_delivery'] ?? false) === true) {
            if (! $this->activityExists($quotation, $pack, 'esign_pack.test_signed')) {
                $this->activity->record(
                    $quotation,
                    'esign_pack.test_signed',
                    'A TEST ONLY signature was recorded for '.$pack->reference.'. No policy-setup task was created and cover was not accepted.',
                    $pack->customer_id,
                    ['esign_pack_id' => $pack->id, 'version' => $pack->version_number, 'pack_reference' => $pack->reference],
                );
            }

            return;
        }

        $task = $this->policySetupTask($quotation, $pack);
        $when = $this->when();
        $description = 'E-Signature Completed — '.$when.'. Customer signed Statement of Fact. Pack: '.$pack->reference.'.';
        $properties = [
            'esign_pack_id' => $pack->id,
            'version' => $pack->version_number,
            'pack_reference' => $pack->reference,
            'link' => route('quotations.show', $quotation),
            'link_label' => 'Open the completed pack',
        ];

        if ($task instanceof Task) {
            $description .= ' A policy setup task was created.';
            $properties['task_id'] = $task->id;
        }

        if (! $this->activityExists($quotation, $pack, 'esign_pack.signed')) {
            $this->activity->record(
                $quotation,
                'esign_pack.signed',
                $description,
                $pack->customer_id,
                $properties,
            );
        }

        if (! $this->notificationExists($pack, 'esign_signed')) {
            $this->notify(
                $quotation,
                $pack,
                'esign_signed',
                'Insurance Proposal Accepted',
                $this->name($quotation).' has signed their insurance proposal for quotation '.$quotation->reference.'.',
                $task instanceof Task ? route('tasks.show', $task) : null,
            );
        }
    }

    public function needsCorrection(ESignPack $pack): void
    {
        if ($pack->status !== ESignPackStatus::NeedsCorrection) {
            return;
        }

        $quotation = $this->quotation($pack);

        if (! $quotation instanceof Quotation) {
            return;
        }

        $details = $pack->correction_reason === 'details_incorrect';
        $when = $this->when();

        if (! $this->activityExists($quotation, $pack, 'esign_pack.needs_correction')) {
            $this->activity->record(
                $quotation,
                'esign_pack.needs_correction',
                'E-Signature needs correction — '.$when.'. '.($details
                    ? 'The customer asked for the details to be checked before signing.'
                    : 'The customer asked for another way to sign.').' Pack: '.$pack->reference.'.',
                $pack->customer_id,
                [
                    'esign_pack_id' => $pack->id,
                    'version' => $pack->version_number,
                    'pack_reference' => $pack->reference,
                    'link' => route('quotations.show', $quotation),
                    'link_label' => 'Open the quotation',
                ],
            );
        }

        if (! $this->notificationExists($pack, 'esign_needs_correction')) {
            $this->notify(
                $quotation,
                $pack,
                'esign_needs_correction',
                'Statement of Fact needs correction',
                $details
                    ? $this->name($quotation).' asked for a review of the details on quotation '.$quotation->reference.' before signing.'
                    : $this->name($quotation).' could not complete the signature for quotation '.$quotation->reference.' and asked for another signing method.',
            );
        }
    }

    private function policySetupTask(Quotation $quotation, ESignPack $pack): ?Task
    {
        if (! app(ESignSigning::class)->productionAcceptanceReady($pack)) {
            return null;
        }

        $existing = Task::query()->withoutGlobalScopes()->where('esign_pack_id', $pack->id)->first();

        if ($existing instanceof Task) {
            return $existing;
        }

        $assignment = $this->assignment($quotation, $pack);

        try {
            $task = Task::query()->create([
                'brand_id' => $quotation->brand_id,
                'customer_id' => $quotation->customer_id,
                'quotation_id' => $quotation->id,
                'esign_pack_id' => $pack->id,
                'team_id' => $assignment['team_id'],
                'assigned_user_id' => $assignment['assigned_user_id'],
                'created_by' => $pack->created_by,
                'title' => 'Policy Setup Required — Customer Proposal Accepted',
                'description' => $this->name($quotation).' has reviewed and signed their insurance proposal for quotation '.$quotation->reference.".\n\nPlease review the signed documents, confirm the insurer quotation and premium, and proceed with arranging the insurance policy.\n\nInsurance cover must not be considered active until the policy has been arranged and confirmed.",
                'priority' => TaskPriority::Normal,
                'status' => TaskStatus::Open,
            ]);
        } catch (UniqueConstraintViolationException) {
            return Task::query()->withoutGlobalScopes()->where('esign_pack_id', $pack->id)->first();
        }

        $this->activity->record($task, 'task.created', 'Task created: '.$task->title, $task->customer_id, [
            'esign_pack_id' => $pack->id,
            'version' => $pack->version_number,
        ]);

        $assignee = is_string($task->assigned_user_id) ? User::query()->find($task->assigned_user_id) : null;

        if ($assignee instanceof User) {
            $assignee->notify(new StaffNotification(
                'Task assigned',
                $task->title,
                route('tasks.show', $task),
            ));
        }

        return $task;
    }

    /**
     * @return array{team_id: string|null, assigned_user_id: string|null}
     */
    private function assignment(Quotation $quotation, ESignPack $pack): array
    {
        $team = Team::query()->where('brand_id', $quotation->brand_id)->orderBy('code')->first();

        if ($team instanceof Team) {
            return ['team_id' => $team->id, 'assigned_user_id' => null];
        }

        $owner = User::query()->find($pack->created_by);

        if ($owner instanceof User && $owner->status === 'active' && $owner->canAccessBrand($quotation->brand_id)) {
            return ['team_id' => null, 'assigned_user_id' => $owner->id];
        }

        return ['team_id' => null, 'assigned_user_id' => null];
    }

    private function activityExists(Quotation $quotation, ESignPack $pack, string $event): bool
    {
        return Activity::query()
            ->where('subject_type', Quotation::class)
            ->where('subject_id', $quotation->id)
            ->where('event', $event)
            ->where('properties->esign_pack_id', $pack->id)
            ->exists();
    }

    private function notificationExists(ESignPack $pack, string $event): bool
    {
        return DatabaseNotification::query()
            ->where('data->esign_pack_id', $pack->id)
            ->where('data->event', $event)
            ->exists();
    }

    private function notify(Quotation $quotation, ESignPack $pack, string $event, string $title, string $body, ?string $url = null): void
    {
        $recipients = User::query()
            ->where('status', 'active')
            ->whereHas('brands', fn ($query) => $query->whereKey($quotation->brand_id))
            ->whereHas('roles', function ($roles) use ($quotation): void {
                $roles->whereHas('permissions', fn ($permissions) => $permissions->where('slug', 'quotes.view'))
                    ->where(function ($scope) use ($quotation): void {
                        $scope->where('role_user.brand_scope', $quotation->brand_id)
                            ->orWhere('role_user.brand_scope', '*');
                    });
            })
            ->get();

        Notification::send($recipients, new StaffNotification(
            $title,
            $body,
            $url ?? route('quotations.show', $quotation),
            [
                'esign_pack_id' => $pack->id,
                'event' => $event,
            ],
        ));
    }

    private function quotation(ESignPack $pack): ?Quotation
    {
        $quotation = Quotation::query()->withoutGlobalScopes()->with(['brand', 'customer', 'product'])->find($pack->quotation_id);

        if (! $quotation instanceof Quotation || $quotation->brand?->code !== 'HBR' || $quotation->product?->code !== 'private_car') {
            return null;
        }

        return $quotation;
    }

    private function name(Quotation $quotation): string
    {
        $name = trim((string) $quotation->customer?->display_name);

        return $name !== '' ? $name : 'The customer';
    }

    private function when(): string
    {
        return now()->timezone((string) config('eolas.display_timezone', 'Europe/London'))->format('j F Y, g:i A');
    }
}

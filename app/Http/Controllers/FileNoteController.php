<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreFileNoteRequest;
use App\Models\FileNote;
use App\Models\InsurancePolicy;
use App\Models\Quotation;
use App\Models\Task;
use App\Services\ActivityRecorder;
use App\Services\Tasks\TaskService;
use Illuminate\Http\RedirectResponse;

class FileNoteController extends Controller
{
    public function storeForQuotation(StoreFileNoteRequest $request, Quotation $quotation, ActivityRecorder $activity, TaskService $tasks): RedirectResponse
    {
        $note = $this->store($request, $quotation, $tasks);
        $activity->record($quotation, 'quote.note', 'A note was added to this quotation.', $quotation->customer_id);

        return back()->with('status', $this->status($request, $note));
    }

    public function storeForPolicy(StoreFileNoteRequest $request, InsurancePolicy $insurancePolicy, ActivityRecorder $activity, TaskService $tasks): RedirectResponse
    {
        $note = $this->store($request, $insurancePolicy, $tasks);
        $activity->record($insurancePolicy, 'policy.note', 'A note was added to this policy.', $insurancePolicy->customer_id);

        return back()->with('status', $this->status($request, $note));
    }

    private function store(StoreFileNoteRequest $request, Quotation|InsurancePolicy $record, TaskService $tasks): FileNote
    {
        $note = $record->notes()->create([
            'user_id' => $request->user()?->id,
            'body' => $request->validated('body'),
        ]);

        if ($request->boolean('follow_up') && $request->user()?->can('create', Task::class)) {
            $tasks->create([
                'title' => $request->validated('follow_up_title') ?: 'Follow up',
                'description' => $request->validated('body'),
                'customer_id' => $record->customer_id,
                'quotation_id' => $record instanceof Quotation ? $record->id : $record->quotation_id,
                'policy_id' => $record instanceof InsurancePolicy ? $record->id : null,
                'due_at' => $request->validated('follow_up_due'),
                'assigned_user_id' => $request->user()?->id,
            ], $record->customer);
        }

        return $note;
    }

    private function status(StoreFileNoteRequest $request, FileNote $note): string
    {
        $recorded = 'Recorded '.uk_datetime($note->recorded_at).'.';

        return $request->boolean('follow_up')
            ? 'Note and follow-up task added. '.$recorded
            : 'Note added. '.$recorded;
    }
}

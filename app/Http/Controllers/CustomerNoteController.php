<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCustomerNoteRequest;
use App\Models\Customer;
use App\Models\Task;
use App\Services\Customers\CustomerService;
use App\Services\Tasks\TaskService;
use Illuminate\Http\RedirectResponse;

class CustomerNoteController extends Controller
{
    public function store(StoreCustomerNoteRequest $request, Customer $customer, CustomerService $customers, TaskService $tasks): RedirectResponse
    {
        $customers->addNote($customer, $request->validated('body'), $request->boolean('pinned'));

        if ($request->boolean('follow_up') && $request->user()->can('create', Task::class)) {
            $tasks->create([
                'title' => $request->validated('follow_up_title') ?: 'Follow up',
                'description' => $request->validated('body'),
                'customer_id' => $customer->id,
                'due_at' => $request->validated('follow_up_due'),
                'assigned_user_id' => $request->user()->id,
            ], $customer);
        }

        return back()->with('status', $request->boolean('follow_up') ? 'Note added and a follow-up task was assigned.' : 'Note added.');
    }
}

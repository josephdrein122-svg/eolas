<?php

namespace App\Http\Controllers;

use App\Enums\LostReason;
use App\Enums\RecoveryStatus;
use App\Models\Quotation;
use App\Models\QuoteRecovery;
use App\Models\User;
use App\Services\Recovery\QuoteRecoveryService;
use App\Services\Tasks\TaskService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class QuoteRecoveryController extends Controller
{
    public function index(Request $request, QuoteRecoveryService $recovery): View
    {
        abort_unless($request->user()->hasPermission('quotes.view'), 403);
        $recovery->sync();
        $status = RecoveryStatus::tryFrom($request->string('status')->toString())?->value;
        $rows = QuoteRecovery::query()
            ->with(['quotation.customer', 'quotation.product', 'quotation.currentSelection', 'assignee', 'lostReason'])
            ->when($status, fn ($query) => $query->where('status', $status))
            ->latest()
            ->paginate(25)
            ->withQueryString();
        $open = QuoteRecovery::query()->whereNotIn('status', [
            RecoveryStatus::Recovered->value,
            RecoveryStatus::NotRecoverable->value,
            RecoveryStatus::Closed->value,
        ]);

        return view('intelligence.recovery', [
            'rows' => $rows,
            'statuses' => RecoveryStatus::cases(),
            'total' => (clone $open)->count(),
            'estimated' => (clone $open)->whereNotNull('estimated_revenue')->sum('estimated_revenue'),
            'estimated_count' => (clone $open)->whereNotNull('estimated_revenue')->count(),
            'agents' => User::query()->whereHas('brands', fn ($query) => $query->where('brands.id', Context::get('brand_id')))->orderBy('name')->get(['id', 'name']),
            'canAct' => $request->user()->hasPermission('tasks.manage'),
            'filter' => $status ?? '',
        ]);
    }

    public function storeLost(Request $request, Quotation $quotation, QuoteRecoveryService $recovery): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('quotes.create'), 403);
        $data = $request->validate([
            'reason' => ['required', Rule::enum(LostReason::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $recovery->recordLost($quotation, $request->user(), LostReason::from($data['reason']), $data['notes'] ?? null);

        return back()->with('status', 'Lost reason saved. The quotation status was not changed.');
    }

    public function assign(Request $request, QuoteRecovery $quoteRecovery, QuoteRecoveryService $recovery): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('tasks.manage'), 403);
        $data = $request->validate(['assigned_user_id' => ['required', 'ulid']]);
        $user = User::query()->whereHas('brands', fn ($query) => $query->where('brands.id', Context::get('brand_id')))->findOrFail($data['assigned_user_id']);
        $recovery->assign($quoteRecovery, $user);

        return back()->with('status', 'Opportunity assigned to '.$user->name.'.');
    }

    public function contact(Request $request, QuoteRecovery $quoteRecovery, QuoteRecoveryService $recovery): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('quotes.create'), 403);
        $data = $request->validate(['note' => ['required', 'string', 'max:2000']]);
        $recovery->contact($quoteRecovery, $request->user(), $data['note']);

        return back()->with('status', 'Contact recorded. No message was sent.');
    }

    public function status(Request $request, QuoteRecovery $quoteRecovery, QuoteRecoveryService $recovery): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('quotes.create'), 403);
        $data = $request->validate(['status' => ['required', Rule::enum(RecoveryStatus::class)]]);
        $recovery->updateStatus($quoteRecovery, RecoveryStatus::from($data['status']));

        return back()->with('status', 'Recovery status updated.');
    }

    public function task(Request $request, QuoteRecovery $quoteRecovery, TaskService $tasks): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('tasks.manage'), 403);
        $quotation = $quoteRecovery->quotation;
        abort_unless($quotation instanceof Quotation, 404);
        $tasks->create([
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'assigned_user_id' => $quoteRecovery->assigned_user_id ?: $request->user()->id,
            'title' => 'Quote recovery '.$quotation->reference,
            'description' => $quoteRecovery->next_action,
            'due_at' => now()->addDay(),
        ], $quotation->customer);

        return back()->with('status', 'Follow-up task created.');
    }
}

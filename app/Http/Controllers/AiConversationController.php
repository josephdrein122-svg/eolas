<?php

namespace App\Http\Controllers;

use App\Enums\AiProposedActionStatus;
use App\Http\Requests\AskEolasRequest;
use App\Models\AiConversation;
use App\Models\AiProposedAction;
use App\Models\Claim;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Quotation;
use App\Models\Task;
use App\Services\Ai\Copilot;
use App\Services\Ai\EolasAiService;
use App\Services\Ai\OperationalBrief;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AiConversationController extends Controller
{
    public function index(OperationalBrief $brief): View
    {
        $user = auth()->user();
        abort_unless($user->hasPermission('ai.use'), 403);
        $packet = $brief->forQuestion($user, 'outstanding quotations');

        return view('ai.index', [
            'conversations' => AiConversation::query()->with(['messages', 'proposedActions'])->where('user_id', $user->id)->latest()->limit(10)->get(),
            'scope' => is_array($packet['work'] ?? null) ? $packet['work'] : [],
        ]);
    }

    public function clear(): RedirectResponse
    {
        abort_unless(auth()->user()->hasPermission('ai.use'), 403);
        AiConversation::query()->where('user_id', auth()->id())->delete();

        return redirect()->route('ai.index')->with('status', 'Thread cleared. No operational action was taken.');
    }

    public function store(AskEolasRequest $request, EolasAiService $ai, Copilot $copilot): JsonResponse|RedirectResponse
    {
        if ($request->filled('quotation_id') || $request->filled('policy_id') || $request->filled('claim_id') || $request->filled('task_id')) {
            return $this->copilot($request, $copilot);
        }

        $conversation = $ai->ask(
            $request->user(),
            $request->validated('prompt'),
            $request->validated('customer_id'),
            $request->validated('assistant') ?: 'eolas',
        );
        $reply = (string) $conversation->messages()->where('role', 'assistant')->orderByDesc('id')->value('content');

        if ($request->expectsJson()) {
            return response()->json([
                'reply' => $reply,
                'conversation_id' => $conversation->id,
            ]);
        }

        return redirect()->route('ai.index')->with('conversation_id', $conversation->id)->with('status', 'No operational action was taken.');
    }

    public function confirm(AiProposedAction $action, Copilot $copilot): RedirectResponse
    {
        abort_unless(auth()->user()->hasPermission('ai.use'), 403);
        abort_unless($action->conversation?->user_id === auth()->id(), 403);
        $note = $copilot->confirm(auth()->user(), $action);

        return back()->with('status', $note);
    }

    private function copilot(AskEolasRequest $request, Copilot $copilot): JsonResponse|RedirectResponse
    {
        $quotation = $request->filled('quotation_id') ? Quotation::query()->find($request->validated('quotation_id')) : null;

        if ($request->filled('quotation_id') && ! $quotation instanceof Quotation) {
            $reply = 'That quotation is not available to you. Nothing was sent.';

            return $request->expectsJson()
                ? response()->json(['reply' => $reply, 'actions' => []], 403)
                : back()->with('status', $reply);
        }

        $result = $copilot->answer(
            $request->user(),
            $request->validated('prompt'),
            $quotation,
            $request->filled('customer_id') ? Customer::query()->find($request->validated('customer_id')) : $quotation?->customer,
            $request->filled('policy_id') ? InsurancePolicy::query()->find($request->validated('policy_id')) : null,
            $request->filled('claim_id') ? Claim::query()->find($request->validated('claim_id')) : null,
            $request->filled('task_id') ? Task::query()->find($request->validated('task_id')) : null,
        );
        $actions = [];
        DB::transaction(function () use ($request, $result, $quotation, &$actions): void {
            $conversation = AiConversation::query()->create([
                'brand_id' => Context::get('brand_id'),
                'user_id' => $request->user()->id,
                'customer_id' => $quotation?->customer_id,
                'title' => Str::limit($request->validated('prompt'), 80),
                'status' => 'open',
            ]);
            $message = $conversation->messages()->create([
                'role' => 'assistant',
                'content' => $result['reply'],
                'metadata' => ['connected' => $result['connected'], 'evidence' => $result['evidence']],
            ]);

            foreach ($result['actions'] as $action) {
                if (! in_array($action['type'], ['create_task', 'internal_note'], true)) {
                    continue;
                }

                $stored = AiProposedAction::query()->create([
                    'ai_conversation_id' => $conversation->id,
                    'ai_message_id' => $message->id,
                    'action_type' => $action['type'],
                    'payload' => $action['payload'],
                    'status' => AiProposedActionStatus::Proposed,
                ]);
                $actions[] = [
                    'label' => $action['label'],
                    'confirm_url' => route('ai.actions.confirm', $stored),
                ];
            }
        });

        if ($request->expectsJson()) {
            return response()->json([
                'reply' => $result['reply'],
                'actions' => $actions,
                'evidence' => $result['evidence'],
            ]);
        }

        return redirect()->route('ai.index')->with('status', 'Copilot answered from the stored record. Nothing was changed until you confirm an action.');
    }
}

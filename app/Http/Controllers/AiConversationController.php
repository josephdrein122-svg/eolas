<?php

namespace App\Http\Controllers;

use App\Http\Requests\AskEolasRequest;
use App\Models\AiConversation;
use App\Services\Ai\EolasAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class AiConversationController extends Controller
{
    public function index(): View
    {
        abort_unless(auth()->user()->hasPermission('ai.use'), 403);

        return view('ai.index', [
            'conversations' => AiConversation::query()->with(['messages', 'proposedActions'])->where('user_id', auth()->id())->latest()->limit(10)->get(),
        ]);
    }

    public function store(AskEolasRequest $request, EolasAiService $ai): JsonResponse|RedirectResponse
    {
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
}

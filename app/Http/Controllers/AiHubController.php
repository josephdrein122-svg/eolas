<?php

namespace App\Http\Controllers;

use App\Models\AiAuditEvent;
use App\Models\AiCoachFeedback;
use App\Models\AssistantKnowledge;
use App\Models\Brand;
use App\Models\BrandAssistant;
use App\Models\MailboxMessage;
use App\Services\Ai\AssistantDirectory;
use App\Services\Underwriting\InsurerResponseExtractor;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AiHubController extends Controller
{
    public function index(AssistantDirectory $assistants): View
    {
        abort_unless(auth()->user()->hasPermission('intelligence.view') || auth()->user()->hasPermission('settings.view'), 403);
        $brand = $this->brand();

        return view('ai.hub', [
            'assistants' => $assistants->forBrand($brand),
            'knowledge' => AssistantKnowledge::query()->latest()->paginate(PageSize::from(request()))->withQueryString(),
            'usage' => AiAuditEvent::query()->where('brand_id', $brand->id)->count(),
            'feedback' => AiCoachFeedback::query()->count(),
            'canManage' => auth()->user()->hasPermission('settings.manage'),
            'canReread' => auth()->user()->hasPermission('integrations.manage'),
            'replyExamples' => AssistantKnowledge::query()->where('assistant_key', 'insurer_response')->latest()->limit(8)->get(),
            'replyMessages' => MailboxMessage::query()
                ->whereIn('match_status', ['linked', 'manual'])
                ->whereNotNull('quotation_id')
                ->with(['quotation', 'responseExtraction', 'underwriterSubmission.organisation'])
                ->latest('received_at')
                ->limit(8)
                ->get(),
        ]);
    }

    public function storeReplyExample(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:4000'],
        ]);

        if (InsurerResponseExtractor::containsPersonalData($validated['title']."\n".$validated['body'])) {
            return back()->withErrors([
                'body' => 'Remove email addresses, telephone numbers, postcodes and quotation references before saving an example.',
            ])->withInput();
        }

        AssistantKnowledge::query()->create([
            'brand_id' => $this->brand()->id,
            'assistant_key' => 'insurer_response',
            'title' => $validated['title'],
            'body' => $validated['body'],
            'source' => 'Insurer reply example',
            'status' => 'draft',
            'created_by' => $request->user()->id,
        ]);

        return back()->with('status', 'The example was saved as a draft. Approve it before the next insurer reply reading uses it. No model was trained.');
    }

    public function update(Request $request, string $key, AssistantDirectory $assistants): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);
        $catalogue = collect($assistants->catalogue())->firstWhere('key', $key);
        abort_unless(is_array($catalogue), 404);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['required', 'string', 'max:300'],
            'instructions' => ['required', 'string', 'max:4000'],
            'enabled' => ['sometimes', 'boolean'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', 'max:80'],
            'sources' => ['required', 'array', 'min:1'],
            'sources.*' => ['string', 'max:80'],
            'status' => ['required', Rule::in(['draft', 'published', 'withdrawn'])],
        ]);

        $brand = $this->brand();
        $existing = BrandAssistant::query()->where('brand_id', $brand->id)->where('key', $key)->first();
        $history = $existing->history ?? [];

        if ($existing) {
            $history[] = [
                'version' => $existing->version,
                'name' => $existing->name,
                'instructions' => $existing->instructions,
                'enabled' => $existing->enabled,
                'status' => $existing->status,
                'saved_at' => now()->toDateTimeString(),
            ];
        }

        BrandAssistant::query()->updateOrCreate(
            ['brand_id' => $brand->id, 'key' => $key],
            [
                'name' => $validated['name'],
                'description' => $validated['description'],
                'instructions' => $validated['instructions'],
                'roles' => $validated['roles'],
                'sources' => $validated['sources'],
                'enabled' => $request->boolean('enabled') && $validated['status'] !== 'withdrawn',
                'status' => $validated['status'],
                'version' => ($existing->version ?? 0) + 1,
                'history' => $history,
                'updated_by' => $request->user()->id,
            ],
        );
        $assistants->forget($brand);

        return back()->with('status', $validated['name'].' was saved for this broker. No model was contacted.');
    }

    public function test(Request $request, string $key, AssistantDirectory $assistants): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);
        $prompt = $request->validate(['prompt' => ['required', 'string', 'max:500']])['prompt'];
        $assistant = collect($assistants->forBrand($this->brand()))->firstWhere('key', $key);
        abort_unless(is_array($assistant), 404);

        $guidance = collect($assistants->publishedGuidance($key, $prompt))
            ->map(fn (AssistantKnowledge $article): string => $article->title)
            ->implode(', ');

        $reply = $assistant['implemented']
            ? $assistant['name'].' would use its saved instructions. '.($guidance !== '' ? 'Approved guidance: '.$guidance.'.' : 'No approved guidance matched this question.')
            : $assistant['name'].' is not available yet. Nothing was sent.';

        return back()->with('status', $reply);
    }

    public function storeKnowledge(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:8000'],
            'assistant_key' => ['nullable', 'string', 'max:40'],
            'product_code' => ['nullable', 'string', 'max:40'],
            'source' => ['nullable', 'string', 'max:160'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date'],
        ]);

        AssistantKnowledge::query()->create([
            ...$validated,
            'brand_id' => $this->brand()->id,
            'status' => 'draft',
            'created_by' => $request->user()->id,
        ]);

        return back()->with('status', 'Guidance was saved as a draft. It is not used until it is approved.');
    }

    public function approveKnowledge(Request $request, AssistantKnowledge $knowledge): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);
        abort_unless($knowledge->brand_id === $this->brand()->id, 404);
        $knowledge->update([
            'status' => 'published',
            'version' => $knowledge->version + 1,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        return back()->with('status', 'Guidance was approved for this broker.');
    }

    public function withdrawKnowledge(Request $request, AssistantKnowledge $knowledge): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);
        abort_unless($knowledge->brand_id === $this->brand()->id, 404);
        $knowledge->update(['status' => 'withdrawn']);

        return back()->with('status', 'Guidance was withdrawn. It will not be used.');
    }

    private function brand(): Brand
    {
        $brandId = Context::get('brand_id');
        abort_unless(is_string($brandId) && $brandId !== '', 404);

        return Brand::query()->findOrFail($brandId);
    }
}

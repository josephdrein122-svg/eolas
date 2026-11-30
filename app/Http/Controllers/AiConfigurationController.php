<?php

namespace App\Http\Controllers;

use App\Models\AiAuditEvent;
use App\Models\Brand;
use App\Models\BrandSetting;
use App\Models\Quotation;
use App\Services\Ai\AiChatClient;
use App\Services\Ai\AiConnectionProbe;
use App\Services\Ai\AiTransmissionPolicy;
use App\Services\Ai\Copilot;
use App\Services\Ai\OperationalBrief;
use App\Services\Ai\QuotationCoachingPacket;
use App\Services\Underwriting\InsurerResponseExtractor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AiConfigurationController extends Controller
{
    public function index(AiTransmissionPolicy $transmission, AiChatClient $client): View
    {
        abort_unless(auth()->user()->hasPermission('settings.view'), 403);
        $brandId = Context::get('brand_id');

        return view('settings.ai', [
            'transmission' => $transmission,
            'brand' => is_string($brandId) ? Brand::query()->find($brandId) : null,
            'packets' => [
                'real_quotation_coaching' => QuotationCoachingPacket::fields(),
                'operational_brief' => OperationalBrief::fields(),
                'insurer_response_extraction' => InsurerResponseExtractor::FIELDS,
                'copilot_quotation_assistance' => Copilot::fields(),
            ],
            'excluded' => AiTransmissionPolicy::EXCLUDED,
            'fictional' => Quotation::query()
                ->whereHas('versions', fn ($query) => $query->where('proposal_data->sample_record', true))
                ->orderBy('reference')
                ->limit(5)
                ->get(['id', 'reference']),
            'events' => AiAuditEvent::query()->whereIn('event', ['connection_test', 'model_request'])->latest('occurred_at')->limit(8)->get(),
            'canTest' => auth()->user()->hasPermission('settings.manage'),
            'usageCost' => $client->monthCost(),
            'usageTokens' => $client->monthTokens(),
        ]);
    }

    public function emergency(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);
        $brandId = Context::get('brand_id');
        abort_unless(is_string($brandId) && $brandId !== '', 403);

        $stopped = $request->boolean('stopped');

        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $brandId, 'key' => 'ai_emergency_stop'],
            ['value' => ['stopped' => $stopped]],
        );

        return redirect()
            ->route('settings.ai')
            ->with('status', $stopped ? 'The emergency stop is on. No request will be sent for this broker.' : 'The emergency stop is off for this broker.');
    }

    public function category(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);
        $brandId = Context::get('brand_id');
        abort_unless(is_string($brandId) && $brandId !== '', 403);

        $validated = $request->validate([
            'category' => ['required', 'string', Rule::in(array_keys(AiTransmissionPolicy::PREPARED))],
            'approved' => ['required', 'boolean'],
        ]);
        $approved = (bool) $validated['approved'];
        $current = BrandSetting::query()->where('brand_id', $brandId)->where('key', 'ai_category_approvals')->first();
        $value = is_array($current?->value) ? $current->value : [];
        $value[$validated['category']] = $approved;

        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $brandId, 'key' => 'ai_category_approvals'],
            ['value' => $value],
        );

        AiAuditEvent::query()->create([
            'brand_id' => $brandId,
            'user_id' => $request->user()->id,
            'event' => 'category_approval',
            'outcome' => $approved ? 'approved' : 'withdrawn',
            'metadata' => [
                'category' => $validated['category'],
                'personal_data' => false,
            ],
            'occurred_at' => now(),
        ]);

        $label = match ($validated['category']) {
            'real_quotation_coaching' => 'Real quotation coaching',
            'insurer_response_extraction' => 'Insurer response extraction',
            'copilot_quotation_assistance' => 'Quotation assistance',
            default => 'Operational briefings',
        };

        return redirect()
            ->route('settings.ai')
            ->with('status', $approved ? $label.' is approved for this broker. Only the de-identified packet is sent.' : $label.' is not approved for this broker. Nothing in that category is sent.');
    }

    public function test(Request $request, AiConnectionProbe $probe): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('settings.manage'), 403);

        $result = $probe->run($request->user());

        return redirect()
            ->route('settings.ai')
            ->with('status', $result['message']);
    }
}

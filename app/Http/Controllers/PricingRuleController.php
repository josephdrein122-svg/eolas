<?php

namespace App\Http\Controllers;

use App\Http\Requests\Pricing\StorePricingRuleRequest;
use App\Models\Brand;
use App\Models\InsurerQuoteOption;
use App\Models\PricingRule;
use App\Models\Quotation;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Services\Pricing\PricingAdjustmentDesk;
use App\Services\Pricing\PricingRuleEvaluator;
use App\Services\Pricing\PricingRuleWriter;
use App\Services\Pricing\QuotationFacts;
use App\Services\Quotes\OfferedMotorQuote;
use App\Services\Sales\SalesAuthorityResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PricingRuleController extends Controller
{
    public function store(StorePricingRuleRequest $request, PricingRuleWriter $writer): RedirectResponse
    {
        $writer->save(null, $request->validated(), $request->user(), $this->brand($request));

        return redirect()
            ->route('pricing.index', ['section' => $this->section($request)])
            ->with('status', 'Pricing rule saved. A draft does not change a customer price.');
    }

    public function update(StorePricingRuleRequest $request, PricingRule $rule, PricingRuleWriter $writer): RedirectResponse
    {
        $writer->save($rule, $request->validated(), $request->user(), $this->brand($request));

        return redirect()
            ->route('pricing.index', ['section' => $this->section($request)])
            ->with('status', 'Pricing rule updated. The insurer premium was not changed.');
    }

    public function duplicate(Request $request, PricingRule $rule, PricingRuleWriter $writer): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('products.configure') ?? false, 403);
        $copy = $writer->duplicate($rule, $request->user());

        return redirect()
            ->route('pricing.index', ['section' => $this->section($request)])
            ->with('status', $copy->name.' was saved as a draft. Nothing was applied to a quotation.');
    }

    public function status(Request $request, PricingRule $rule, PricingRuleWriter $writer, SalesAuthorityResolver $authority): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('products.configure') ?? false, 403);
        $status = $request->validate(['status' => ['required', 'in:draft,active,paused']])['status'];

        if ($status === 'active') {
            abort_unless($authority->canActivateRules($request->user(), (string) $rule->brand_id), 403);
        }

        $writer->changeStatus($rule, $status, $request->user());

        return redirect()
            ->route('pricing.index', ['section' => $this->section($request)])
            ->with('status', $rule->name.' is now '.$status.'. Stored insurer premiums were not changed.');
    }

    public function test(Request $request, PricingRuleEvaluator $evaluator, QuotedCustomerPrice $prices): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('products.configure') ?? false, 403);
        $validated = $request->validate([
            'quotation_id' => ['required', 'string'],
            'rule_id' => ['nullable', 'string'],
        ]);
        $quotation = Quotation::query()->with('latestVersion.options')->findOrFail($validated['quotation_id']);
        $rules = PricingRule::query()
            ->when(filled($validated['rule_id'] ?? null), fn ($query) => $query->whereKey($validated['rule_id']))
            ->get();
        $rows = [];

        foreach ($quotation->latestVersion?->options ?? [] as $option) {
            if (! $option instanceof InsurerQuoteOption || ! OfferedMotorQuote::allows($option)) {
                continue;
            }

            $current = $prices->explain($option);

            foreach ($rules as $rule) {
                $rows[] = $evaluator->measure($rule, $option, (string) $current['customer_total']);
            }
        }

        return redirect()
            ->route('pricing.index', ['section' => 'rules'])
            ->with('status', 'Rule test finished. The quotation was not changed and no insurer was contacted.')
            ->with('rule_test', [
                'reference' => $quotation->reference,
                'facts' => QuotationFacts::from($quotation)->listed(),
                'rows' => $rows,
            ]);
    }

    private function section(Request $request): string
    {
        $desk = (string) $request->input('desk');

        return PricingAdjustmentDesk::find($desk) !== null ? $desk : 'rules';
    }

    private function brand(Request $request): Brand
    {
        $brand = $request->user()?->currentBrand;

        abort_unless($brand instanceof Brand, 404);

        return $brand;
    }
}

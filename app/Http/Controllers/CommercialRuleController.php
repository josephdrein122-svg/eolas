<?php

namespace App\Http\Controllers;

use App\Models\CommercialRule;
use App\Models\Product;
use App\Services\Commercial\BrandProduct;
use App\Services\Commercial\CommercialRuleWorkflow;
use App\Services\Commercial\RuleContext;
use App\Services\Commercial\RuleResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

class CommercialRuleController extends Controller
{
    public function store(Request $request, Product $product, BrandProduct $products, CommercialRuleWorkflow $workflow): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('commercial_rules.draft'), 403);
        $product = $products->find($product->id);
        $rule = $workflow->draft($request->user(), $product, $request->all());

        return redirect()
            ->route('product-control.show', ['product' => $product, 'tab' => $workflow->tab($rule)])
            ->with('status', 'Rule saved as a draft. It has not changed an insurer premium.');
    }

    public function validateRule(CommercialRule $rule, CommercialRuleWorkflow $workflow): RedirectResponse
    {
        abort_unless(auth()->user()?->hasPermission('commercial_rules.validate'), 403);
        $workflow->validate($rule);

        return back()->with('status', 'Rule validated. No overlapping published rule blocks it.');
    }

    public function submit(CommercialRule $rule, CommercialRuleWorkflow $workflow): RedirectResponse
    {
        abort_unless(auth()->user()?->hasPermission('commercial_rules.draft'), 403);
        $workflow->submit($rule);

        return back()->with('status', 'Rule submitted for approval.');
    }

    public function approve(Request $request, CommercialRule $rule, CommercialRuleWorkflow $workflow): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('commercial_rules.approve'), 403);
        $workflow->approve($rule, $request->user());

        return back()->with('status', 'Rule approved. It is not published yet.');
    }

    public function compliance(Request $request, CommercialRule $rule, CommercialRuleWorkflow $workflow): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('commercial_rules.compliance'), 403);
        $workflow->compliance($rule, $request->user());

        return back()->with('status', 'Compliance approval recorded.');
    }

    public function publish(Request $request, CommercialRule $rule, CommercialRuleWorkflow $workflow): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('commercial_rules.publish'), 403);
        $workflow->publish($rule, $request->user());

        return back()->with('status', 'Rule published for local resolution. NVT, Open GI and issued policies were not changed.');
    }

    public function simulate(Request $request, Product $product, BrandProduct $products, RuleResolver $resolver): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('commercial_rules.view') || $request->user()?->hasPermission('manager.command_center.view'), 403);
        $product = $products->find($product->id);
        $validated = $request->validate([
            'postcode' => ['nullable', 'string', 'max:12'],
            'vehicle_age' => ['nullable', 'integer', 'min:0', 'max:80'],
            'vehicle_value' => ['nullable', 'numeric', 'min:0'],
            'referral_amount' => ['nullable', 'numeric', 'min:0'],
            'sample_amount' => ['nullable', 'numeric', 'min:0'],
            'insurer_id' => ['nullable', 'exists:insurers,id'],
            'scheme_id' => ['nullable', 'exists:schemes,id'],
            'channel' => ['nullable', 'in:direct,telephone,aggregator,broker'],
            'transaction_type' => ['nullable', 'in:new_business,renewal,mta'],
            'risk_category' => ['nullable', 'in:standard,fleet,high_value,young_driver'],
        ]);

        $resolved = $resolver->resolve(new RuleContext(
            brandId: (string) Context::get('brand_id'),
            productId: $product->id,
            insurerId: $validated['insurer_id'] ?? null,
            schemeId: $validated['scheme_id'] ?? null,
            channel: $validated['channel'] ?? null,
            transactionType: $validated['transaction_type'] ?? null,
            riskCategory: $validated['risk_category'] ?? null,
            postcode: $validated['postcode'] ?? null,
            vehicleAge: isset($validated['vehicle_age']) ? (int) $validated['vehicle_age'] : null,
            vehicleValue: isset($validated['vehicle_value']) ? (float) $validated['vehicle_value'] : null,
            referralAmount: isset($validated['referral_amount']) ? (float) $validated['referral_amount'] : null,
            sampleAmount: number_format((float) ($validated['sample_amount'] ?? 0), 2, '.', ''),
        ));

        return redirect()
            ->route('product-control.show', ['product' => $product, 'tab' => 'simulation'])
            ->with('simulation', $resolved);
    }
}

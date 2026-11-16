<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\BrandSetting;
use App\Support\PaymentTerms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function index(): View
    {
        abort_unless(auth()->user()->hasPermission('settings.view'), 403);
        $brandId = Context::get('brand_id');
        $brand = is_string($brandId) ? Brand::query()->with('settings')->find($brandId) : null;
        $prefix = strtoupper((string) ($brand?->settings->firstWhere('key', 'quotation_reference_prefix')?->value['prefix'] ?? $brand?->code ?? ''));

        return view('settings.index', [
            'terms' => PaymentTerms::forBrand(is_string($brandId) ? $brandId : null),
            'canManageTerms' => PaymentTerms::canManage(auth()->user()),
            'quotationPrefix' => $prefix,
            'canManagePrefix' => auth()->user()->hasPermission('settings.manage'),
        ]);
    }

    public function updateQuotationPrefix(Request $request): RedirectResponse
    {
        abort_unless(auth()->user()->hasPermission('settings.manage'), 403);
        $brandId = Context::get('brand_id');
        abort_unless(is_string($brandId) && $brandId !== '', 403);

        $validated = $request->validate([
            'prefix' => ['required', 'regex:/^[A-Za-z0-9]{2,6}$/'],
        ]);

        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $brandId, 'key' => 'quotation_reference_prefix'],
            ['value' => ['prefix' => strtoupper($validated['prefix'])]],
        );

        return redirect()->route('settings.index')->with('status', 'Future quotation references will use this prefix. Existing references are unchanged.');
    }

    public function updatePaymentTerms(Request $request): RedirectResponse
    {
        abort_unless(PaymentTerms::canManage(auth()->user()), 403);
        $brandId = Context::get('brand_id');
        abort_unless(is_string($brandId) && $brandId !== '', 403);

        $validated = $request->validate([
            'deposit_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'instalment_count' => ['required', 'integer', 'min:1', 'max:12'],
            'fee_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'extra_fee' => ['required', 'numeric', 'min:0', 'max:1000'],
            'sales_script' => ['required', 'string', 'max:5000'],
            'direct_debit_script' => ['required', 'string', 'max:5000'],
        ]);

        PaymentTerms::store($brandId, [
            'deposit_percent' => (int) $validated['deposit_percent'],
            'instalment_count' => (int) $validated['instalment_count'],
            'fee_percent' => (string) $validated['fee_percent'],
            'extra_fee' => (string) $validated['extra_fee'],
            'sales_script' => $validated['sales_script'],
            'direct_debit_script' => $validated['direct_debit_script'],
        ]);

        return redirect()->route('settings.index')->with('status', 'Payment terms saved for this brand.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreInsurancePolicyRequest;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Insurer;
use App\Models\Product;
use App\Models\Quotation;
use App\Services\Insurance\InsurancePolicyService;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class InsurancePolicyController extends Controller
{
    public function index(): View
    {
        $this->authorize('viewAny', InsurancePolicy::class);

        return view('policies.index', [
            'policies' => InsurancePolicy::query()->with(['customer', 'product', 'insurer'])->latest()->paginate(PageSize::from(request()))->withQueryString(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', InsurancePolicy::class);
        $quotation = request('quotation') ? Quotation::query()->find(request('quotation')) : null;

        return view('policies.create', [
            'quotation' => $quotation,
            'customers' => Customer::query()->orderBy('display_name')->limit(200)->get(),
            'products' => Product::query()
                ->whereHas('brands', fn ($query) => $query->where('brands.id', Context::get('brand_id'))->where('brand_product.is_active', true))
                ->orderBy('name')
                ->get(),
            'insurers' => Insurer::query()->with('schemes')->orderBy('name')->get(),
        ]);
    }

    public function store(StoreInsurancePolicyRequest $request, InsurancePolicyService $policies): RedirectResponse
    {
        $quotation = $request->filled('quotation_id')
            ? Quotation::query()->findOrFail($request->validated('quotation_id'))
            : null;

        $policy = $policies->create($request->validated(), $quotation);

        return redirect()->route('policies.show', $policy)->with('status', 'Demonstration policy created. No insurer transaction was sent.');
    }

    public function show(InsurancePolicy $insurancePolicy): View
    {
        $this->authorize('view', $insurancePolicy);
        $insurancePolicy->load(['customer.brand', 'product', 'insurer', 'scheme', 'versions', 'transactions', 'renewals', 'quotation', 'externalReferences']);
        $activities = Activity::query()
            ->where('subject_type', $insurancePolicy::class)
            ->where('subject_id', $insurancePolicy->id)
            ->latest('occurred_at')
            ->limit(12)
            ->get();

        return view('policies.show', [
            'policy' => $insurancePolicy,
            'activities' => $activities,
        ]);
    }
}

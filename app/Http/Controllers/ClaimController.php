<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreClaimRequest;
use App\Models\Brand;
use App\Models\Claim;
use App\Models\Customer;
use App\Services\ReferenceGenerator;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class ClaimController extends Controller
{
    public function index(): View
    {
        $this->authorize('viewAny', Claim::class);

        return view('claims.index', [
            'claims' => Claim::query()->with(['customer', 'policy'])->latest()->paginate(PageSize::from(request()))->withQueryString(),
            'customers' => Customer::query()->orderBy('display_name')->limit(200)->get(),
        ]);
    }

    public function store(StoreClaimRequest $request, ReferenceGenerator $references): RedirectResponse
    {
        $brand = Brand::query()->find(Context::get('brand_id'));
        abort_unless($brand, 403);

        Claim::query()->create([
            'brand_id' => Context::get('brand_id'),
            'customer_id' => $request->validated('customer_id'),
            'policy_id' => $request->validated('policy_id'),
            'reference' => $references->next($brand, 'claim', 'CLM'),
            'type' => $request->validated('type'),
            'status' => 'open',
            'summary' => $request->validated('summary'),
            'opened_on' => now()->toDateString(),
        ]);

        return back()->with('status', 'Record added to the register.');
    }
}

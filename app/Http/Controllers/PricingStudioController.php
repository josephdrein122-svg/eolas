<?php

namespace App\Http\Controllers;

use App\Http\Requests\Pricing\UpdateBrokerSchemeRequest;
use App\Models\Brand;
use App\Models\BrokerLossPolicy;
use App\Models\BrokerReferral;
use App\Models\BrokerSchemeAudit;
use App\Models\PricingRule;
use App\Models\ProviderScheme;
use App\Models\ProviderSchemeSync;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\SalesAuthority;
use App\Models\Team;
use App\Models\User;
use App\Services\Pricing\PricingAdjustmentDesk;
use App\Services\Pricing\PricingPlaces;
use App\Services\Pricing\SchemeCatalogue;
use App\Services\Sales\FeeFunding;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class PricingStudioController extends Controller
{
    public function index(Request $request, SchemeCatalogue $catalogue, FeeFunding $funding): View
    {
        abort_unless($request->user()?->hasPermission('pricing.view') ?? false, 403);

        $brand = $this->brand($request);
        $requested = (string) $request->query('section');
        $desk = PricingAdjustmentDesk::find($requested);
        $section = $desk !== null ? $requested : match ($requested) {
            'rules' => 'rules',
            'sales' => 'sales',
            'referrals' => 'referrals',
            default => 'catalogue',
        };
        $showsRules = $section === 'rules' || $desk !== null;
        $cataloguePage = $section === 'catalogue';
        $schemes = $cataloguePage
            ? ProviderScheme::query()
                ->with('control')
                ->when(filled($request->query('provider')), fn ($query) => $query->where('provider', $request->query('provider')))
                ->when(filled($request->query('product')), fn ($query) => $query->where('product_code', $request->query('product')))
                ->when(filled($request->query('q')), function ($query) use ($request): void {
                    $term = '%'.str_replace(['%', '_'], '', (string) $request->query('q')).'%';
                    $query->where(function ($inner) use ($term): void {
                        $inner->where('insurer_name', 'like', $term)
                            ->orWhere('scheme_code', 'like', $term)
                            ->orWhere('scheme_name', 'like', $term);
                    });
                })
                ->orderBy('insurer_name')
                ->orderBy('scheme_code')
                ->paginate(PageSize::from($request))
                ->withQueryString()
            : new LengthAwarePaginator([], 0, PageSize::from($request));

        return view('pricing.index', [
            'sources' => $cataloguePage ? $catalogue->sources($brand) : ['nvt' => ['note' => ''], 'open_gi' => ['note' => ''], 'direct' => ['note' => '']],
            'schemes' => $schemes,
            'products' => $cataloguePage ? ProviderScheme::query()->distinct()->orderBy('product_code')->pluck('product_code') : collect(),
            'counts' => $cataloguePage ? [
                'schemes' => ProviderScheme::query()->count(),
                'active' => ProviderScheme::query()->where('discovery_status', '!=', 'inactive')->whereHas('control', fn ($query) => $query->where('active', true))->count(),
                'adjustments' => ProviderScheme::query()->whereHas('control', fn ($query) => $query->where('adjustment_direction', '!=', 'none'))->count(),
            ] : ['schemes' => 0, 'active' => 0, 'adjustments' => 0],
            'sync' => $cataloguePage ? ProviderSchemeSync::query()->latest()->first() : null,
            'audits' => $cataloguePage
                ? BrokerSchemeAudit::query()->with(['user', 'scheme'])->latest()->paginate(PageSize::from($request), ['*'], 'history')->withQueryString()
                : new LengthAwarePaginator([], 0, PageSize::from($request), 1, ['pageName' => 'history']),
            'canManage' => $request->user()?->hasPermission('products.configure') ?? false,
            'section' => $section,
            'rules' => $section === 'rules'
                ? PricingRule::query()->with(['scheme', 'audits.user'])->latest()->get()
                : collect(),
            'ruleSchemes' => $showsRules
                ? ProviderScheme::query()->orderBy('insurer_name')->orderBy('scheme_code')->get()
                : collect(),
            'ruleQuotations' => $section === 'rules'
                ? Quotation::query()->latest('updated_at')->limit(40)->get(['id', 'reference', 'product_id', 'updated_at'])
                : collect(),
            'desk' => $desk,
            'deskKey' => $desk !== null ? $section : null,
            'adjustmentRules' => $desk !== null
                ? PricingRule::query()->with('scheme')->latest()->get()->filter(
                    fn (PricingRule $rule): bool => PricingAdjustmentDesk::onDesk($rule, $section),
                )->values()
                : collect(),
            'places' => PricingPlaces::names(),
            'adjustmentFields' => PricingAdjustmentDesk::fields(),
            'adjustmentOperators' => PricingAdjustmentDesk::operators(),
            'authorities' => $section === 'sales'
                ? SalesAuthority::query()->with(['user', 'role', 'team'])->orderBy('scope')->get()
                : collect(),
            'authorityRoles' => $section === 'sales' ? Role::query()->orderBy('name')->get() : collect(),
            'authorityTeams' => $section === 'sales' ? Team::query()->where('brand_id', $brand->id)->orderBy('name')->get() : collect(),
            'authorityUsers' => $section === 'sales'
                ? User::query()->whereHas('brands', fn ($query) => $query->where('brands.id', $brand->id))->orderBy('name')->get(['id', 'name'])
                : collect(),
            'lossPolicy' => $section === 'sales' ? BrokerLossPolicy::settings((string) $brand->id) : null,
            'lossReport' => $section === 'sales' ? $funding->report((string) $brand->id) : null,
            'referrals' => $section === 'referrals'
                ? BrokerReferral::query()->with(['quotation', 'assignee', 'rule', 'events.user'])->latest()->limit(50)->get()
                : collect(),
            'activeAdjustments' => $cataloguePage
                ? ProviderScheme::query()
                    ->with('control')
                    ->whereHas('control', function ($query): void {
                        $query->where('adjustment_status', 'active')
                            ->where('adjustment_direction', '!=', 'none');
                    })
                    ->orderBy('insurer_name')
                    ->orderBy('scheme_code')
                    ->get()
                    ->each(function (ProviderScheme $scheme): void {
                        $scheme->control?->setRelation('scheme', $scheme);
                    })
                    ->filter(fn (ProviderScheme $scheme): bool => $scheme->control?->displayStatus() === 'Active')
                    ->values()
                : collect(),
            'activeRules' => $cataloguePage
                ? PricingRule::query()->with('scheme')->where('status', 'active')->orderBy('priority')->orderBy('name')->get()
                : collect(),
        ]);
    }

    public function sync(Request $request, SchemeCatalogue $catalogue): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('products.configure') ?? false, 403);

        $result = $catalogue->sync($this->brand($request), $request->user());

        return redirect()
            ->route('pricing.index', ['section' => 'schemes'])
            ->with('status', 'Scheme sync finished. '.$result['new'].' new, '.$result['changed'].' changed, '.$result['unchanged'].' unchanged. No provider was contacted and no premium was changed.');
    }

    public function form(ProviderScheme $scheme): View
    {
        abort_unless(auth()->user()?->hasPermission('products.configure') ?? false, 403);
        $scheme->loadMissing('control');
        abort_unless($scheme->control !== null, 404);

        return view('pricing.scheme-form', [
            'scheme' => $scheme,
            'control' => $scheme->control,
        ]);
    }

    public function update(UpdateBrokerSchemeRequest $request, ProviderScheme $scheme, SchemeCatalogue $catalogue): RedirectResponse
    {
        $catalogue->update($scheme, $request->validated(), $request->user());

        return redirect()
            ->route('pricing.index', ['section' => 'schemes'])
            ->with('status', 'Scheme control saved. The insurer premium and stored customer totals were not changed.');
    }

    private function brand(Request $request): Brand
    {
        $brand = $request->user()?->currentBrand;

        abort_unless($brand instanceof Brand, 404);

        return $brand;
    }
}

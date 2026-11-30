<?php

namespace App\Http\Controllers;

use App\Enums\AgreementCategory;
use App\Enums\InstructionCategory;
use App\Enums\RuleStatus;
use App\Integrations\HostedQuotes\HostedQuotesRatingAdapter;
use App\Models\Brand;
use App\Models\CommercialRule;
use App\Models\ConfigurationAudit;
use App\Models\InsurerAgreement;
use App\Models\InsurerAvailability;
use App\Models\InsurerInstruction;
use App\Models\Product;
use App\Models\Scheme;
use App\Models\User;
use App\Services\Commercial\ArrangementPriority;
use App\Services\Commercial\BrandProduct;
use App\Services\Commercial\BrandProductChannels;
use App\Services\Commercial\ConfigurationAuditRecorder;
use App\Services\Home\HomeMappingReadiness;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\View\View;

class ProductControlController extends Controller
{
    public function index(): View
    {
        $this->authorizeControl();

        return view('product-control.index', [
            'products' => Product::query()
                ->withCount('schemes')
                ->where('status', 'active')
                ->whereHas('brands', fn ($query) => $query->where('brands.id', Context::get('brand_id'))->where('brand_product.is_active', true))
                ->brokerCatalogue()
                ->get(),
        ]);
    }

    public function show(Request $request, Product $product, BrandProduct $products, ArrangementPriority $priority, BrandProductChannels $channels, HomeMappingReadiness $homeMapping, HostedQuotesRatingAdapter $hostedQuotes): View
    {
        $this->authorizeControl();
        $product = $products->find($product->id);
        $tab = $request->string('tab')->toString();
        $tabs = ['overview', 'insurers', 'schemes', 'terms', 'pricing', 'eligibility', 'postcodes', 'simulation', 'journey', 'referrals', 'renewals', 'performance', 'history'];

        if (! in_array($tab, $tabs, true)) {
            $tab = 'overview';
        }

        $schemes = $product->schemes()->with('insurer')->orderBy('name')->get();
        $availabilities = InsurerAvailability::query()
            ->with(['insurer', 'scheme', 'author'])
            ->where('product_id', $product->id)
            ->latest()
            ->get();
        $current = $availabilities->unique(fn (InsurerAvailability $row): string => $row->insurer_id.'|'.($row->scheme_id ?? ''));
        $agreements = InsurerAgreement::query()
            ->with(['insurer', 'scheme', 'author'])
            ->where('product_id', $product->id)
            ->get()
            ->sort(fn ($left, $right): int => $priority->compare($left, $right))
            ->values();

        $brandId = Context::get('brand_id');
        $brand = is_string($brandId) ? Brand::query()->find($brandId) : null;

        return view('product-control.show', [
            'product' => $product,
            'channels' => $brand instanceof Brand ? $channels->present($brand, $product) : null,
            'publishedRules' => $brand instanceof Brand
                ? CommercialRule::query()->where('brand_id', $brand->id)->where('product_id', $product->id)->where('status', RuleStatus::Published)->orderBy('name')->get()
                : collect(),
            'mappingReport' => $product->code === 'home' ? $homeMapping->rows() : [],
            'privateCarGaps' => $product->code === 'private_car' && $brand instanceof Brand ? $hostedQuotes->motor($brand)['blockers'] : [],
            'tab' => $tab,
            'tabs' => [
                'overview' => 'Overview',
                'insurers' => 'Insurers',
                'schemes' => 'Schemes',
                'terms' => 'Special terms',
                'simulation' => 'Simulation',
                'pricing' => 'Pricing & fees',
                'eligibility' => 'Eligibility',
                'postcodes' => 'Postcode rules',
                'journey' => 'Quote journey',
                'referrals' => 'Referrals',
                'renewals' => 'Renewals',
                'performance' => 'Performance',
                'history' => 'History',
            ],
            'schemes' => $schemes,
            'availabilities' => $current,
            'history' => $availabilities,
            'agreements' => $agreements,
            'instructions' => InsurerInstruction::query()->with(['insurer', 'scheme'])->where('product_id', $product->id)->latest()->get(),
            'audits' => ConfigurationAudit::query()->with('user')->where('product_id', $product->id)->latest()->limit(30)->get(),
            'categories' => AgreementCategory::cases(),
            'instructionCategories' => InstructionCategory::cases(),
            'rules' => CommercialRule::query()->with(['insurer', 'scheme', 'author'])->where(function ($query) use ($product): void {
                $query->where('product_id', $product->id)->orWhereNull('product_id');
            })->latest()->get(),
        ]);
    }

    public function storeAvailability(Request $request, Product $product, BrandProduct $products, ConfigurationAuditRecorder $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('insurers.toggle'), 403);
        $product = $products->find($product->id);
        $validated = $request->validate([
            'insurer_id' => ['required', 'exists:insurers,id'],
            'scheme_id' => ['nullable', 'exists:schemes,id'],
            'new_business_enabled' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'max:500'],
            'confirmed' => ['required_if:new_business_enabled,0', 'accepted'],
        ]);

        if (! empty($validated['scheme_id'])) {
            abort_unless(Scheme::query()
                ->whereKey($validated['scheme_id'])
                ->where('product_id', $product->id)
                ->where('insurer_id', $validated['insurer_id'])
                ->exists(), 422);
        }

        $availability = InsurerAvailability::query()->create([
            'brand_id' => Context::get('brand_id'),
            'product_id' => $product->id,
            'insurer_id' => $validated['insurer_id'],
            'scheme_id' => $validated['scheme_id'] ?? null,
            'new_business_enabled' => $request->boolean('new_business_enabled'),
            'servicing_retained' => true,
            'reason' => $validated['reason'],
            'effective_from' => now()->toDateString(),
            'created_by' => $request->user()->id,
        ]);
        $audit->record($availability, 'insurer.availability', null, [
            'new_business_enabled' => $availability->new_business_enabled,
            'reason' => $availability->reason,
            'nvt' => 'not_changed',
            'policies' => 'unchanged',
        ], $availability->reason, $product->id);

        return redirect()
            ->route('product-control.show', ['product' => $product, 'tab' => 'insurers'])
            ->with('status', 'Local new-business availability saved. NVT was not changed and existing policies remain in force.');
    }

    public function storeChannels(Request $request, Product $product, BrandProduct $products, BrandProductChannels $channels, ConfigurationAuditRecorder $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('products.configure'), 403);
        $product = $products->find($product->id);
        $validated = $request->validate([
            'public_quote' => ['nullable', 'boolean'],
            'internal_agent' => ['nullable', 'boolean'],
            'rating_enabled' => ['nullable', 'boolean'],
            'provider' => ['nullable', 'string', 'max:80'],
            'branch' => ['nullable', 'string', 'max:80'],
            'scheme' => ['nullable', 'string', 'max:80'],
            'product_code' => ['nullable', 'string', 'max:40'],
            'insurer_panel' => ['nullable', 'string', 'max:160'],
            'intermediary' => ['nullable', 'string', 'max:80'],
            'credentials_reference' => ['nullable', 'string', 'max:80'],
            'distribution_channel' => ['nullable', 'in:public,internal,both'],
            'environment' => ['nullable', 'in:uat,production'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date'],
            'instructions' => ['nullable', 'string', 'max:500'],
        ]);
        $brandId = Context::get('brand_id');
        $brand = is_string($brandId) ? Brand::query()->find($brandId) : null;
        abort_unless($brand instanceof Brand, 404);
        $before = $channels->present($brand, $product);
        $channels->store($brand, $product, [
            'public_quote' => $request->boolean('public_quote'),
            'internal_agent' => $request->boolean('internal_agent'),
            'provider' => $validated['provider'] ?? null,
            'branch' => $validated['branch'] ?? null,
            'scheme' => $validated['scheme'] ?? null,
            'product_code' => $validated['product_code'] ?? null,
            'insurer_panel' => $validated['insurer_panel'] ?? null,
            'intermediary' => $validated['intermediary'] ?? null,
            'credentials_reference' => $validated['credentials_reference'] ?? null,
            'distribution_channel' => $validated['distribution_channel'] ?? null,
            'rating_enabled' => $request->boolean('rating_enabled'),
            'environment' => $validated['environment'] ?? null,
            'effective_from' => $validated['effective_from'] ?? null,
            'effective_until' => $validated['effective_until'] ?? null,
            'instructions' => $validated['instructions'] ?? null,
        ]);
        $after = $channels->present($brand, $product);
        $audit->record($product, 'product.channels', $before, $after, 'Broker product settings saved. No insurer was contacted.', $product->id);

        return redirect()
            ->route('product-control.show', ['product' => $product, 'tab' => 'overview'])
            ->with('status', 'Broker product settings saved. Aggregator traffic and external rating stay off.');
    }

    public static function canOpen(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->hasPermission('products.configure')
            || $user->hasPermission('manager.command_center.view')
            || $user->hasPermission('insurer_agreements.view')
            || $user->hasPermission('insurers.toggle')
            || $user->hasPermission('commercial_rules.view');
    }

    private function authorizeControl(): void
    {
        abort_unless(self::canOpen(auth()->user()), 403);
    }
}

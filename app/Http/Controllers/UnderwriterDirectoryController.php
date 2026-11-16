<?php

namespace App\Http\Controllers;

use App\Models\Insurer;
use App\Models\Product;
use App\Models\UnderwriterOrganisation;
use App\Services\Underwriting\UnderwriterDirectory;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UnderwriterDirectoryController extends Controller
{
    public function index(): View
    {
        abort_unless(auth()->user()->hasPermission('underwriters.view'), 403);

        return view('underwriters.index', [
            'organisations' => UnderwriterOrganisation::query()
                ->with(['contacts', 'products', 'insurer', 'appetites.product'])
                ->orderBy('name')
                ->paginate(PageSize::from(request()))
                ->withQueryString(),
            'products' => Product::query()
                ->where('status', 'active')
                ->whereHas('brands', fn ($query) => $query->where('brands.id', Context::get('brand_id'))->where('brand_product.is_active', true))
                ->orderBy('name')
                ->get(),
            'insurers' => Insurer::query()->orderBy('name')->get(),
            'canManage' => auth()->user()->hasPermission('underwriters.manage'),
        ]);
    }

    public function store(Request $request, UnderwriterDirectory $directory): RedirectResponse
    {
        abort_unless(auth()->user()->hasPermission('underwriters.manage'), 403);

        $validated = $request->validate($this->organisationRules());
        $directory->recordOrganisation($validated, $validated['product_ids']);

        return redirect()->route('underwriters.index')->with('status', 'Underwriter organisation recorded. No email was sent.');
    }

    public function storeContact(Request $request, UnderwriterOrganisation $organisation, UnderwriterDirectory $directory): RedirectResponse
    {
        abort_unless(auth()->user()->hasPermission('underwriters.manage'), 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160'],
            'telephone' => ['nullable', 'string', 'max:40'],
            'information_source' => ['required', 'string', 'max:500'],
            'information_confirmed_on' => ['nullable', 'date'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        $directory->recordContact($organisation, $validated);

        return redirect()->route('underwriters.index')->with('status', 'Underwriter contact recorded. No email was sent.');
    }

    public function storeAppetite(Request $request, UnderwriterOrganisation $organisation, UnderwriterDirectory $directory): RedirectResponse
    {
        abort_unless(auth()->user()->hasPermission('underwriters.manage'), 403);

        $validated = $request->validate([
            'product_id' => ['required', 'ulid'],
            'risk_appetite' => ['nullable', 'string', 'max:2000'],
            'sporting_occupations' => ['nullable', 'string', 'max:2000'],
            'vehicle_categories' => ['nullable', 'string', 'max:2000'],
            'geographical_rules' => ['nullable', 'string', 'max:2000'],
            'special_instructions' => ['nullable', 'string', 'max:2000'],
            'preferred_submission_method' => ['required', Rule::in(['email', 'portal', 'telephone', 'post'])],
            'last_verified_on' => ['nullable', 'date'],
        ]);

        $directory->recordAppetite($organisation, $validated);

        return redirect()->route('underwriters.index')->with('status', 'Product appetite saved. No email was sent.');
    }

    /**
     * @return array<string, mixed>
     */
    private function organisationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'kind' => ['required', Rule::in(['insurer', 'mga', 'other'])],
            'insurer_id' => ['nullable', 'ulid', Rule::exists('insurers', 'id')],
            'product_ids' => ['required', 'array', 'min:1'],
            'product_ids.*' => ['ulid'],
            'risk_appetite' => ['nullable', 'string', 'max:2000'],
            'occupations' => ['nullable', 'string', 'max:2000'],
            'vehicle_categories' => ['nullable', 'string', 'max:2000'],
            'geographical_restrictions' => ['nullable', 'string', 'max:2000'],
            'referral_conditions' => ['nullable', 'string', 'max:2000'],
            'preferred_presentation' => ['nullable', 'string', 'max:500'],
            'typical_response_time' => ['nullable', 'string', 'max:80'],
            'special_arrangements' => ['nullable', 'string', 'max:2000'],
            'preferred_submission_method' => ['nullable', Rule::in(['email', 'portal', 'telephone', 'post'])],
            'information_source' => ['required', 'string', 'max:500'],
            'information_confirmed_on' => ['nullable', 'date'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ];
    }
}

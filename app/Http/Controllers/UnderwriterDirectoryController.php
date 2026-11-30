<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\UnderwriterContact;
use App\Models\UnderwriterOrganisation;
use App\Services\Underwriting\LinkableInsurers;
use App\Services\Underwriting\UnderwriterDirectory;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UnderwriterDirectoryController extends Controller
{
    public function index(Request $request, LinkableInsurers $insurers): View
    {
        abort_unless($request->user()?->hasPermission('underwriters.view') === true, 403);

        $tab = $request->string('tab')->toString() === 'contacts' ? 'contacts' : 'organisations';
        $search = trim($request->string('q')->toString());
        $kind = $request->string('kind')->toString();
        $status = $request->string('status')->toString();
        $product = $request->string('product')->toString();
        $insurer = $request->string('insurer')->toString();
        $filters = compact('tab', 'search', 'kind', 'status', 'product', 'insurer');

        $organisations = UnderwriterOrganisation::query()
            ->with(['contacts', 'products', 'insurer', 'appetites.product'])
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->when(in_array($kind, ['insurer', 'mga', 'other'], true), fn ($query) => $query->where('kind', $kind))
            ->when(in_array($status, ['active', 'inactive'], true), fn ($query) => $query->where('status', $status))
            ->when($product !== '', fn ($query) => $query->whereHas('products', fn ($products) => $products->whereKey($product)))
            ->when($insurer !== '' && ! str_starts_with($insurer, 'label:'), fn ($query) => $query->where('insurer_id', $insurer))
            ->when(str_starts_with($insurer, 'label:'), fn ($query) => $query->whereRaw('1 = 0'))
            ->orderBy('name')
            ->paginate(PageSize::from($request))
            ->withQueryString();

        $contacts = UnderwriterContact::query()
            ->with('organisation')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%')
                        ->orWhere('telephone', 'like', '%'.$search.'%')
                        ->orWhereHas('organisation', fn ($organisation) => $organisation->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->when(in_array($status, ['active', 'inactive'], true), fn ($query) => $query->where('status', $status))
            ->when(in_array($kind, ['insurer', 'mga', 'other'], true), fn ($query) => $query->whereHas('organisation', fn ($organisation) => $organisation->where('kind', $kind)))
            ->when($product !== '', fn ($query) => $query->whereHas('organisation.products', fn ($products) => $products->whereKey($product)))
            ->when($insurer !== '' && ! str_starts_with($insurer, 'label:'), fn ($query) => $query->whereHas('organisation', fn ($organisation) => $organisation->where('insurer_id', $insurer)))
            ->when(str_starts_with($insurer, 'label:'), fn ($query) => $query->whereRaw('1 = 0'))
            ->orderBy('name')
            ->paginate(PageSize::from($request))
            ->withQueryString();

        return view('underwriters.index', [
            'organisations' => $organisations,
            'contacts' => $contacts,
            'products' => Product::query()
                ->where('status', 'active')
                ->whereHas('brands', fn ($query) => $query->where('brands.id', Context::get('brand_id'))->where('brand_product.is_active', true))
                ->brokerCatalogue()
                ->get(),
            'insurerOptions' => $insurers->options(),
            'filters' => $filters,
            'metrics' => [
                'organisations' => UnderwriterOrganisation::query()->count(),
                'contacts' => UnderwriterContact::query()->count(),
                'appetite' => UnderwriterOrganisation::query()->whereHas('appetites', function ($query): void {
                    $query->where(function ($query): void {
                        foreach (['risk_appetite', 'sporting_occupations', 'vehicle_categories', 'geographical_rules', 'special_instructions'] as $column) {
                            $query->orWhere(fn ($query) => $query->whereNotNull($column)->where($column, '!=', ''));
                        }
                    });
                })->count(),
                'active' => UnderwriterOrganisation::query()->where('status', 'active')->count(),
            ],
            'canManage' => $request->user()->hasPermission('underwriters.manage'),
            'directoryNames' => UnderwriterOrganisation::query()->orderBy('name')->get(['id', 'name']),
            'tab' => $tab,
        ]);
    }

    public function store(Request $request, UnderwriterDirectory $directory, LinkableInsurers $insurers): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);

        $validated = $request->validate($this->organisationRules());
        $validated['insurer_id'] = $insurers->resolve($validated['insurer_id'] ?? null);
        $directory->recordOrganisation($validated, $validated['product_ids']);

        return redirect()->route('underwriters.index', $this->returnQuery($request))->with('status', 'Underwriter organisation recorded. No email was sent.');
    }

    public function update(Request $request, UnderwriterOrganisation $organisation, UnderwriterDirectory $directory, LinkableInsurers $insurers): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);

        $validated = $request->validate($this->organisationRules());
        $validated['insurer_id'] = $insurers->resolve($validated['insurer_id'] ?? null, $organisation->insurer_id);
        $directory->updateOrganisation($organisation, $validated, $validated['product_ids']);

        return redirect()->route('underwriters.index', $this->returnQuery($request))->with('status', 'Underwriter organisation updated. No email was sent.');
    }

    public function storeContact(Request $request, UnderwriterOrganisation $organisation, UnderwriterDirectory $directory): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);

        $directory->recordContact($organisation, $request->validate($this->contactRules()));

        return redirect()->route('underwriters.index', $this->returnQuery($request))->with('status', 'Underwriter contact recorded. No email was sent.');
    }

    public function updateContact(Request $request, UnderwriterOrganisation $organisation, UnderwriterContact $contact, UnderwriterDirectory $directory): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);

        $directory->updateContact($organisation, $contact, $request->validate($this->contactRules()));

        return redirect()->route('underwriters.index', $this->returnQuery($request))->with('status', 'Underwriter contact updated. No email was sent.');
    }

    public function storeAppetite(Request $request, UnderwriterOrganisation $organisation, UnderwriterDirectory $directory): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('underwriters.manage') === true, 403);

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

        return redirect()->route('underwriters.index', $this->returnQuery($request))->with('status', 'Product appetite saved. No email was sent.');
    }

    /**
     * @return array<string, mixed>
     */
    private function organisationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'kind' => ['required', Rule::in(['insurer', 'mga', 'other'])],
            'insurer_id' => ['nullable', 'string', 'max:200'],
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

    /**
     * @return array<string, mixed>
     */
    private function contactRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160'],
            'telephone' => ['nullable', 'string', 'max:40'],
            'information_source' => ['required', 'string', 'max:500'],
            'information_confirmed_on' => ['nullable', 'date'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function returnQuery(Request $request): array
    {
        return array_filter([
            'tab' => $request->string('return_tab')->toString(),
            'q' => $request->string('return_q')->toString(),
            'kind' => $request->string('return_kind')->toString(),
            'insurer' => $request->string('return_insurer')->toString(),
            'product' => $request->string('return_product')->toString(),
            'status' => $request->string('return_status')->toString(),
            'per_page' => $request->string('return_per_page')->toString(),
        ], fn (string $value): bool => $value !== '');
    }
}

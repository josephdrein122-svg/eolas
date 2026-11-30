<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\BrandSetting;
use App\Models\Product;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class BrandController extends Controller
{
    public function index(): View
    {
        abort_unless(auth()->user()->hasPermission('brands.view'), 403);
        $allowed = auth()->user()->accessibleBrands()->pluck('id');

        return view('brands.index', [
            'brands' => Brand::query()
                ->with(['legalEntity', 'branches', 'teams', 'settings', 'products'])
                ->whereIn('id', $allowed)
                ->orderBy('name')
                ->get(),
            'products' => Product::query()->orderBy('name')->get(),
            'canManage' => auth()->user()->hasPermission('brands.manage'),
        ]);
    }

    public function show(Brand $brand): View
    {
        abort_unless(auth()->user()->hasPermission('brands.view') && auth()->user()->canAccessBrand($brand->id), 403);
        $brand->load(['legalEntity', 'branches', 'teams.users', 'settings', 'products']);

        return view('brands.show', ['brand' => $brand]);
    }

    public function update(Request $request, Brand $brand): RedirectResponse
    {
        abort_unless(auth()->user()->hasPermission('brands.manage') && auth()->user()->canAccessBrand($brand->id), 403);
        $brand->load(['legalEntity', 'settings', 'products']);

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:120'],
            'legal_entity' => ['required', 'string', 'max:160'],
            'code' => ['required', 'regex:/^[A-Za-z0-9]{2,8}$/', Rule::unique('brands', 'code')->ignore($brand->id)],
            'fca_number' => ['nullable', 'string', 'max:40'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:160'],
            'address' => ['nullable', 'string', 'max:240'],
            'logo_path' => ['nullable', 'string', 'max:240'],
            'sidebar_colour_enabled' => ['nullable', 'boolean'],
            'sidebar_colour' => ['required_if:sidebar_colour_enabled,1', 'nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'quote_button_colour_enabled' => ['nullable', 'boolean'],
            'quote_button_colour' => ['required_if:quote_button_colour_enabled,1', 'nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'prefix' => ['required', 'regex:/^[A-Za-z0-9]{2,6}$/'],
            'private_car_market_journey' => ['required', Rule::in(['0', '1'])],
            'email_retention_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'document_footer' => ['nullable', 'string', 'max:2000'],
            'product_ids' => ['nullable', 'array'],
            'product_ids.*' => ['ulid', Rule::exists('products', 'id')],
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput()->with('brand_modal', $brand->id);
        }

        $validated = $validator->validated();
        $address = trim((string) ($validated['address'] ?? ''));
        $currentAddress = $this->address($brand);

        DB::transaction(function () use ($request, $brand, $validated, $address, $currentAddress): void {
            $brand->fill([
                'name' => $validated['name'],
                'code' => strtoupper($validated['code']),
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'logo_path' => $validated['logo_path'] ?? null,
                'sidebar_colour' => $request->boolean('sidebar_colour_enabled') ? strtolower((string) $validated['sidebar_colour']) : null,
                'quote_button_colour' => $request->boolean('quote_button_colour_enabled') ? strtolower((string) $validated['quote_button_colour']) : null,
            ]);

            if ($address !== $currentAddress) {
                $brand->fill([
                    'address_line_1' => $address !== '' ? $address : null,
                    'address_line_2' => null,
                    'city' => null,
                    'county' => null,
                    'postcode' => null,
                ]);
            }

            $brand->save();
            $brand->legalEntity?->fill([
                'name' => $validated['legal_entity'],
                'fca_number' => $validated['fca_number'] ?? null,
            ])->save();

            $complete = filled($validated['fca_number'] ?? null)
                && $address !== ''
                && filled($validated['phone'] ?? null)
                && filled($validated['email'] ?? null);
            $official = $brand->settings->firstWhere('key', 'official_details')?->value ?? [];
            $this->setting($brand, 'official_details', [
                'status' => $complete ? 'confirmed' : 'unconfirmed',
                'text' => (string) ($official['text'] ?? 'Official FCA number, address, telephone, email and logo have not been supplied.'),
            ]);
            $this->setting($brand, 'quotation_reference_prefix', ['prefix' => strtoupper($validated['prefix'])]);
            $this->setting($brand, 'private_car_market_journey', ['enabled' => $validated['private_car_market_journey'] === '1']);
            $this->setting($brand, 'document_footer', ['text' => (string) ($validated['document_footer'] ?? '')]);

            $approvals = $brand->settings->firstWhere('key', 'ai_category_approvals')?->value ?? [];
            $approvals['operational_brief'] = $request->boolean('ai_operational_brief');
            $approvals['real_quotation_coaching'] = $request->boolean('ai_real_quotation_coaching');
            $approvals['insurer_response_extraction'] = $request->boolean('ai_insurer_response_extraction');
            $this->setting($brand, 'ai_category_approvals', $approvals);

            $retention = $brand->settings->firstWhere('key', 'email_retention')?->value;
            $days = $validated['email_retention_days'] ?? null;

            if (is_array($retention) && is_numeric($days)) {
                $retention['period_days'] = (int) $days;
                $this->setting($brand, 'email_retention', $retention);
            }

            $selected = collect($validated['product_ids'] ?? []);

            foreach (Product::query()->pluck('id') as $productId) {
                $attached = $brand->products->contains('id', $productId);
                $enabled = $selected->contains($productId);

                if ($enabled && ! $attached) {
                    $brand->products()->attach($productId, ['is_active' => true]);
                } elseif ($attached) {
                    $brand->products()->updateExistingPivot($productId, ['is_active' => $enabled]);
                }
            }
        });

        return redirect()->route('brands.index')->with('status', 'Saved changes for '.$brand->name.'.');
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function setting(Brand $brand, string $key, array $value): void
    {
        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $brand->id, 'key' => $key],
            ['value' => $value],
        );
    }

    private function address(Brand $brand): string
    {
        return trim(implode(', ', array_filter([
            $brand->address_line_1,
            $brand->address_line_2,
            $brand->city,
            $brand->county,
            $brand->postcode,
        ])));
    }
}

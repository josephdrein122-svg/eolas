<?php

namespace App\Http\Controllers;

use App\Http\Requests\Sales\StoreLossPolicyRequest;
use App\Http\Requests\Sales\StoreSalesAuthorityRequest;
use App\Models\Brand;
use App\Models\BrokerLossPolicy;
use App\Models\Role;
use App\Models\SalesAuthority;
use App\Models\SalesAuthorityAudit;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class SalesControlController extends Controller
{
    public function store(StoreSalesAuthorityRequest $request): RedirectResponse
    {
        $brand = $request->user()?->currentBrand;
        abort_unless($brand instanceof Brand, 404);
        $validated = $request->validated();
        $scope = $validated['scope'];
        $teamId = $scope === 'team' ? $validated['team_id'] : null;
        $roleId = $scope === 'role' ? $validated['role_id'] : null;
        $userId = $scope === 'user' ? $validated['user_id'] : null;

        if ($teamId !== null && ! Team::query()->whereKey($teamId)->where('brand_id', $brand->id)->exists()) {
            abort(404);
        }

        if ($roleId !== null && ! Role::query()->whereKey($roleId)->exists()) {
            abort(404);
        }

        if ($userId !== null && ! User::query()->whereKey($userId)->whereHas('brands', fn ($query) => $query->where('brands.id', $brand->id))->exists()) {
            abort(404);
        }

        $key = match ($scope) {
            'team' => 'team:'.$teamId,
            'role' => 'role:'.$roleId,
            'user' => 'user:'.$userId,
            default => 'brand',
        };
        $attributes = [
            'team_id' => $teamId,
            'role_id' => $roleId,
            'user_id' => $userId,
            'product_codes' => $validated['product_codes'] ?? null,
            'manual_quotes' => $request->boolean('manual_quotes'),
            'amend_broker_fees' => $request->boolean('amend_broker_fees'),
            'max_fixed_discount' => $validated['max_fixed_discount'] ?? 0,
            'max_percent_discount' => $validated['max_percent_discount'] ?? 0,
            'max_fee_waiver' => $validated['max_fee_waiver'] ?? 0,
            'max_price_increase' => $validated['max_price_increase'] ?? 0,
            'request_overrides' => $request->boolean('request_overrides'),
            'approve_referrals' => $request->boolean('approve_referrals'),
            'activate_pricing_rules' => $request->boolean('activate_pricing_rules'),
            'view_commission' => $request->boolean('view_commission'),
            'authorise_quotes' => $request->boolean('authorise_quotes'),
            'updated_by' => $request->user()->id,
        ];

        DB::transaction(function () use ($brand, $scope, $key, $attributes, $request): void {
            $existing = SalesAuthority::query()->where('brand_id', $brand->id)->where('scope_key', $key)->first();
            $before = $existing?->only(array_keys($attributes));
            $authority = SalesAuthority::query()->updateOrCreate(
                ['brand_id' => $brand->id, 'scope_key' => $key],
                ['scope' => $scope, 'created_by' => $existing?->created_by ?? $request->user()->id, ...$attributes],
            );
            SalesAuthorityAudit::query()->create([
                'brand_id' => $brand->id,
                'sales_authority_id' => $authority->id,
                'user_id' => $request->user()->id,
                'action' => $before === null ? 'created' : 'updated',
                'before' => $before,
                'after' => $authority->only(array_keys($attributes)),
            ]);
        });

        return redirect()
            ->route('pricing.index', ['section' => 'sales'])
            ->with('status', 'Sales authority saved for this brand. It does not change an insurer premium.');
    }

    public function lossPolicy(StoreLossPolicyRequest $request): RedirectResponse
    {
        $brand = $request->user()?->currentBrand;
        abort_unless($brand instanceof Brand, 404);
        $validated = $request->validated();
        $codes = fn (?string $value): array => array_values(array_filter(array_map(
            trim(...),
            explode(',', (string) $value),
        )));

        BrokerLossPolicy::query()->updateOrCreate(
            ['brand_id' => $brand->id],
            [
                'permitted' => $request->boolean('permitted'),
                'manager_limit' => $validated['manager_limit'] ?? null,
                'director_limit' => $validated['director_limit'] ?? null,
                'director_required_above' => $validated['director_required_above'] ?? null,
                'monthly_budget' => $validated['monthly_budget'] ?? null,
                'prohibited_products' => $codes($validated['prohibited_products'] ?? null),
                'prohibited_schemes' => $codes($validated['prohibited_schemes'] ?? null),
                'reason_required' => $request->boolean('reason_required'),
                'finance_approval_required' => $request->boolean('finance_approval_required'),
                'updated_by' => $request->user()->id,
            ],
        );

        return redirect()
            ->route('pricing.index', ['section' => 'sales'])
            ->with('status', 'Loss-making sale rules saved for this brand. They do not change an insurer premium.');
    }
}

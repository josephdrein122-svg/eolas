<?php

namespace App\Http\Controllers;

use App\Enums\AgreementCategory;
use App\Enums\AgreementStatus;
use App\Models\InsurerAgreement;
use App\Models\Product;
use App\Models\Scheme;
use App\Services\Commercial\BrandProduct;
use App\Services\Commercial\ConfigurationAuditRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\Rule;

class InsurerAgreementController extends Controller
{
    public function store(Request $request, Product $product, BrandProduct $products, ConfigurationAuditRecorder $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('insurer_agreements.draft'), 403);
        $product = $products->find($product->id);
        $validated = $this->validated($request, $product);

        $agreement = InsurerAgreement::query()->create([
            ...$validated,
            'brand_id' => Context::get('brand_id'),
            'product_id' => $product->id,
            'execution_state' => 'recorded_not_executable',
            'applies_to_premium' => false,
            'status' => AgreementStatus::Draft,
            'created_by' => $request->user()->id,
        ]);
        $audit->record($agreement, 'agreement.draft', null, $agreement->only(['name', 'category', 'status', 'applies_to_premium']), null, $product->id);

        return redirect()
            ->route('product-control.show', ['product' => $product, 'tab' => 'terms'])
            ->with('status', 'Agreement saved as a draft. It has not changed any insurer premium.');
    }

    public function submit(Request $request, InsurerAgreement $agreement, ConfigurationAuditRecorder $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('insurer_agreements.draft'), 403);
        abort_unless($agreement->status === AgreementStatus::Draft, 422);
        $before = $agreement->status->value;
        $agreement->status = AgreementStatus::PendingApproval;
        $agreement->save();
        $audit->record($agreement, 'agreement.submit', ['status' => $before], ['status' => $agreement->status->value], null, $agreement->product_id);

        return back()->with('status', 'Agreement submitted for approval. It still does not change an insurer premium.');
    }

    public function approve(Request $request, InsurerAgreement $agreement, ConfigurationAuditRecorder $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('insurer_agreements.approve'), 403);
        abort_unless($agreement->status === AgreementStatus::PendingApproval, 422);
        abort_if($agreement->created_by === $request->user()->id, 403, 'You cannot approve an arrangement you drafted.');
        $before = $agreement->status->value;
        $agreement->forceFill([
            'status' => AgreementStatus::Approved,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ])->save();
        $audit->record($agreement, 'agreement.approve', ['status' => $before], ['status' => $agreement->status->value], null, $agreement->product_id);

        return back()->with('status', 'Agreement approved. It is not published and it has not changed an insurer premium.');
    }

    public function publish(Request $request, InsurerAgreement $agreement, ConfigurationAuditRecorder $audit): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('insurer_agreements.publish'), 403);
        abort_unless($agreement->status === AgreementStatus::Approved, 422);
        abort_if($agreement->created_by === $request->user()->id, 403, 'You cannot publish an arrangement you drafted.');
        $before = $agreement->status->value;
        $agreement->forceFill([
            'status' => AgreementStatus::Published,
            'published_by' => $request->user()->id,
            'published_at' => now(),
            'applies_to_premium' => false,
            'execution_state' => 'recorded_not_executable',
        ])->save();
        $audit->record($agreement, 'agreement.publish', ['status' => $before], [
            'status' => $agreement->status->value,
            'applies_to_premium' => false,
            'nvt' => 'not_called',
        ], null, $agreement->product_id);

        return back()->with('status', 'Agreement published as a record only. NVT was not called and no premium was changed.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, Product $product): array
    {
        $validated = $request->validate([
            'insurer_id' => ['required', 'exists:insurers,id'],
            'scheme_id' => ['nullable', 'exists:schemes,id'],
            'category' => ['required', Rule::enum(AgreementCategory::class)],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'authority_source' => ['required', 'string', 'max:500'],
            'insurer_contact' => ['nullable', 'string', 'max:160'],
            'reference' => ['nullable', 'string', 'max:80'],
            'channel' => ['nullable', Rule::in(['direct', 'telephone', 'aggregator', 'broker'])],
            'transaction_type' => ['nullable', Rule::in(['new_business', 'renewal', 'mta'])],
            'rate_summary' => ['nullable', 'string', 'max:500'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'review_date' => ['nullable', 'date'],
        ]);

        if (! empty($validated['scheme_id'])) {
            abort_unless(Scheme::query()
                ->whereKey($validated['scheme_id'])
                ->where('product_id', $product->id)
                ->where('insurer_id', $validated['insurer_id'])
                ->exists(), 422);
        }

        return $validated;
    }
}

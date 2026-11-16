<?php

namespace App\Http\Controllers;

use App\Models\AiCoachFeedback;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Quotation;
use App\Services\Ai\ObjectionCategory;
use App\Services\Ai\SalesCoach;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesCoachController extends Controller
{
    public function store(Request $request, SalesCoach $coach): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->hasPermission('intelligence.view'), 403);

        $validated = $request->validate([
            'objection' => ['required', 'string', 'max:500'],
            'quotation_id' => ['nullable', 'string'],
            'quotation_query' => ['nullable', 'string', 'max:80'],
            'policy_id' => ['nullable', 'string'],
            'customer_id' => ['nullable', 'string'],
        ]);

        $quotation = filled($validated['quotation_query'] ?? null)
            ? $this->quotationFromQuery($validated['quotation_query'])
            : $this->quotation($validated['quotation_id'] ?? null);
        $policy = $this->policy($validated['policy_id'] ?? null);
        $customer = $this->customer($validated['customer_id'] ?? null);

        $result = $coach->prepare($validated['objection'], $quotation, $policy, $customer, $request->user());
        session()->forget('coach_feedback');

        if (($result['model_backed'] ?? false) === true && is_array($result['feedback'] ?? null)) {
            session(['coach_feedback' => $result['feedback']]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'headline' => $result['headline'],
                'sayable' => $result['sayable'],
                'facts' => $result['facts'],
                'warnings' => $result['warnings'],
                'question' => $result['question'] ?? null,
            ]);
        }

        return back()->with('coach', $result);
    }

    public function search(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasPermission('intelligence.view'), 403);
        abort_unless($request->user()->can('viewAny', Quotation::class), 403);

        $query = trim($request->string('q')->toString());
        $reference = preg_match('/^QTE-/i', $query) === 1;

        if ($query === '' || (! $reference && mb_strlen($query) < 4)) {
            return response()->json(['results' => []]);
        }

        $like = '%'.addcslashes($query, '%_\\').'%';
        $results = Quotation::query()
            ->with(['customer.addresses', 'product'])
            ->where(function ($builder) use ($query, $like, $reference): void {
                if ($reference) {
                    $builder->where('reference', $query);

                    return;
                }

                $builder->where('reference', 'like', $like)
                    ->orWhereHas('customer', function ($customer) use ($like): void {
                        $customer->where('display_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('first_name', 'like', $like);
                    });

                if (preg_match('/^[A-Z]{1,2}\d/i', $query) === 1) {
                    $normal = strtoupper((string) preg_replace('/\s+/', '', $query));
                    $builder->orWhereHas('customer.addresses', function ($addresses) use ($normal): void {
                        $addresses->whereRaw("upper(replace(postcode, ' ', '')) like ?", [$normal.'%']);
                    });
                }
            })
            ->limit(8)
            ->get()
            ->filter(fn (Quotation $quotation): bool => $request->user()->can('view', $quotation))
            ->map(function (Quotation $quotation): array {
                $postcode = $quotation->customer?->addresses->first()?->postcode;

                return [
                    'id' => $quotation->id,
                    'reference' => $quotation->reference,
                    'name' => $quotation->customer?->display_name ?? 'Customer not recorded',
                    'postcode' => is_string($postcode) && $postcode !== '' ? $postcode : 'Postcode not recorded',
                    'product' => $quotation->product?->name ?? 'Product not recorded',
                    'status' => $quotation->status->label(),
                ];
            })
            ->values();

        return response()->json(['results' => $results]);
    }

    public function feedback(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('intelligence.view'), 403);
        $context = session('coach_feedback');

        if (! is_array($context)) {
            return back()->with('status', 'Feedback can be recorded only for a model draft shown on this page.');
        }

        $validated = $request->validate([
            'helpful' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:240'],
        ]);
        $brandId = Context::get('brand_id');
        abort_unless(is_string($brandId) && $brandId !== '', 403);

        $categories = ObjectionCategory::slugs();
        $category = is_string($context['objection_category'] ?? null) && in_array($context['objection_category'], $categories, true)
            ? $context['objection_category']
            : 'other';

        AiCoachFeedback::query()->create([
            'brand_id' => $brandId,
            'user_id' => $request->user()->id,
            'product_name' => Str::limit(is_string($context['product'] ?? null) ? $context['product'] : 'Not recorded', 120, ''),
            'objection_category' => $category,
            'model' => Str::limit(is_string($context['model'] ?? null) ? $context['model'] : (string) config('eolas_ai.model'), 80, ''),
            'helpful' => $request->boolean('helpful'),
            'note' => $this->redactNote($validated['note'] ?? null),
        ]);
        session()->forget('coach_feedback');

        return back()->with('status', 'Feedback recorded. It does not change the model or the prompt.');
    }

    private function redactNote(?string $note): ?string
    {
        if ($note === null || trim($note) === '') {
            return null;
        }

        $note = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[removed]', $note) ?? $note;
        $note = preg_replace('/(?:\+44|0)\d{8,12}/', '[removed]', $note) ?? $note;
        $note = preg_replace('/\b[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}\b/i', '[removed]', $note) ?? $note;

        return Str::limit(trim($note), 240, '');
    }

    private function quotationFromQuery(string $query): Quotation
    {
        $query = trim($query);
        $reference = preg_match('/^QTE-/i', $query) === 1;

        if (! $reference && mb_strlen($query) < 4) {
            throw ValidationException::withMessages([
                'quotation_query' => 'Enter at least four characters, or a quotation reference.',
            ]);
        }

        $exact = Quotation::query()->where('reference', $query)->limit(2)->get();

        if ($exact->count() === 1) {
            $quotation = $exact->first();
            $this->authorize('view', $quotation);

            return $quotation;
        }

        $like = '%'.addcslashes($query, '%_\\').'%';
        $matches = Quotation::query()
            ->where(function ($builder) use ($query, $like): void {
                $builder->where('reference', $query)
                    ->orWhereHas('customer', function ($customer) use ($like): void {
                        $customer->where('display_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like);
                    });

                if (preg_match('/^[A-Z]{1,2}\d/i', $query) === 1) {
                    $normal = strtoupper((string) preg_replace('/\s+/', '', $query));
                    $builder->orWhereHas('customer.addresses', function ($addresses) use ($normal): void {
                        $addresses->whereRaw("upper(replace(postcode, ' ', '')) = ?", [$normal]);
                    });
                }
            })
            ->limit(6)
            ->get();

        if ($matches->count() === 1) {
            $quotation = $matches->first();
            $this->authorize('view', $quotation);

            return $quotation;
        }

        throw ValidationException::withMessages([
            'quotation_query' => $matches->isEmpty()
                ? 'No quotation matches that reference, name, or postcode.'
                : 'More than one quotation matches. Use the quotation reference.',
        ]);
    }

    private function quotation(?string $id): ?Quotation
    {
        if ($id === null || $id === '') {
            return null;
        }

        $quotation = Quotation::query()->findOrFail($id);
        $this->authorize('view', $quotation);

        return $quotation;
    }

    private function policy(?string $id): ?InsurancePolicy
    {
        if ($id === null || $id === '') {
            return null;
        }

        $policy = InsurancePolicy::query()->findOrFail($id);
        $this->authorize('view', $policy);

        return $policy;
    }

    private function customer(?string $id): ?Customer
    {
        if ($id === null || $id === '') {
            return null;
        }

        $customer = Customer::query()->findOrFail($id);
        $this->authorize('view', $customer);

        return $customer;
    }
}

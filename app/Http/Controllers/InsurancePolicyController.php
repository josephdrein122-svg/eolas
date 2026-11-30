<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreInsurancePolicyRequest;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Document;
use App\Models\InsurancePolicy;
use App\Models\Insurer;
use App\Models\PolicyDocumentRequirement;
use App\Models\Product;
use App\Models\Quotation;
use App\Services\Insurance\AllSportNewBusinessDocuments;
use App\Services\Insurance\InsurancePolicyService;
use App\Support\NoteListing;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\Rule;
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
                ->brokerCatalogue()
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
        $noteListing = app(NoteListing::class);
        $activities = Activity::query()
            ->where('subject_type', $insurancePolicy::class)
            ->where('subject_id', $insurancePolicy->id)
            ->latest('occurred_at')
            ->limit(12)
            ->get();

        return view('policies.show', [
            'policy' => $insurancePolicy,
            'policyNotes' => $noteListing->page($insurancePolicy->notes(), request()),
            'noteAuthors' => $noteListing->authors($insurancePolicy->notes()),
            'activities' => $activities,
            'saleDocuments' => app(AllSportNewBusinessDocuments::class)->present(
                $insurancePolicy,
                request()->string('doc')->toString() ?: null,
                request()->string('state')->toString() ?: null,
                request()->string('q')->toString() ?: null,
            ),
        ]);
    }

    public function storeDocument(Request $request, InsurancePolicy $insurancePolicy, AllSportNewBusinessDocuments $documents): RedirectResponse
    {
        $this->authorize('create', Document::class);
        $this->authorize('view', $insurancePolicy);

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:20480'],
            'requirement_id' => ['required', 'ulid', Rule::exists('policy_document_requirements', 'id')->where('policy_id', $insurancePolicy->id)],
            'reference' => ['nullable', 'string', 'max:180'],
            'shared_on_portal' => ['nullable', 'boolean'],
        ], [
            'file.required' => 'Choose a file to store.',
            'file.mimes' => 'Store a PDF, Word document, or image.',
            'file.max' => 'The file must be 20MB or smaller.',
            'requirement_id.required' => 'Choose the document type.',
        ]);
        $requirement = PolicyDocumentRequirement::query()->where('policy_id', $insurancePolicy->id)->findOrFail($validated['requirement_id']);
        $documents->store(
            $insurancePolicy,
            $requirement,
            $request->file('file'),
            filled($validated['reference'] ?? null) ? (string) $validated['reference'] : null,
            $request->boolean('shared_on_portal'),
            $request->user(),
        );

        return back()->with('status', $requirement->label.' stored.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDocumentRequest;
use App\Models\Customer;
use App\Models\Document;
use App\Models\InsurancePolicy;
use App\Models\PolicyDocumentRequirement;
use App\Models\Quotation;
use App\Services\ActivityRecorder;
use App\Services\Insurance\AllSportNewBusinessDocuments;
use App\Support\CustomerDocumentType;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    public function index(): View
    {
        $this->authorize('viewAny', Document::class);

        return view('documents.index', [
            'documents' => Document::query()->with(['customer', 'uploader'])->latest()->paginate(PageSize::from(request()))->withQueryString(),
            'customers' => Customer::query()->orderBy('display_name')->limit(200)->get(),
        ]);
    }

    public function store(StoreDocumentRequest $request, ActivityRecorder $activity, AllSportNewBusinessDocuments $requirements): RedirectResponse
    {
        $file = $request->file('file');
        $kind = $request->validated('kind');
        $customer = $request->filled('customer_id') ? Customer::query()->find($request->validated('customer_id')) : null;
        $quotation = $this->quotation($request->validated('quotation_id'), $customer);

        if (is_string($kind) && str_starts_with($kind, 'requirement:')) {
            $requirement = PolicyDocumentRequirement::query()->find(substr($kind, 12));

            if (! $requirement instanceof PolicyDocumentRequirement || ! $requirement->policy instanceof InsurancePolicy) {
                throw ValidationException::withMessages([
                    'kind' => 'Choose a document type.',
                ]);
            }

            $this->authorize('view', $requirement->policy);
            $requirements->store(
                $requirement->policy,
                $requirement,
                $file,
                filled($request->validated('reference')) ? (string) $request->validated('reference') : null,
                $request->exists('shared_on_portal') ? $request->boolean('shared_on_portal') : false,
                $request->user(),
            );

            return back()->with('status', $requirement->label.' stored.');
        }

        if (is_string($kind) && $kind !== '' && ! array_key_exists($kind, CustomerDocumentType::options())) {
            throw ValidationException::withMessages([
                'kind' => 'Choose a document type.',
            ]);
        }

        $path = $file->store('documents/'.Context::get('brand_id'), 'local');
        $label = is_string($kind) && $kind !== '' ? CustomerDocumentType::label($kind) : null;
        $document = Document::query()->create([
            'brand_id' => Context::get('brand_id'),
            'customer_id' => $customer?->id ?? $quotation?->customer_id,
            'quotation_id' => $quotation?->id,
            'policy_id' => $quotation?->policy?->id,
            'uploaded_by' => $request->user()->id,
            'name' => $request->validated('name') ?: $label ?: $file->getClientOriginalName(),
            'kind' => $label ? $kind : null,
            'reference' => $request->validated('reference'),
            'disk' => 'local',
            'path' => $path,
            'mime' => $file->getClientMimeType(),
            'size' => $file->getSize() ?: 0,
            'shared_on_portal' => $request->exists('shared_on_portal') ? $request->boolean('shared_on_portal') : true,
        ]);

        if ($document->customer_id) {
            $activity->record($document, 'document.uploaded', 'Document uploaded: '.$document->name, $document->customer_id);
        }

        return back()->with('status', $document->name.' stored.');
    }

    private function quotation(mixed $id, ?Customer $customer): ?Quotation
    {
        if (! is_string($id) || $id === '') {
            return null;
        }

        $quotation = Quotation::query()->find($id);

        if (! $quotation instanceof Quotation || ($customer instanceof Customer && $quotation->customer_id !== $customer->id)) {
            throw ValidationException::withMessages([
                'quotation_id' => 'Choose a quotation for this customer.',
            ]);
        }

        return $quotation;
    }

    public function download(Document $document): StreamedResponse
    {
        $this->authorize('view', $document);

        return Storage::disk($document->disk)->download($document->path, $document->name);
    }
}

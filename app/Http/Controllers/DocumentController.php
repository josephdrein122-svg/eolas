<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDocumentRequest;
use App\Models\Customer;
use App\Models\Document;
use App\Services\ActivityRecorder;
use App\Support\PageSize;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Storage;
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

    public function store(StoreDocumentRequest $request, ActivityRecorder $activity): RedirectResponse
    {
        $file = $request->file('file');
        $path = $file->store('documents/'.Context::get('brand_id'), 'local');
        $customer = $request->filled('customer_id') ? Customer::query()->find($request->validated('customer_id')) : null;

        $document = Document::query()->create([
            'brand_id' => Context::get('brand_id'),
            'customer_id' => $customer?->id,
            'uploaded_by' => $request->user()->id,
            'name' => $request->validated('name') ?: $file->getClientOriginalName(),
            'disk' => 'local',
            'path' => $path,
            'mime' => $file->getClientMimeType(),
            'size' => $file->getSize(),
        ]);

        if ($customer) {
            $activity->record($document, 'document.uploaded', 'Document uploaded: '.$document->name, $customer->id);
        }

        return back()->with('status', 'Document stored privately.');
    }

    public function download(Document $document): StreamedResponse
    {
        $this->authorize('view', $document);

        return Storage::disk($document->disk)->download($document->path, $document->name);
    }
}

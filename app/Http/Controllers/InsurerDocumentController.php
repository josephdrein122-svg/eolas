<?php

namespace App\Http\Controllers;

use App\Enums\RecordStatus;
use App\Models\BrokerSchemeAudit;
use App\Models\ProviderScheme;
use App\Models\ProviderSchemeDocument;
use App\Services\Documents\CoverExtractor;
use App\Services\Documents\InsurerDocumentLibrary;
use App\Support\PageSize;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InsurerDocumentController extends Controller
{
    public function index(Request $request, InsurerDocumentLibrary $library): View|RedirectResponse
    {
        abort_unless($this->canView($request), 403);

        $manageId = $request->string('manage')->toString();

        if ($manageId !== '') {
            $managed = ProviderScheme::query()->find($manageId);

            if ($managed instanceof ProviderScheme) {
                return redirect()->route('documents.insurers.show', $managed);
            }
        }

        $search = trim($request->string('q')->toString());
        $state = $request->string('state')->toString();

        $schemes = ProviderScheme::query()
            ->with(['documents' => fn ($query) => $query->orderBy('category')->orderByDesc('effective_on')])
            ->when($search !== '', function ($query) use ($search): void {
                $term = '%'.str_replace(['%', '_'], '', $search).'%';
                $query->where(function ($query) use ($term): void {
                    $query->where('insurer_name', 'like', $term)
                        ->orWhere('scheme_code', 'like', $term)
                        ->orWhere('scheme_name', 'like', $term);
                });
            })
            ->when($state === 'attached', fn ($query) => $query->whereHas('documents'))
            ->when($state === 'missing', function ($query): void {
                $query->where(function ($query): void {
                    $query->whereDoesntHave('documents', fn ($query) => $query->where('category', 'ipid')->where('status', RecordStatus::Active))
                        ->orWhereDoesntHave('documents', fn ($query) => $query->where('category', 'wording')->where('status', RecordStatus::Active));
                });
            })
            ->orderBy('insurer_name')
            ->orderBy('scheme_code')
            ->paginate(PageSize::from($request))
            ->withQueryString();

        return view('documents.index', [
            'schemes' => $schemes,
            'canManage' => $this->canManage($request),
            'library' => $library,
            'filters' => ['q' => $search, 'state' => in_array($state, ['missing', 'attached'], true) ? $state : 'all'],
            'total' => ProviderScheme::query()->count(),
        ]);
    }

    public function show(Request $request, ProviderScheme $providerScheme): View
    {
        abort_unless($this->canView($request), 403);
        $providerScheme->load(['documents' => fn ($query) => $query->orderBy('category')->orderByDesc('effective_on'), 'documents.coverStatements']);

        return view('documents.show', [
            'scheme' => $providerScheme,
            'canManage' => $this->canManage($request),
            'returnQuery' => $this->returnQuery($request),
        ]);
    }

    public function store(Request $request, ProviderScheme $providerScheme, InsurerDocumentLibrary $library, CoverExtractor $extractor): RedirectResponse
    {
        abort_unless($this->canManage($request), 403);
        $this->guardUpload($request);

        $details = $this->attributes($request, true);
        $file = $request->file('file');
        $excerpt = $library->readExcerpt($file);
        $path = $file->store('insurer-documents/'.$providerScheme->brand_id.'/'.$providerScheme->id, 'local');
        $document = $providerScheme->documents()->create([
            'brand_id' => $providerScheme->brand_id,
            ...$details,
            'status' => RecordStatus::Active,
            'uploaded_by' => $request->user()->id,
            'original_name' => $file->getClientOriginalName(),
            'disk' => 'local',
            'path' => $path,
            'mime' => $file->getClientMimeType(),
            'size' => $file->getSize() ?: 0,
            'excerpt' => $excerpt,
        ]);
        $extractor->extract($document);
        $this->audit($providerScheme, 'document_uploaded', 'Insurer document uploaded.', null, [
            'name' => $document->name,
            'category' => $document->category,
            'effective_on' => $document->effective_on?->toDateString(),
            'effective_until' => $document->effective_until?->toDateString(),
        ]);

        return $this->back($request, $providerScheme)->with('status', $document->name.' stored. No insurer was contacted.');
    }

    public function update(Request $request, ProviderScheme $providerScheme, ProviderSchemeDocument $schemeDocument): RedirectResponse
    {
        abort_unless($this->canManage($request), 403);
        abort_unless($schemeDocument->provider_scheme_id === $providerScheme->id, 404);

        $before = $this->snapshot($schemeDocument);
        $schemeDocument->fill($this->attributes($request, false))->save();
        $this->audit($providerScheme, 'document_updated', 'Insurer document details updated. The stored file was kept.', $before, $this->snapshot($schemeDocument));

        return $this->back($request, $providerScheme)->with('status', 'Document details updated. The stored file was kept.');
    }

    public function destroy(Request $request, ProviderScheme $providerScheme, ProviderSchemeDocument $schemeDocument): RedirectResponse
    {
        abort_unless($this->canManage($request), 403);
        abort_unless($schemeDocument->provider_scheme_id === $providerScheme->id, 404);

        $name = $schemeDocument->name;
        Storage::disk($schemeDocument->disk)->delete($schemeDocument->path);
        $schemeDocument->delete();
        $this->audit($providerScheme, 'document_removed', 'Insurer document removed from the library. Copies already stored on a quotation stay available.', ['name' => $name], null);

        return $this->back($request, $providerScheme)->with('status', $name.' removed from this insurer. Copies already stored on a quotation stay available.');
    }

    public function download(Request $request, ProviderScheme $providerScheme, ProviderSchemeDocument $schemeDocument): StreamedResponse
    {
        abort_unless($this->canView($request), 403);
        abort_unless($schemeDocument->provider_scheme_id === $providerScheme->id, 404);
        abort_unless(Storage::disk($schemeDocument->disk)->exists($schemeDocument->path), 404);

        return Storage::disk($schemeDocument->disk)->download($schemeDocument->path, $schemeDocument->original_name);
    }

    private function canView(Request $request): bool
    {
        $user = $request->user();

        return $user?->hasPermission('documents.view') === true
            || $user?->hasPermission('underwriters.view') === true
            || $user?->hasPermission('pricing.view') === true;
    }

    private function canManage(Request $request): bool
    {
        $user = $request->user();

        return $user?->hasPermission('documents.manage') === true
            || $user?->hasPermission('underwriters.manage') === true
            || $user?->hasPermission('products.configure') === true;
    }

    /**
     * @return array{name: string, category: string, effective_on: ?string, effective_until: ?string, status?: string}
     */
    private function attributes(Request $request, bool $requiresFile): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:180'],
            'category' => ['required', Rule::in(array_keys(ProviderSchemeDocument::CATEGORIES))],
            'effective_on' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_on'],
        ];

        if ($requiresFile) {
            $rules['file'] = ['required', 'file', 'max:20480', function (string $attribute, mixed $value, Closure $fail): void {
                if (! $value instanceof UploadedFile) {
                    $fail('Choose a PDF, Word document, text file, or image.');

                    return;
                }

                $extension = strtolower($value->getClientOriginalExtension());

                if (! in_array($extension, ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'txt'], true)) {
                    $fail('Upload a PDF, Word document, text file, or image.');
                }
            }];
        } else {
            $rules['status'] = ['required', Rule::in([RecordStatus::Active->value, RecordStatus::Inactive->value])];
        }

        $validated = $request->validate($rules, [
            'file.required' => 'Choose the file to upload.',
            'file.max' => 'That file is larger than 20MB.',
        ]);
        $attributes = [
            'name' => $validated['name'],
            'category' => $validated['category'],
            'effective_on' => $validated['effective_on'] ?? null,
            'effective_until' => $validated['effective_until'] ?? null,
        ];

        if (! $requiresFile) {
            $attributes['status'] = $validated['status'];
        }

        return $attributes;
    }

    /**
     * @return array{name: string, category: string, effective_on: ?string, effective_until: ?string, status: string}
     */
    private function snapshot(ProviderSchemeDocument $document): array
    {
        return [
            'name' => $document->name,
            'category' => $document->category,
            'effective_on' => $document->effective_on?->toDateString(),
            'effective_until' => $document->effective_until?->toDateString(),
            'status' => $document->status->value,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function audit(ProviderScheme $scheme, string $action, string $summary, ?array $before, ?array $after): void
    {
        BrokerSchemeAudit::query()->create([
            'brand_id' => $scheme->brand_id,
            'provider_scheme_id' => $scheme->id,
            'user_id' => auth()->id(),
            'action' => $action,
            'summary' => $summary,
            'before' => $before,
            'after' => $after,
        ]);
    }

    private function back(Request $request, ProviderScheme $scheme): RedirectResponse
    {
        return redirect()->route('documents.insurers.show', array_filter([
            'providerScheme' => $scheme,
            ...$this->returnQuery($request),
        ], fn (mixed $value): bool => filled($value)));
    }

    /**
     * @return array<string, mixed>
     */
    private function returnQuery(Request $request): array
    {
        return array_filter(
            $request->only(['q', 'state', 'per_page', 'page']),
            fn (mixed $value): bool => filled($value),
        );
    }

    private function guardUpload(Request $request): void
    {
        $upload = $request->file('file');

        if ($upload instanceof UploadedFile && ! $upload->isValid() && $upload->getError() === UPLOAD_ERR_INI_SIZE) {
            $limit = ini_get('upload_max_filesize');
            $limit = is_string($limit) && $limit !== '' ? $limit : '2M';

            throw ValidationException::withMessages([
                'file' => "That file is larger than this server can accept ({$limit}).",
            ]);
        }
    }
}

<?php

namespace App\Services\Underwriting;

use App\Enums\RecordStatus;
use App\Models\Document;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerSchemeDocument;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InsurerDocumentSelection
{
    /**
     * Active documents for this scheme, brand and product. A document for another product is omitted.
     *
     * @return Collection<int, InsurerSchemeDocument>
     */
    public function candidates(InsurerMatrixEntry $entry, string $productCode): Collection
    {
        return $entry->schemeDocuments()
            ->where('status', RecordStatus::Active)
            ->where(function ($query) use ($productCode): void {
                $query->whereNull('product_code')->orWhere('product_code', $productCode);
            })
            ->orderBy('category')
            ->orderBy('name')
            ->get();
    }

    /**
     * Store only the documents the user chose. Other active documents are left unattached.
     *
     * @param  array<int, string>  $documentIds
     * @return Collection<int, Document>
     */
    public function choose(Quotation $quotation, InsurerMatrixEntry $entry, array $documentIds, User $user): Collection
    {
        $productCode = (string) $quotation->product?->code;

        if ($entry->brand_id !== $quotation->brand_id || $entry->product_code !== $productCode) {
            throw ValidationException::withMessages([
                'document_ids' => 'Choose documents from this brand and product.',
            ]);
        }

        $ids = array_values(array_unique($documentIds));
        $chosen = $this->candidates($entry, $productCode)->whereIn('id', $ids)->values();

        if ($chosen->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'document_ids' => 'Choose active documents for this scheme and product.',
            ]);
        }

        return $chosen->map(fn (InsurerSchemeDocument $source): Document => $this->copyOntoQuotation($source, $quotation, $user));
    }

    /**
     * Active All Sport Private Car schemes that have a document an agent can choose.
     *
     * @return Collection<int, InsurerMatrixEntry>
     */
    public function available(Quotation $quotation): Collection
    {
        if ($quotation->brand?->code !== 'HBR' || $quotation->product?->code !== 'private_car') {
            return collect();
        }

        return InsurerMatrixEntry::query()
            ->where('brand_id', $quotation->brand_id)
            ->where('product_code', 'private_car')
            ->where('status', RecordStatus::Active)
            ->orderBy('name')
            ->with(['schemeDocuments' => function ($query): void {
                $query->where('status', RecordStatus::Active)
                    ->where(function ($query): void {
                        $query->whereNull('product_code')->orWhere('product_code', 'private_car');
                    })
                    ->orderBy('category')
                    ->orderBy('name');
            }])
            ->get()
            ->filter(fn (InsurerMatrixEntry $entry): bool => $entry->schemeDocuments->isNotEmpty())
            ->values();
    }

    /**
     * @return array{schemes: Collection<int, InsurerMatrixEntry>, issued: Collection<int, Document>}
     */
    public function present(Quotation $quotation): array
    {
        return [
            'schemes' => $this->available($quotation),
            'issued' => $quotation->documents()->latest()->get(),
        ];
    }

    /**
     * Copy only the chosen documents onto the quotation. A document for another scheme, brand, or product is refused.
     *
     * @param  array<int, string>  $documentIds
     * @return Collection<int, Document>
     */
    public function issue(Quotation $quotation, array $documentIds, User $user): Collection
    {
        $candidates = $this->available($quotation)
            ->flatMap(fn (InsurerMatrixEntry $entry) => $entry->schemeDocuments)
            ->keyBy('id');
        $ids = array_values(array_unique($documentIds));
        $chosen = $candidates->only($ids);

        if ($ids === [] || $chosen->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'document_ids' => 'Choose an active document for this All Sport Private Car quotation.',
            ]);
        }

        return collect($ids)->map(function (string $id) use ($chosen, $quotation, $user): Document {
            $source = $chosen->get($id);

            if (! $source instanceof InsurerSchemeDocument) {
                throw ValidationException::withMessages([
                    'document_ids' => 'Choose an active document for this All Sport Private Car quotation.',
                ]);
            }

            return $this->copyOntoQuotation($source, $quotation, $user);
        });
    }

    public function retainCopy(InsurerSchemeDocument $source, Quotation $quotation, User $user): Document
    {
        return $this->copyOntoQuotation($source, $quotation, $user);
    }

    private function copyOntoQuotation(InsurerSchemeDocument $source, Quotation $quotation, User $user): Document
    {
        $destination = 'documents/'.$quotation->brand_id.'/'.Str::ulid().'-'.basename($source->path);
        Storage::disk($source->disk)->copy($source->path, $destination);
        $name = $source->name;

        if (filled($source->version)) {
            $name .= ' (version '.$source->version.')';
        }

        return Document::query()->create([
            'brand_id' => $quotation->brand_id,
            'customer_id' => $quotation->customer_id,
            'quotation_id' => $quotation->id,
            'insurer_matrix_entry_id' => $source->insurer_matrix_entry_id,
            'insurer_scheme_document_id' => $source->id,
            'source_version' => $source->version,
            'uploaded_by' => $user->id,
            'name' => $name,
            'disk' => $source->disk,
            'path' => $destination,
            'mime' => $source->mime,
            'size' => $source->size,
        ]);
    }
}

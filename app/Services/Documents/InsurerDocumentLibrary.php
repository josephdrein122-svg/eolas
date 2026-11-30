<?php

namespace App\Services\Documents;

use App\Enums\RecordStatus;
use App\Models\InsurancePolicy;
use App\Models\ProviderScheme;
use App\Models\ProviderSchemeDocument;
use App\Models\Quotation;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

class InsurerDocumentLibrary
{
    /**
     * The active document of this type whose dates cover the day. A blank end date stays in force.
     * When more than one covers the day, the latest start date is used.
     */
    public function inForce(ProviderScheme $scheme, string $category, CarbonInterface $on): ?ProviderSchemeDocument
    {
        $documents = $scheme->relationLoaded('documents')
            ? $scheme->documents
            : $scheme->documents()->get();

        return $documents
            ->filter(fn (ProviderSchemeDocument $document): bool => $document->category === $category
                && $document->status === RecordStatus::Active
                && $document->covers($on))
            ->sortByDesc(fn (ProviderSchemeDocument $document): int => $document->effective_on?->getTimestamp() ?? 0)
            ->first();
    }

    public function readExcerpt(UploadedFile $file): ?string
    {
        $raw = $file->get();
        $mime = (string) $file->getMimeType();
        $text = str_starts_with($mime, 'text/') ? $raw : $this->pdfLiterals($raw);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        if (mb_strlen($text) < 20) {
            return null;
        }

        return mb_substr($text, 0, 4000);
    }

    /**
     * Wording and IPID that were in force on the purchase or selection date.
     *
     * @return list<string>
     */
    public function guidanceFor(Quotation $quotation, ?InsurancePolicy $policy = null): array
    {
        $selection = $quotation->selections()->whereNull('superseded_at')->latest('selected_at')->first();
        $option = $selection?->option;
        $response = is_array($option?->response_data) ? $option->response_data : [];
        $code = trim((string) ($response['scheme_id'] ?? ''));

        if ($code === '') {
            $code = trim((string) ($response['scheme'] ?? $option?->scheme?->code ?? ''));
        }

        if ($code === '') {
            return [];
        }

        $scheme = ProviderScheme::query()
            ->where('brand_id', $quotation->brand_id)
            ->where('product_code', $quotation->product?->code)
            ->where('scheme_code', $code)
            ->with('documents')
            ->first();

        if (! $scheme instanceof ProviderScheme) {
            return [];
        }

        $on = $policy?->inception_date ?? $selection->selected_at ?? $quotation->created_at;
        $lines = [];

        foreach (['wording' => 'Policy wording', 'ipid' => 'IPID'] as $category => $label) {
            $document = $this->inForce($scheme, $category, $on);

            if (! $document instanceof ProviderSchemeDocument) {
                continue;
            }

            $lines[] = filled($document->excerpt)
                ? $label.' in force on '.$on->format('d/m/Y').' ('.$document->windowLabel().', '.$document->name.'): '.$document->excerpt
                : $label.' '.$document->name.' is stored for '.$document->windowLabel().'. Its text has not been read, so do not describe cover from it.';
        }

        return $lines;
    }

    /**
     * @param  Collection<int, ProviderSchemeDocument>  $documents
     */
    public function ready(Collection $documents, string $category, CarbonInterface $on): bool
    {
        return $documents->contains(fn (ProviderSchemeDocument $document): bool => $document->category === $category
            && $document->status === RecordStatus::Active
            && $document->covers($on));
    }

    private function pdfLiterals(string $binary): string
    {
        if (! str_contains($binary, '%PDF')) {
            return '';
        }

        preg_match_all('/\((?:\\\\.|[^\\\\)]){8,}\)/s', $binary, $matches);
        $parts = [];

        foreach ($matches[0] as $literal) {
            $value = stripcslashes(substr($literal, 1, -1));

            if (preg_match('/[A-Za-z]{4,}/', $value) === 1) {
                $parts[] = $value;
            }
        }

        return implode(' ', $parts);
    }
}

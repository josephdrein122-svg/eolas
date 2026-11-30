<?php

namespace App\Services\Documents;

use App\Models\CoverStatement;
use App\Models\InsurerQuoteOption;
use App\Models\ProviderScheme;
use App\Models\ProviderSchemeDocument;
use App\Models\Quotation;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Support\Money;
use Illuminate\Support\Collection;

class CoverComparison
{
    public function __construct(
        private InsurerDocumentLibrary $library,
        private QuotedCustomerPrice $prices,
    ) {}

    /**
     * @param  list<string>  $optionIds
     * @return list<array<string, mixed>>
     */
    public function compare(Quotation $quotation, array $optionIds): array
    {
        $options = InsurerQuoteOption::query()
            ->whereIn('id', $optionIds)
            ->where('quote_version_id', $quotation->latestVersion?->id)
            ->get();

        if ($options->count() >= 2) {
            $this->prices->prepare($options);
        }

        return $options->map(fn (InsurerQuoteOption $option): array => $this->column($quotation, $option))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function column(Quotation $quotation, InsurerQuoteOption $option): array
    {
        $schemeCode = trim((string) (data_get($option->response_data, 'scheme') ?: $option->scheme?->code));
        $insurer = trim((string) (data_get($option->response_data, 'insurer_name') ?: $option->insurer?->name ?: 'Not recorded'));
        $shown = $this->prices->display($option);
        $recorded = Money::of($option->total);
        $customer = $recorded === null ? null : ($shown['amount'] ?? $recorded);
        $schemes = ProviderScheme::query()
            ->where('brand_id', $quotation->brand_id)
            ->where('product_code', $quotation->product?->code)
            ->where('scheme_code', $schemeCode)
            ->with('documents')
            ->get();
        $on = $option->quoted_at ?? now();
        $scheme = $schemes->first(fn (ProviderScheme $candidate): bool => $this->library->inForce($candidate, 'wording', $on) instanceof ProviderSchemeDocument)
            ?? $schemes->first();
        $document = $scheme instanceof ProviderScheme
            ? $this->library->inForce($scheme, 'wording', $option->quoted_at ?? now())
            : null;
        $statements = $document instanceof ProviderSchemeDocument
            ? $document->coverStatements()->where('review_status', 'approved')->get()
            : new Collection;

        return [
            'option_id' => $option->id,
            'insurer' => $insurer,
            'scheme' => $schemeCode !== '' ? $schemeCode : 'Not recorded',
            'customer_price' => Money::format($customer),
            'price_label' => 'Recorded quotation price',
            'compulsory_excess' => Money::format(Money::of($option->compulsory_excess)),
            'voluntary_excess' => Money::format(Money::of($option->voluntary_excess)),
            'total_excess' => Money::format(Money::of($option->excess)),
            'document' => $document instanceof ProviderSchemeDocument ? [
                'name' => $document->name,
                'window' => $document->windowLabel(),
                'url' => route('documents.insurers.download', [$scheme, $document]),
                'text_read' => filled($document->excerpt),
            ] : null,
            'documentation' => $this->documentation($document),
            'features' => $this->features($statements),
            'limitations' => 'A feature is verified only after an authorised reviewer approves a statement taken from the wording that was in force. An unapproved extraction is not shown as cover. This is not an insurer guarantee.',
        ];
    }

    private function documentation(?ProviderSchemeDocument $document): string
    {
        if (! $document instanceof ProviderSchemeDocument) {
            return 'No wording is stored for this scheme.';
        }

        if (! filled($document->excerpt)) {
            return 'A document is stored, but its text has not been read. Cover is not verified.';
        }

        return 'Wording stored. Only reviewer-approved statements are shown as verified.';
    }

    /**
     * @param  Collection<int, CoverStatement>  $statements
     * @return list<array{feature: string, verdict: string, statement: string, source: string}>
     */
    private function features(Collection $statements): array
    {
        $rows = [];

        foreach (CoverExtractor::FEATURES as $feature => $label) {
            $statement = $statements->firstWhere('feature', $feature);

            if (! $statement instanceof CoverStatement) {
                $rows[] = [
                    'feature' => $label,
                    'verdict' => 'not_verified',
                    'statement' => 'Not verified from the available documentation.',
                    'source' => '',
                ];

                continue;
            }

            $rows[] = [
                'feature' => $label,
                'verdict' => $statement->verdict,
                'statement' => $statement->statement,
                'source' => $statement->source_label,
            ];
        }

        return $rows;
    }
}

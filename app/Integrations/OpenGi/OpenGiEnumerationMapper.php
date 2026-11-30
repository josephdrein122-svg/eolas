<?php

namespace App\Integrations\OpenGi;

use App\Integrations\Nvt\NvtClient;
use App\Models\HostedQuoteList;
use App\Models\HostedQuoteValue;
use App\Models\Quotation;
use App\Models\Scopes\BrandScope;
use Illuminate\Support\Facades\Cache;

/**
 * Translates a saved risk answer into an Open GI value-table code.
 * NVT codes stay on the NVT request. They are not written into create-apm.
 */
class OpenGiEnumerationMapper
{
    /**
     * Words that do not distinguish one licensing authority from another.
     * The remaining place name is used only when it matches exactly one QRCA row.
     *
     * @var list<string>
     */
    private const AUTHORITY_WORDS = [
        'borough',
        'city',
        'county',
        'district',
        'metropolitan',
        'unitary',
        'council',
        'authority',
        'licensing',
        'of',
        'the',
        'and',
    ];

    /** @var array<string, array{list: ?HostedQuoteList, rows: list<array{vt: string, vt_code: string, description: string, descriptions: list<string>}>}> */
    private array $storedLists = [];

    public function __construct(private NvtClient $nvt, private OpenGiConfirmedLists $confirmed) {}

    /**
     * @return array{code: string, note: string, error: string}
     */
    public function resolve(Quotation $quotation, string $listName, string $value, ?string $nvtType, string $label, bool $allowProviderLookup = true, bool $exact = false, bool $brandOnly = false): array
    {
        $empty = [
            'code' => '',
            'note' => '',
            'error' => '',
            'description' => '',
            'source' => '',
            'status' => '',
            'options' => [],
        ];

        if ($value === '') {
            return $empty;
        }

        $stored = $this->stored($quotation, $listName, $brandOnly);
        $rows = $stored['rows'];
        $source = $this->sourceLabel($stored['list'], $listName, $brandOnly, $quotation);

        if ($rows === []) {
            $rows = array_map(fn (array $row): array => [
                'vt' => '',
                'vt_code' => $row['vt_code'],
                'description' => $row['description'],
                'descriptions' => [$row['description']],
            ], $this->confirmed->rows($listName));
            $source = $rows === [] ? $source : 'Confirmed '.$listName.' list returned without a broker reference';
        }
        $nvtDescription = $nvtType === null ? null : $this->nvtDescription($nvtType, $value, $allowProviderLookup);
        $labels = $this->labels($value, $nvtDescription);
        $matches = $this->descriptions($rows, $labels, $listName === 'QRCA', $exact);

        if ($matches === [] && $nvtType === null) {
            $matches = $this->codes($rows, $value);
        }

        if ($matches === []) {
            $alias = $this->confirmed->alias($listName, $nvtDescription ?? $value);
            $matches = array_values(array_filter(
                $rows,
                fn (array $row): bool => $alias !== null && $row['vt_code'] === $alias,
            ));
            if ($matches !== []) {
                $source .= '. Semantic alias';
            }
        }

        $phrase = $this->phrase($label);
        $saved = $nvtDescription !== null && strcasecmp($value, $nvtDescription) !== 0
            ? $value.' ('.$nvtDescription.')'
            : $value;
        $options = array_map(fn (array $row): array => [
            'code' => $row['vt_code'],
            'description' => $row['description'],
        ], $rows);

        if (count($matches) !== 1) {
            $status = $rows === [] ? 'List not stored' : (count($matches) > 1 ? 'More than one match' : 'No exact match');
            $reason = $rows === []
                ? 'The Open GI '.$listName.' list is not stored'.($brandOnly ? ' for this brand' : '').'.'
                : (count($matches) > 1
                    ? 'More than one '.$listName.' description matched.'
                    : 'No '.$listName.' description matched exactly.');

            return [
                'code' => '',
                'note' => $label.' is saved as '.$saved.'. '.$reason.' It was not written.',
                'error' => 'The selected '.$phrase.' could not be matched to an Open GI '.$phrase.'.',
                'description' => '',
                'source' => $source,
                'status' => $status,
                'options' => $options,
            ];
        }

        $match = $matches[0];
        $note = $label.' uses Open GI code '.$match['vt_code'].' ('.$listName.')';

        if ($nvtDescription !== null) {
            $note .= ' for '.$nvtDescription;
        } else {
            $note .= ' for '.$match['description'];
        }

        if ($nvtDescription !== null && strcasecmp($value, $nvtDescription) !== 0) {
            $note .= '. The saved NVT code is '.$value;
        }

        return [
            'code' => $match['vt_code'],
            'note' => $note.'.',
            'error' => '',
            'description' => $match['description'],
            'source' => $source,
            'status' => 'Matched',
            'options' => [],
        ];
    }

    /**
     * @return array{list: ?HostedQuoteList, rows: list<array{vt: string, vt_code: string, description: string, descriptions: list<string>}>}
     */
    private function stored(Quotation $quotation, string $listName, bool $brandOnly): array
    {
        $key = $quotation->getKey().'|'.$listName.'|'.($brandOnly ? '1' : '0');

        if (array_key_exists($key, $this->storedLists)) {
            return $this->storedLists[$key];
        }

        $lists = HostedQuoteList::query()
            ->withoutGlobalScope(BrandScope::class)
            ->where('list_name', $listName)
            ->where('fetch_status', 'success')
            ->get();

        if ($lists->isEmpty()) {
            $lists = HostedQuoteList::query()
                ->withoutGlobalScope(BrandScope::class)
                ->where('fetch_status', 'success')
                ->get()
                ->filter(function (HostedQuoteList $candidate) use ($listName): bool {
                    $metadata = is_array($candidate->metadata) ? $candidate->metadata : [];

                    return strcasecmp((string) ($metadata['ogi_list_name'] ?? ''), $listName) === 0
                        || strcasecmp((string) ($metadata['returned_list_name'] ?? ''), $listName) === 0;
                })
                ->values();
        }

        if ($brandOnly) {
            $lists = $lists->filter(fn (HostedQuoteList $candidate): bool => $candidate->brand_id === $quotation->brand_id)->values();
        }

        $list = $lists->first(fn (HostedQuoteList $candidate): bool => $candidate->brand_id === $quotation->brand_id && $candidate->source === 'provider')
            ?? $lists->firstWhere('brand_id', $quotation->brand_id)
            ?? ($brandOnly ? null : $lists->first(fn (HostedQuoteList $candidate): bool => $candidate->source === 'provider'))
            ?? ($brandOnly ? null : $lists->first(fn (HostedQuoteList $candidate): bool => HostedQuoteValue::query()->where('hosted_quote_list_id', $candidate->id)->exists()));

        if (! $list instanceof HostedQuoteList) {
            return $this->storedLists[$key] = ['list' => null, 'rows' => []];
        }

        $rows = [];

        foreach (HostedQuoteValue::query()->where('hosted_quote_list_id', $list->id)->where('status', 'active')->get() as $value) {
            $code = trim((string) $value->vt_code);
            $description = trim((string) ($value->vt_description ?: $value->abi_description));

            if ($code === '' || $description === '') {
                continue;
            }

            $descriptions = array_values(array_unique(array_filter([
                trim((string) $value->vt_description),
                trim((string) $value->abi_description),
            ])));

            $rows[] = [
                'vt' => trim((string) $value->vt),
                'vt_code' => $code,
                'description' => $descriptions[0] ?? $description,
                'descriptions' => $descriptions === [] ? [$description] : $descriptions,
            ];
        }

        return $this->storedLists[$key] = ['list' => $list, 'rows' => $rows];
    }

    private function sourceLabel(?HostedQuoteList $list, string $listName, bool $brandOnly, Quotation $quotation): string
    {
        if (! $list instanceof HostedQuoteList) {
            return 'No '.$listName.' list is stored'.($brandOnly ? ' for this brand' : '');
        }

        $owner = $list->brand_id === $quotation->brand_id ? ' for this brand' : '';

        return trim($list->source.' list '.$list->list_name.$owner);
    }

    private function nvtDescription(string $type, string $value, bool $allowProviderLookup = true): ?string
    {
        foreach ($this->nvtItems($type, $allowProviderLookup) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $code = trim((string) ($item['code'] ?? ''));
            $description = trim((string) ($item['description'] ?? ''));

            if ($description !== '' && (strcasecmp($value, $code) === 0 || strcasecmp($value, $description) === 0)) {
                return $description;
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function nvtItems(string $type, bool $allowProviderLookup = true): array
    {
        $cached = Cache::get($this->nvt->enumerationCacheKey($type));

        if (is_array($cached) && ($cached['enumerations'] ?? []) !== []) {
            return array_values(array_filter($cached['enumerations'], is_array(...)));
        }

        if (! $allowProviderLookup || app()->runningUnitTests()) {
            return [];
        }

        $result = $this->nvt->enumeration($type);
        $items = $result['enumerations'] ?? [];

        return is_array($items) ? array_values(array_filter($items, is_array(...))) : [];
    }

    /**
     * @return list<string>
     */
    private function labels(string $saved, ?string $nvtDescription): array
    {
        $sources = [$nvtDescription ?? $saved];
        $lower = strtolower($saved);

        if ($nvtDescription === null && in_array($lower, ['yes', 'y'], true)) {
            $sources[] = 'Yes';
        }

        if ($nvtDescription === null && in_array($lower, ['no', 'n'], true)) {
            $sources[] = 'No';
        }

        $labels = [];

        foreach ($sources as $source) {
            $labels[] = $source;

            foreach (preg_split('/\s*\/\s*/', $source) ?: [] as $part) {
                $part = trim((string) $part);

                if ($part !== '' && strcasecmp($part, $source) !== 0) {
                    $labels[] = $part;
                }
            }
        }

        return $labels;
    }

    /**
     * @param  list<array{vt: string, vt_code: string, description: string, descriptions?: list<string>}>  $rows
     * @param  list<string>  $labels
     * @return list<array{vt: string, vt_code: string, description: string, descriptions?: list<string>}>
     */
    private function descriptions(array $rows, array $labels, bool $licensingAuthority, bool $requireExact = false): array
    {
        $exact = [];
        $places = [];
        $prefixes = [];

        foreach ($rows as $row) {
            foreach ($row['descriptions'] ?? [$row['description']] as $description) {
                foreach ($labels as $label) {
                    $candidate = $this->normalise($label);
                    $stored = $this->normalise($description);

                    if ($candidate !== '' && $candidate === $stored) {
                        $exact[$row['vt_code']] = $row;
                    }

                    if (strlen($stored) >= 6 && $candidate !== '' && str_starts_with($candidate, $stored.' ')) {
                        $prefixes[$row['vt_code']] = $row;
                    }

                    if ($licensingAuthority && $this->place($label) !== '' && $this->place($label) === $this->place($description)) {
                        $places[$row['vt_code']] = $row;
                    }
                }
            }
        }

        if ($exact !== [] || $requireExact) {
            return array_values($exact);
        }

        if ($places !== []) {
            return array_values($places);
        }

        return array_values($prefixes);
    }

    /**
     * A saved Open GI code, used when the answer did not come from an NVT list.
     *
     * @param  list<array{vt: string, vt_code: string, description: string}>  $rows
     * @return list<array{vt: string, vt_code: string, description: string}>
     */
    private function codes(array $rows, string $value): array
    {
        $matches = [];

        foreach ($rows as $row) {
            if (strcasecmp($row['vt_code'], $value) === 0 || ($row['vt'] !== '' && strcasecmp($row['vt'], $value) === 0)) {
                $matches[$row['vt_code']] = $row;
            }
        }

        return array_values($matches);
    }

    private function normalise(string $value): string
    {
        $value = mb_strtolower($value);
        $value = str_replace('&', ' and ', $value);
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return trim($value);
    }

    private function place(string $value): string
    {
        $value = mb_strtolower($value);
        $value = str_replace('&', ' and ', $value);
        $value = preg_replace('/\b[a-z]{1,2}\d[a-z\d]?\s*\d[a-z]{2}\b/', ' ', $value) ?? $value;
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? $value;
        $words = preg_split('/\s+/', trim($value)) ?: [];
        $kept = array_values(array_filter(
            $words,
            fn (string $word): bool => ! in_array($word, self::AUTHORITY_WORDS, true),
        ));

        return implode(' ', $kept);
    }

    private function phrase(string $label): string
    {
        return match ($label) {
            'Licensing authority' => 'licensing authority',
            'Registered owner' => 'registered owner',
            'Registered keeper' => 'registered keeper',
            'Title' => 'title',
            'Gender' => 'gender',
            'Marital status' => 'marital status',
            'No-claims type' => 'no-claims bonus type',
            'No-claims protection' => 'no-claims bonus protection',
            default => strtolower($label),
        };
    }
}

<?php

namespace App\Support;

use App\Models\Quotation;
use App\Models\UnderwriterContact;
use Illuminate\Support\Collection;

class AllSportMarkets
{
    public function applies(?Quotation $quotation): bool
    {
        $quotation?->loadMissing('brand');

        return in_array((string) $quotation?->brand?->code, config('underwriters.direct_email_brands', []), true);
    }

    /**
     * @param  Collection<int, UnderwriterContact>  $contacts
     * @return list<array{market: string, contact: ?UnderwriterContact, email: string, selectable: bool}>
     */
    public function choices(Collection $contacts): array
    {
        $chosen = [];

        foreach ($contacts as $contact) {
            $canonical = $this->canonical((string) $contact->organisation?->name);

            if ($canonical === null) {
                continue;
            }

            $email = trim((string) $contact->email);
            $exact = strcasecmp((string) $contact->organisation?->name, $canonical) === 0;
            $current = $chosen[$canonical] ?? null;

            if ($current === null || ($exact && $email !== '' && ($current['email'] === '' || $current['exact'] !== true))) {
                $chosen[$canonical] = [
                    'contact' => $contact,
                    'email' => $email,
                    'exact' => $exact,
                ];
            }
        }

        $choices = [];

        foreach (config('underwriters.all_sport.markets', []) as $market) {
            $row = $chosen[$market] ?? null;
            $email = (string) ($row['email'] ?? '');
            $choices[] = [
                'market' => $market,
                'contact' => $row['contact'] ?? null,
                'email' => $email,
                'selectable' => $row !== null && $email !== '',
            ];
        }

        return $choices;
    }

    public function resolve(string $name): ?string
    {
        return $this->canonical($name);
    }

    public function excluded(string $name): bool
    {
        return $this->canonical($name) === null
            && in_array(strtolower(trim($name)), array_map(strtolower(...), config('underwriters.all_sport.excluded', [])), true);
    }

    private function canonical(string $name): ?string
    {
        $lower = strtolower(trim($name));

        if ($lower === '' || in_array($lower, array_map(strtolower(...), config('underwriters.all_sport.excluded', [])), true)) {
            return null;
        }

        foreach (config('underwriters.all_sport.markets', []) as $market) {
            if (strcasecmp($market, $name) === 0) {
                return $market;
            }
        }

        $alias = config('underwriters.all_sport.aliases.'.$lower);

        return is_string($alias) ? $alias : null;
    }
}

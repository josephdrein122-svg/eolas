<?php

namespace App\Services\Customers;

use App\Models\Customer;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class DuplicateCustomerDetector
{
    /**
     * Find possible duplicates inside one brand.
     *
     * A match is a warning for a person to review. Records are never merged automatically.
     *
     * @param  array<string, mixed>  $attributes
     * @return Collection<int, array{customer: Customer, score: int, reasons: list<string>}>
     */
    public function find(string $brandId, array $attributes, ?string $ignoreId = null): Collection
    {
        /** @var array<string, array{customer: Customer, score: int, reasons: list<string>}> $matches */
        $matches = [];

        $remember = function (Customer $customer, int $weight, string $reason) use (&$matches, $ignoreId): void {
            if ($ignoreId !== null && $customer->id === $ignoreId) {
                return;
            }

            if (! isset($matches[$customer->id])) {
                $matches[$customer->id] = [
                    'customer' => $customer,
                    'score' => 0,
                    'reasons' => [],
                ];
            }

            $matches[$customer->id]['score'] += $weight;
            $matches[$customer->id]['reasons'][] = $reason;
        };

        $base = Customer::withoutGlobalScopes()->where('brand_id', $brandId);

        $email = Str::lower(trim((string) ($attributes['email'] ?? '')));
        if ($email !== '') {
            $base->clone()
                ->whereRaw('LOWER(email) = ?', [$email])
                ->get()
                ->each(fn (Customer $customer) => $remember($customer, (int) config('eolas.duplicate_rules.email'), 'Email address matches'));
        }

        $companyNumber = Str::upper(preg_replace('/\s+/', '', (string) ($attributes['company_number'] ?? '')) ?? '');
        if ($companyNumber !== '') {
            $base->clone()
                ->whereRaw("UPPER(REPLACE(company_number, ' ', '')) = ?", [$companyNumber])
                ->get()
                ->each(fn (Customer $customer) => $remember($customer, (int) config('eolas.duplicate_rules.company_number'), 'Company number matches'));
        }

        foreach (['mobile' => 'Mobile number matches', 'phone' => 'Telephone number matches'] as $field => $reason) {
            $digits = $this->digits((string) ($attributes[$field] ?? ''));
            if ($digits === '') {
                continue;
            }

            $base->clone()
                ->whereNotNull($field)
                ->get()
                ->filter(fn (Customer $customer): bool => $this->digits((string) $customer->{$field}) === $digits)
                ->each(fn (Customer $customer) => $remember($customer, (int) config('eolas.duplicate_rules.'.$field), $reason));
        }

        $lastName = Str::lower(trim((string) ($attributes['last_name'] ?? '')));
        $postcode = Str::upper(str_replace(' ', '', (string) ($attributes['postcode'] ?? '')));
        if ($lastName !== '' && $postcode !== '') {
            $base->clone()
                ->whereRaw('LOWER(last_name) = ?', [$lastName])
                ->whereHas('addresses', function ($query) use ($postcode): void {
                    $query->whereRaw("UPPER(REPLACE(postcode, ' ', '')) = ?", [$postcode]);
                })
                ->get()
                ->each(fn (Customer $customer) => $remember($customer, (int) config('eolas.duplicate_rules.last_name_postcode'), 'Surname and postcode match'));
        }

        $threshold = (int) config('eolas.duplicate_threshold');

        return collect($matches)
            ->filter(fn (array $match): bool => $match['score'] >= $threshold)
            ->sortByDesc('score')
            ->values();
    }

    private function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }
}

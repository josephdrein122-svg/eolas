<?php

namespace App\Services\Ingestion;

use App\Enums\CustomerStatus;
use App\Enums\CustomerType;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\CustomerMatchCandidate;
use App\Services\ActivityRecorder;
use App\Services\Customers\DuplicateCustomerDetector;
use App\Services\ReferenceGenerator;
use Illuminate\Support\Str;

class IngestionCustomerResolver
{
    public function __construct(
        private DuplicateCustomerDetector $duplicates,
        private ReferenceGenerator $references,
        private ActivityRecorder $activity,
    ) {}

    /**
     * A customer is reused only when company number matches, or email, date of
     * birth and postcode all match the same record. A shared email or name is
     * recorded for review and left as a separate customer.
     *
     * @param  array<string, mixed>  $incoming
     * @return array{customer: Customer, created: bool, review: bool}
     */
    public function resolve(Brand $brand, array $incoming): array
    {
        $attributes = $this->attributes($incoming);
        $confident = $this->confidentMatch($brand, $attributes);

        if ($confident instanceof Customer) {
            return ['customer' => $confident, 'created' => false, 'review' => false];
        }

        $matches = $this->duplicates->find($brand->id, $attributes);
        $customer = Customer::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'type' => CustomerType::Individual,
            'reference' => $this->references->next($brand, 'customer', 'CUS'),
            'status' => CustomerStatus::Active,
            'title' => $attributes['title'],
            'first_name' => $attributes['first_name'],
            'last_name' => $attributes['last_name'],
            'display_name' => $this->displayName($attributes),
            'email' => $attributes['email'],
            'phone' => $attributes['phone'],
            'date_of_birth' => $attributes['date_of_birth'],
        ]);

        $address = is_array($incoming['address'] ?? null) ? $incoming['address'] : [];
        $line = InboundValues::text($address['line_1'] ?? null);

        if ($line !== null) {
            $customer->addresses()->create([
                'type' => 'correspondence',
                'line_1' => $line,
                'line_2' => InboundValues::text($address['line_2'] ?? null),
                'city' => InboundValues::text($address['city'] ?? null),
                'postcode' => InboundValues::text($address['postcode'] ?? null, 12),
                'country' => 'GB',
                'is_primary' => true,
            ]);
        }

        foreach ($matches as $match) {
            CustomerMatchCandidate::query()->create([
                'customer_id' => $customer->id,
                'matched_customer_id' => $match['customer']->id,
                'score' => $match['score'],
                'reasons' => $match['reasons'],
                'status' => 'open',
            ]);
        }

        $this->activity->record($customer, 'customer.imported', 'Customer recorded from a quotation.', $customer->id, [
            'reference' => $customer->reference,
            'possible_duplicates' => $matches->count(),
        ]);

        return ['customer' => $customer, 'created' => true, 'review' => $matches->isNotEmpty()];
    }

    /**
     * @param  array<string, mixed>  $incoming
     * @return array{title: ?string, first_name: ?string, last_name: ?string, email: ?string, phone: ?string, date_of_birth: ?string, postcode: ?string, company_number: ?string}
     */
    private function attributes(array $incoming): array
    {
        $address = is_array($incoming['address'] ?? null) ? $incoming['address'] : [];

        return [
            'title' => InboundValues::text($incoming['title'] ?? null, 20),
            'first_name' => InboundValues::text($incoming['first_name'] ?? null),
            'last_name' => InboundValues::text($incoming['last_name'] ?? null),
            'email' => InboundValues::text($incoming['email'] ?? null),
            'phone' => InboundValues::text($incoming['phone'] ?? null, 30),
            'date_of_birth' => InboundValues::date($incoming['date_of_birth'] ?? null),
            'postcode' => InboundValues::text($address['postcode'] ?? null, 12),
            'company_number' => InboundValues::text($incoming['company_number'] ?? null, 20),
        ];
    }

    /**
     * @param  array{title: ?string, first_name: ?string, last_name: ?string, email: ?string, phone: ?string, date_of_birth: ?string, postcode: ?string, company_number: ?string}  $attributes
     */
    private function confidentMatch(Brand $brand, array $attributes): ?Customer
    {
        if ($attributes['company_number'] !== null) {
            $companyNumber = Str::upper(str_replace(' ', '', $attributes['company_number']));
            $matches = Customer::withoutGlobalScopes()
                ->where('brand_id', $brand->id)
                ->whereRaw("UPPER(REPLACE(company_number, ' ', '')) = ?", [$companyNumber])
                ->get();

            if ($matches->count() === 1) {
                return $matches->first();
            }
        }

        $postcode = Str::upper(str_replace(' ', '', (string) $attributes['postcode']));

        if ($attributes['email'] === null || $attributes['date_of_birth'] === null || $postcode === '') {
            return null;
        }

        $matches = Customer::withoutGlobalScopes()
            ->where('brand_id', $brand->id)
            ->whereRaw('LOWER(email) = ?', [Str::lower($attributes['email'])])
            ->whereDate('date_of_birth', $attributes['date_of_birth'])
            ->whereHas('addresses', function ($query) use ($postcode): void {
                $query->whereRaw("UPPER(REPLACE(postcode, ' ', '')) = ?", [$postcode]);
            })
            ->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * @param  array{title: ?string, first_name: ?string, last_name: ?string}  $attributes
     */
    private function displayName(array $attributes): string
    {
        $name = trim(implode(' ', array_filter([
            $attributes['first_name'],
            $attributes['last_name'],
        ])));

        return $name !== '' ? $name : 'Imported customer';
    }
}

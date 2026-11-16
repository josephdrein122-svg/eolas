<?php

namespace App\Services\Customers;

use App\Enums\CustomerStatus;
use App\Enums\CustomerType;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerMatchCandidate;
use App\Models\CustomerNote;
use App\Models\CustomerRelationship;
use App\Models\InsuredRisk;
use App\Models\Property;
use App\Models\Vehicle;
use App\Services\ActivityRecorder;
use App\Services\ReferenceGenerator;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerService
{
    public function __construct(
        private DuplicateCustomerDetector $duplicates,
        private ReferenceGenerator $references,
        private ActivityRecorder $activity,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): CustomerWriteResult
    {
        $brand = $this->currentBrand();
        $matches = $this->duplicates->find($brand->id, $data);

        if ($matches->isNotEmpty() && ! (bool) ($data['confirm_not_duplicate'] ?? false)) {
            return new CustomerWriteResult(null, $matches, true);
        }

        $customer = DB::transaction(function () use ($data, $brand, $matches): Customer {
            $customer = Customer::query()->create([
                'brand_id' => $brand->id,
                'legal_entity_id' => $brand->legal_entity_id,
                'type' => $data['type'],
                'reference' => $this->references->next($brand, 'customer', 'CUS'),
                'status' => $data['status'] ?? CustomerStatus::Active,
                'title' => $data['title'] ?? null,
                'first_name' => $data['first_name'] ?? null,
                'middle_name' => $data['middle_name'] ?? null,
                'last_name' => $data['last_name'] ?? null,
                'organisation_name' => $data['organisation_name'] ?? null,
                'trading_name' => $data['trading_name'] ?? null,
                'company_number' => $data['company_number'] ?? null,
                'display_name' => $this->displayName($data),
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'mobile' => $data['mobile'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'preferred_contact' => $data['preferred_contact'] ?? null,
            ]);

            $this->storeAddress($customer, $data);

            foreach ($matches as $match) {
                CustomerMatchCandidate::query()->create([
                    'customer_id' => $customer->id,
                    'matched_customer_id' => $match['customer']->id,
                    'score' => $match['score'],
                    'reasons' => $match['reasons'],
                    'status' => 'confirmed_distinct',
                    'resolved_by' => auth()->id(),
                ]);
            }

            $this->activity->record($customer, 'customer.created', 'Customer record created.', $customer->id, [
                'reference' => $customer->reference,
                'type' => $customer->type->value,
            ]);

            return $customer;
        });

        return new CustomerWriteResult($customer, $matches, false);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Customer $customer, array $data): Customer
    {
        return DB::transaction(function () use ($customer, $data): Customer {
            $customer->fill([
                'type' => $data['type'],
                'status' => $data['status'] ?? $customer->status,
                'title' => $data['title'] ?? null,
                'first_name' => $data['first_name'] ?? null,
                'middle_name' => $data['middle_name'] ?? null,
                'last_name' => $data['last_name'] ?? null,
                'organisation_name' => $data['organisation_name'] ?? null,
                'trading_name' => $data['trading_name'] ?? null,
                'company_number' => $data['company_number'] ?? null,
                'display_name' => $this->displayName($data),
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'mobile' => $data['mobile'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'preferred_contact' => $data['preferred_contact'] ?? null,
            ])->save();

            $this->activity->record($customer, 'customer.updated', 'Customer record updated.', $customer->id);

            return $customer;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function addAddress(Customer $customer, array $data): CustomerAddress
    {
        return DB::transaction(function () use ($customer, $data): CustomerAddress {
            if (! empty($data['is_primary'])) {
                $customer->addresses()->update(['is_primary' => false]);
            }

            $address = $customer->addresses()->create([
                'type' => $data['type'] ?? 'correspondence',
                'line_1' => $data['line_1'],
                'line_2' => $data['line_2'] ?? null,
                'line_3' => $data['line_3'] ?? null,
                'city' => $data['city'] ?? null,
                'county' => $data['county'] ?? null,
                'postcode' => $data['postcode'] ?? null,
                'country' => $data['country'] ?? 'GB',
                'is_primary' => (bool) ($data['is_primary'] ?? false),
            ]);

            $this->activity->record($customer, 'customer.address_added', 'Address added.', $customer->id, [
                'postcode' => $address->postcode,
            ]);

            return $address;
        });
    }

    public function addNote(Customer $customer, string $body, bool $pinned = false): CustomerNote
    {
        return DB::transaction(function () use ($customer, $body, $pinned): CustomerNote {
            $note = $customer->notes()->create([
                'user_id' => auth()->id(),
                'body' => $body,
                'pinned' => $pinned,
            ]);

            $this->activity->record($note, 'customer.note_added', 'Note added.', $customer->id);

            return $note;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function linkPeople(Customer $organisation, array $data): CustomerRelationship
    {
        $individual = Customer::query()->findOrFail($data['individual_id']);

        if ($organisation->type !== CustomerType::Organisation || $individual->type !== CustomerType::Individual) {
            throw ValidationException::withMessages([
                'individual_id' => 'Link an individual person to an organisation.',
            ]);
        }

        if ($organisation->brand_id !== $individual->brand_id) {
            throw ValidationException::withMessages([
                'individual_id' => 'People can only be linked inside the same brand.',
            ]);
        }

        return DB::transaction(function () use ($organisation, $individual, $data): CustomerRelationship {
            $relationship = CustomerRelationship::query()->updateOrCreate(
                [
                    'organisation_id' => $organisation->id,
                    'individual_id' => $individual->id,
                    'relationship_type' => $data['relationship_type'],
                ],
                [
                    'job_title' => $data['job_title'] ?? null,
                    'is_primary_contact' => (bool) ($data['is_primary_contact'] ?? false),
                    'started_on' => $data['started_on'] ?? now()->toDateString(),
                ],
            );

            $this->activity->record(
                $relationship,
                'customer.linked',
                $individual->display_name.' linked to '.$organisation->display_name.'.',
                $organisation->id,
            );

            $this->activity->record(
                $relationship,
                'customer.linked',
                $individual->display_name.' linked to '.$organisation->display_name.'.',
                $individual->id,
            );

            return $relationship;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function addVehicle(Customer $customer, array $data): Vehicle
    {
        return DB::transaction(function () use ($customer, $data): Vehicle {
            $vehicle = $customer->vehicles()->create([
                'brand_id' => $customer->brand_id,
                'registration' => $data['registration'] ?? null,
                'make' => $data['make'] ?? null,
                'model' => $data['model'] ?? null,
                'year' => $data['year'] ?? null,
                'fuel' => $data['fuel'] ?? null,
                'value' => $data['value'] ?? null,
                'use' => $data['use'] ?? null,
                'data' => [],
                'status' => 'active',
            ]);

            InsuredRisk::query()->create([
                'brand_id' => $customer->brand_id,
                'customer_id' => $customer->id,
                'type' => 'vehicle',
                'label' => trim(($vehicle->registration ?: 'Vehicle').' '.($vehicle->make ?? '').' '.($vehicle->model ?? '')),
                'vehicle_id' => $vehicle->id,
                'data' => [],
                'status' => 'active',
            ]);

            $this->activity->record($vehicle, 'customer.vehicle_added', 'Vehicle added.', $customer->id, [
                'registration' => $vehicle->registration,
            ]);

            return $vehicle;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function addProperty(Customer $customer, array $data): Property
    {
        return DB::transaction(function () use ($customer, $data): Property {
            $property = $customer->properties()->create([
                'brand_id' => $customer->brand_id,
                'line_1' => $data['line_1'],
                'line_2' => $data['line_2'] ?? null,
                'city' => $data['city'] ?? null,
                'county' => $data['county'] ?? null,
                'postcode' => $data['postcode'] ?? null,
                'country' => $data['country'] ?? 'GB',
                'property_type' => $data['property_type'] ?? null,
                'rebuild_value' => $data['rebuild_value'] ?? null,
                'data' => [],
                'status' => 'active',
            ]);

            InsuredRisk::query()->create([
                'brand_id' => $customer->brand_id,
                'customer_id' => $customer->id,
                'type' => 'property',
                'label' => $property->line_1,
                'property_id' => $property->id,
                'data' => [],
                'status' => 'active',
            ]);

            $this->activity->record($property, 'customer.property_added', 'Property added.', $customer->id);

            return $property;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function storeAddress(Customer $customer, array $data): void
    {
        if (empty($data['line_1'])) {
            return;
        }

        $customer->addresses()->create([
            'type' => 'correspondence',
            'line_1' => $data['line_1'],
            'line_2' => $data['line_2'] ?? null,
            'city' => $data['city'] ?? null,
            'county' => $data['county'] ?? null,
            'postcode' => $data['postcode'] ?? null,
            'country' => $data['country'] ?? 'GB',
            'is_primary' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function displayName(array $data): string
    {
        if (($data['type'] ?? null) === CustomerType::Organisation->value || ($data['type'] ?? null) === CustomerType::Organisation) {
            return trim((string) $data['organisation_name']);
        }

        return trim(implode(' ', array_filter([
            $data['title'] ?? null,
            $data['first_name'] ?? null,
            $data['middle_name'] ?? null,
            $data['last_name'] ?? null,
        ])));
    }

    private function currentBrand(): Brand
    {
        $brand = Brand::query()->find(Context::get('brand_id'));

        abort_unless($brand instanceof Brand, 403, 'Select a brand before creating a customer.');

        return $brand;
    }
}

<?php

namespace App\Services\Underwriting;

use App\Enums\RecordStatus;
use App\Models\Product;
use App\Models\UnderwriterAppetite;
use App\Models\UnderwriterContact;
use App\Models\UnderwriterOrganisation;
use App\Services\ActivityRecorder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records underwriter organisations and their individual contacts.
 * Nothing in this service sends email or reads a mailbox.
 */
class UnderwriterDirectory
{
    public function __construct(private ActivityRecorder $activity) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $productIds
     */
    public function recordOrganisation(array $data, array $productIds): UnderwriterOrganisation
    {
        $brandId = (string) Context::get('brand_id');
        $products = $this->products($brandId, $productIds);

        return DB::transaction(function () use ($data, $brandId, $products): UnderwriterOrganisation {
            $organisation = UnderwriterOrganisation::query()->create([
                'brand_id' => $brandId,
                'insurer_id' => $data['insurer_id'] ?? null,
                'name' => $data['name'],
                'kind' => $data['kind'],
                'risk_appetite' => $data['risk_appetite'] ?? null,
                'occupations' => $data['occupations'] ?? null,
                'vehicle_categories' => $data['vehicle_categories'] ?? null,
                'geographical_restrictions' => $data['geographical_restrictions'] ?? null,
                'referral_conditions' => $data['referral_conditions'] ?? null,
                'preferred_presentation' => $data['preferred_presentation'] ?? null,
                'typical_response_time' => $data['typical_response_time'] ?? null,
                'special_arrangements' => $data['special_arrangements'] ?? null,
                'information_source' => $data['information_source'],
                'information_confirmed_on' => $data['information_confirmed_on'] ?? null,
                'status' => $data['status'] ?? RecordStatus::Active->value,
            ]);

            $organisation->products()->sync($products->modelKeys());

            foreach ($products as $product) {
                $organisation->appetites()->create([
                    'brand_id' => $brandId,
                    'product_id' => $product->id,
                    'risk_appetite' => $data['risk_appetite'] ?? null,
                    'sporting_occupations' => $data['occupations'] ?? null,
                    'vehicle_categories' => $data['vehicle_categories'] ?? null,
                    'geographical_rules' => $data['geographical_restrictions'] ?? null,
                    'special_instructions' => $data['special_arrangements'] ?? null,
                    'preferred_submission_method' => $data['preferred_submission_method'] ?? 'email',
                    'last_verified_on' => $data['information_confirmed_on'] ?? null,
                ]);
            }

            $this->activity->record($organisation, 'underwriter.recorded', 'Underwriter organisation recorded. No email was sent.', null, [
                'source' => $organisation->information_source,
                'email_sent' => false,
            ]);

            return $organisation->load('products', 'contacts');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $productIds
     */
    public function updateOrganisation(UnderwriterOrganisation $organisation, array $data, array $productIds): UnderwriterOrganisation
    {
        $products = $this->products($organisation->brand_id, $productIds);

        return DB::transaction(function () use ($organisation, $data, $products): UnderwriterOrganisation {
            $organisation->fill([
                'insurer_id' => $data['insurer_id'] ?? null,
                'name' => $data['name'],
                'kind' => $data['kind'],
                'risk_appetite' => $data['risk_appetite'] ?? null,
                'occupations' => $data['occupations'] ?? null,
                'vehicle_categories' => $data['vehicle_categories'] ?? null,
                'geographical_restrictions' => $data['geographical_restrictions'] ?? null,
                'referral_conditions' => $data['referral_conditions'] ?? null,
                'preferred_presentation' => $data['preferred_presentation'] ?? null,
                'typical_response_time' => $data['typical_response_time'] ?? null,
                'special_arrangements' => $data['special_arrangements'] ?? null,
                'information_source' => $data['information_source'],
                'information_confirmed_on' => $data['information_confirmed_on'] ?? null,
                'status' => $data['status'] ?? RecordStatus::Active->value,
            ])->save();

            $organisation->products()->sync($products->modelKeys());

            foreach ($products as $product) {
                $appetite = $organisation->appetites()->firstOrCreate(
                    ['product_id' => $product->id],
                    [
                        'brand_id' => $organisation->brand_id,
                        'risk_appetite' => $data['risk_appetite'] ?? null,
                        'sporting_occupations' => $data['occupations'] ?? null,
                        'vehicle_categories' => $data['vehicle_categories'] ?? null,
                        'geographical_rules' => $data['geographical_restrictions'] ?? null,
                        'special_instructions' => $data['special_arrangements'] ?? null,
                        'preferred_submission_method' => $data['preferred_submission_method'] ?? 'email',
                        'last_verified_on' => $data['information_confirmed_on'] ?? null,
                    ],
                );

                if (filled($data['preferred_submission_method'] ?? null) && $appetite->preferred_submission_method !== $data['preferred_submission_method']) {
                    $appetite->preferred_submission_method = $data['preferred_submission_method'];
                    $appetite->save();
                }
            }

            $this->activity->record($organisation, 'underwriter.updated', 'Underwriter organisation updated. No email was sent.', null, [
                'source' => $organisation->information_source,
                'email_sent' => false,
            ]);

            return $organisation->load('products', 'contacts', 'appetites');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordContact(UnderwriterOrganisation $organisation, array $data): UnderwriterContact
    {
        $contact = $organisation->contacts()->create([
            'brand_id' => $organisation->brand_id,
            'name' => $data['name'],
            'email' => $data['email'],
            'telephone' => $data['telephone'] ?? null,
            'information_source' => $data['information_source'],
            'information_confirmed_on' => $data['information_confirmed_on'] ?? null,
            'status' => $data['status'] ?? RecordStatus::Active->value,
        ]);

        $this->activity->record($contact, 'underwriter_contact.recorded', 'Underwriter contact recorded. No email was sent.', null, [
            'organisation' => $organisation->name,
            'email_sent' => false,
        ]);

        return $contact;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateContact(UnderwriterOrganisation $organisation, UnderwriterContact $contact, array $data): UnderwriterContact
    {
        if ($contact->underwriter_organisation_id !== $organisation->id) {
            throw ValidationException::withMessages([
                'name' => 'That contact does not belong to this organisation.',
            ]);
        }

        $contact->fill([
            'name' => $data['name'],
            'email' => $data['email'],
            'telephone' => $data['telephone'] ?? null,
            'information_source' => $data['information_source'],
            'information_confirmed_on' => $data['information_confirmed_on'] ?? null,
            'status' => $data['status'] ?? RecordStatus::Active->value,
        ])->save();

        $this->activity->record($contact, 'underwriter_contact.updated', 'Underwriter contact updated. No email was sent.', null, [
            'organisation' => $organisation->name,
            'email_sent' => false,
        ]);

        return $contact;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordAppetite(UnderwriterOrganisation $organisation, array $data): UnderwriterAppetite
    {
        if (! $organisation->products()->whereKey($data['product_id'])->exists()) {
            throw ValidationException::withMessages([
                'product_id' => 'That product is not handled by this organisation.',
            ]);
        }

        $appetite = $organisation->appetites()->updateOrCreate(
            ['product_id' => $data['product_id']],
            [
                'brand_id' => $organisation->brand_id,
                'risk_appetite' => $data['risk_appetite'] ?? null,
                'sporting_occupations' => $data['sporting_occupations'] ?? null,
                'vehicle_categories' => $data['vehicle_categories'] ?? null,
                'geographical_rules' => $data['geographical_rules'] ?? null,
                'special_instructions' => $data['special_instructions'] ?? null,
                'preferred_submission_method' => $data['preferred_submission_method'],
                'last_verified_on' => $data['last_verified_on'] ?? null,
            ],
        );

        $this->activity->record($organisation, 'underwriter.appetite', 'Product appetite updated. No email was sent.', null, [
            'product_id' => $data['product_id'],
            'email_sent' => false,
        ]);

        return $appetite;
    }

    /**
     * @param  list<string>  $productIds
     */
    private function products(string $brandId, array $productIds): Collection
    {
        $products = Product::query()
            ->whereIn('id', $productIds)
            ->whereHas('brands', fn ($query) => $query->where('brands.id', $brandId)->where('brand_product.is_active', true))
            ->get();

        if ($products->count() !== count(array_unique($productIds)) || $products->isEmpty()) {
            throw ValidationException::withMessages([
                'product_ids' => 'Choose a product that is active for this broker.',
            ]);
        }

        return $products;
    }
}

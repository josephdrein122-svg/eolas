<?php

namespace App\Services\Ingestion;

/**
 * Maps the Riviera GAP quotation form into an Eòlas proposal.
 *
 * Website fields: registrationNumber, Vehicle Make and Model, Vehicle Model,
 * Year_of_Registration, vehicle_purchase_date, Value_of_Vehicle_NEW, cover type,
 * Length of Cover - Car, Fuel Type and the quoted total. The total on that
 * journey includes IPT at 12 percent. Net premium, commission and fees are
 * stored only when the event supplies them.
 */
class GapProductIngestion implements ProductIngestion
{
    public function code(): string
    {
        return 'gap';
    }

    public function proposal(array $payload): array
    {
        $risk = InboundValues::array($payload, 'risk');
        $registration = InboundValues::text($risk['registration'] ?? null, 20);
        $make = InboundValues::text($risk['make'] ?? null);
        $model = InboundValues::text($risk['model'] ?? null);

        return [
            'product' => 'gap',
            'risk_summary' => trim(implode(' ', array_filter([$registration, $make, $model]))),
            'registration' => $registration,
            'make' => $make,
            'model' => $model,
            'year' => InboundValues::wholeNumber($risk['year'] ?? null),
            'purchase_price' => InboundValues::money($risk['purchase_price'] ?? null),
            'purchase_date' => InboundValues::date($risk['purchase_date'] ?? null),
            'cover_type' => InboundValues::text($risk['cover_type'] ?? null),
            'term_years' => InboundValues::wholeNumber($risk['term_years'] ?? null),
            'indemnity_limit' => InboundValues::money($risk['indemnity_limit'] ?? null),
            'fuel' => InboundValues::text($risk['fuel'] ?? null),
            'engine_size' => InboundValues::text($risk['engine_size'] ?? null, 20),
            'mileage' => InboundValues::wholeNumber($risk['mileage'] ?? null),
            'gears' => InboundValues::text($risk['gears'] ?? null, 20),
            'body' => InboundValues::text($risk['body'] ?? null),
            'marketing' => [
                'email' => InboundValues::text(InboundValues::array($payload, 'marketing')['email'] ?? null, 20),
                'phone' => InboundValues::text(InboundValues::array($payload, 'marketing')['phone'] ?? null, 20),
                'sms' => InboundValues::text(InboundValues::array($payload, 'marketing')['sms'] ?? null, 20),
                'post' => InboundValues::text(InboundValues::array($payload, 'marketing')['post'] ?? null, 20),
            ],
        ];
    }

    public function vehicleAttributes(array $payload): ?array
    {
        $proposal = $this->proposal($payload);

        if ($proposal['registration'] === null && $proposal['make'] === null) {
            return null;
        }

        return [
            'registration' => $proposal['registration'],
            'make' => $proposal['make'],
            'model' => $proposal['model'],
            'year' => $proposal['year'],
            'fuel' => $proposal['fuel'],
            'value' => $proposal['purchase_price'],
            'data' => [
                'purchase_date' => $proposal['purchase_date'],
                'cover_type' => $proposal['cover_type'],
                'term_years' => $proposal['term_years'],
                'indemnity_limit' => $proposal['indemnity_limit'],
                'engine_size' => $proposal['engine_size'],
                'mileage' => $proposal['mileage'],
            ],
        ];
    }

    public function submitsToBrooms(): bool
    {
        return true;
    }
}

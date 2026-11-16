<?php

namespace App\Services\Ingestion;

/**
 * Maps the Riviera wedding quotation form. A wedding policy uses create-brooms
 * with policy type WD. The quotation event itself does not send that job.
 *
 * Website fields include the couple, ceremony, reception, cover level and the
 * marquee, liability and ceremonial sword options. The displayed total includes IPT.
 */
class WeddingProductIngestion implements ProductIngestion
{
    public function code(): string
    {
        return 'wedding';
    }

    public function proposal(array $payload): array
    {
        $ceremony = InboundValues::array($payload, 'ceremony');
        $reception = InboundValues::array($payload, 'reception');
        $partner = InboundValues::array($payload, 'partner');
        $cover = InboundValues::array($payload, 'cover');
        $purchaser = InboundValues::array($payload, 'purchaser');
        $date = InboundValues::date($ceremony['date'] ?? null);
        $venue = InboundValues::text($ceremony['name'] ?? null);

        return [
            'product' => 'wedding',
            'risk_summary' => trim('Ceremony '.($date ?? '').' '.$venue),
            'ceremony' => [
                'type' => InboundValues::text($ceremony['type'] ?? null),
                'uk_based' => InboundValues::text($ceremony['uk_based'] ?? null, 20),
                'worldwide' => InboundValues::text($ceremony['worldwide'] ?? null, 20),
                'name' => $venue,
                'date' => $date,
                'line_1' => InboundValues::text($ceremony['line_1'] ?? null),
                'city' => InboundValues::text($ceremony['city'] ?? null),
                'postcode' => InboundValues::text($ceremony['postcode'] ?? null, 12),
                'guests' => InboundValues::wholeNumber($ceremony['guests'] ?? null),
            ],
            'reception' => [
                'held' => InboundValues::text($reception['held'] ?? null, 20),
                'name' => InboundValues::text($reception['name'] ?? null),
                'date' => InboundValues::date($reception['date'] ?? null),
                'line_1' => InboundValues::text($reception['line_1'] ?? null),
                'postcode' => InboundValues::text($reception['postcode'] ?? null, 12),
            ],
            'partner' => [
                'first_name' => InboundValues::text($partner['first_name'] ?? null),
                'last_name' => InboundValues::text($partner['last_name'] ?? null),
                'date_of_birth' => InboundValues::date($partner['date_of_birth'] ?? null),
                'email' => InboundValues::text($partner['email'] ?? null),
                'phone' => InboundValues::text($partner['phone'] ?? null, 30),
                'resident' => InboundValues::text($partner['resident'] ?? null, 20),
            ],
            'cover' => [
                'level' => InboundValues::text($cover['level'] ?? null),
                'band_value' => InboundValues::money($cover['band_value'] ?? null),
                'marquee' => InboundValues::text($cover['marquee'] ?? null),
                'liability' => InboundValues::text($cover['liability'] ?? null),
                'ceremonial_swords' => InboundValues::text($cover['ceremonial_swords'] ?? null),
            ],
            'purchaser' => [
                'first_name' => InboundValues::text($purchaser['first_name'] ?? null),
                'last_name' => InboundValues::text($purchaser['last_name'] ?? null),
                'email' => InboundValues::text($purchaser['email'] ?? null),
                'relationship' => InboundValues::text($purchaser['relationship'] ?? null),
            ],
        ];
    }

    public function vehicleAttributes(array $payload): ?array
    {
        return null;
    }

    public function submitsToBrooms(): bool
    {
        return true;
    }
}

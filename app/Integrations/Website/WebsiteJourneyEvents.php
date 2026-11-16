<?php

namespace App\Integrations\Website;

/**
 * Builds the signed events the existing GAP and Wedding sites can send.
 * The sender does not contact Open GI. A policy event carries any BROOMS
 * reference the website already received.
 */
class WebsiteJourneyEvents
{
    /**
     * @param  array<string, mixed>  $customer
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>  $premium
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function quotation(
        string $eventId,
        string $quoteReference,
        string $sourceWebsite,
        array $customer,
        array $proposal,
        array $premium,
        array $extra = [],
    ): array {
        return array_merge($proposal, $extra, [
            'event_id' => $eventId,
            'event_type' => 'quotation',
            'source_website' => $sourceWebsite,
            'sales_channel' => $extra['sales_channel'] ?? 'website',
            'quote_reference' => $quoteReference,
            'customer' => $customer,
            'premium' => $premium,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function payment(string $eventId, string $quoteReference, string $paymentStatus, array $extra = []): array
    {
        return array_merge($extra, [
            'event_id' => $eventId,
            'event_type' => 'payment',
            'quote_reference' => $quoteReference,
            'purchase_status' => 'checkout_completed',
            'payment_status' => $paymentStatus,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function policy(
        string $eventId,
        string $quoteReference,
        string $externalPolicyReference,
        ?string $broomsPolicyReference = null,
        ?string $broomsCustomerReference = null,
        ?string $aggregatorReference = null,
        array $extra = [],
    ): array {
        return array_merge($extra, [
            'event_id' => $eventId,
            'event_type' => 'policy',
            'quote_reference' => $quoteReference,
            'external_policy_reference' => $externalPolicyReference,
            'payment_status' => 'confirmed',
            'brooms_policy_reference' => $broomsPolicyReference,
            'brooms_customer_reference' => $broomsCustomerReference,
            'aggregator_reference' => $aggregatorReference,
        ]);
    }
}

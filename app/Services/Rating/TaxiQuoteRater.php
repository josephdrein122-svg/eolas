<?php

namespace App\Services\Rating;

use App\Integrations\Nvt\NvtClient;

/**
 * Uses the full NewBusinessQuote request when NVT is enabled.
 * fetchPrice.php confirms Source FQT for that journey.
 * Otherwise it keeps the labelled mock results and makes no live call.
 */
class TaxiQuoteRater implements ProductRater
{
    public function __construct(
        private NvtClient $nvt,
        private TaxiMockNvtRater $mock,
    ) {}

    public function code(): string
    {
        return 'taxi';
    }

    public function quote(array $answers): RatingResult
    {
        if (! (bool) config('integrations.providers.nvt.enabled', false)) {
            return $this->mock->quote($answers);
        }

        $reference = is_string($answers['quote_reference'] ?? null) ? $answers['quote_reference'] : null;
        $response = $this->nvt->newBusinessQuote($answers, $reference, 'FQT');

        if (($response['called'] ?? false) !== true || ! array_key_exists('quotes', $response)) {
            return new RatingResult(
                demonstration: false,
                label: (string) ($response['message'] ?? 'The insurer panel did not return a result.'),
                net: null,
                commission: null,
                ipt: null,
                fees: null,
                discount: null,
                total: null,
                retrieved: false,
            );
        }

        $results = [];

        foreach ($response['quotes'] ?? [] as $quote) {
            if (! is_array($quote)) {
                continue;
            }

            $results[] = [
                'insurer' => (string) ($quote['insurer'] ?? 'Unknown insurer'),
                'insurer_code' => (string) ($quote['insurer'] ?? 'Unknown insurer'),
                'status' => (string) ($quote['status'] ?? 'unspecified'),
                'premium' => $quote['premium'] ?? null,
                'scheme' => $quote['scheme'] ?? null,
                'quote_reference' => $quote['quote_id'] ?? null,
                'voluntary_excess' => $quote['voluntary_excess'] ?? null,
                'policy_excess' => $quote['policy_excess'] ?? null,
                'note' => null,
                'extra' => is_array($quote['extra'] ?? null) ? $quote['extra'] : [],
            ];
        }

        return new RatingResult(
            demonstration: false,
            label: 'NVT returned these insurer results.',
            net: null,
            commission: null,
            ipt: null,
            fees: null,
            discount: null,
            total: null,
            insurerResults: $results,
            addons: array_values(array_filter($response['addons'] ?? [], 'is_array')),
        );
    }
}

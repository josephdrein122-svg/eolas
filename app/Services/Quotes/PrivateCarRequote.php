<?php

namespace App\Services\Quotes;

use App\Enums\QuoteStatus;
use App\Models\Quotation;
use App\Models\QuoteVersion;
use App\Services\ActivityRecorder;
use App\Services\Motor\MotorRiskRecorder;
use App\Services\Motor\PrivateCarMarketJourney;

/**
 * Keeps the earlier version and any underwriter replies, then continues from the corrected risk.
 */
class PrivateCarRequote
{
    public function __construct(
        private MotorRiskRecorder $risk,
        private ActivityRecorder $activity,
        private PrivateCarMarketJourney $market,
    ) {}

    /**
     * @param  array<string, mixed>  $values
     * @param  list<array<string, mixed>>  $drivers
     */
    public function store(Quotation $quotation, array $values, array $drivers, ?string $driverChoice = null, bool $removeDrivers = false): Quotation
    {
        abort_unless($quotation->product?->code === 'private_car', 404);
        abort_unless(in_array($quotation->status, [QuoteStatus::Draft, QuoteStatus::Referred], true), 422);

        $previous = $quotation->latestVersion;
        abort_if($previous === null, 404);

        $next = new QuoteVersion([
            'version_number' => $previous->version_number + 1,
            'status' => QuoteStatus::Draft,
            'proposal_data' => $previous->proposal_data ?? [],
            'created_by' => auth()->id(),
        ]);
        $next->quotation()->associate($quotation);
        $next->save();

        $this->risk->save($quotation->fresh(['latestVersion', 'product']) ?? $quotation, $values, $drivers, $driverChoice, $removeDrivers);

        $quotation->refresh();
        $referred = ($values['convictions'] ?? null) === 'yes'
            || ($values['claims'] ?? null) === 'yes'
            || trim((string) ($values['disclosures'] ?? '')) !== '';
        $quotation->status = $referred ? QuoteStatus::Referred : QuoteStatus::Draft;

        if ($quotation->source === 'quote_buy') {
            $quotation->current_step = 'result';
        }

        $quotation->save();
        $this->market->supersede($quotation);

        $this->activity->record($quotation, 'quote.requoted', 'A new Private Car version was saved. The earlier version and any underwriter replies were kept. No insurer was contacted.', $quotation->customer_id, [
            'from_version' => $previous->version_number,
            'to_version' => $next->version_number,
            'insurer_called' => false,
            'referred' => $referred,
        ]);

        return $quotation;
    }
}

<?php

namespace App\Services\Quotes;

use App\Enums\QuoteStatus;
use App\Models\Quotation;
use App\Services\ActivityRecorder;
use App\Services\Motor\MotorRiskProfile;
use App\Services\Motor\PrivateCarWorkflow;
use Illuminate\Support\Str;

/**
 * Replaces the customer's resume link. Only the hash is stored.
 * The previous link stops working. No insurer is contacted.
 */
class PrivateCarContinuation
{
    public function __construct(
        private PrivateCarWorkflow $workflow,
        private ActivityRecorder $activity,
    ) {}

    public function issue(Quotation $quotation): string
    {
        $quotation->loadMissing(['product', 'brand', 'latestVersion']);
        abort_unless($quotation->product?->code === 'private_car', 404);
        abort_unless($quotation->brand !== null && $this->workflow->mode($quotation->brand) === 'online', 404);
        abort_unless($quotation->source === 'quote_buy', 422);
        abort_unless(in_array($quotation->status, [QuoteStatus::Draft, QuoteStatus::Referred, QuoteStatus::Expired], true), 422);

        $token = Str::random(40);
        $quotation->resume_token_hash = hash('sha256', $token);
        $quotation->resume_expires_at = now()->addDays((int) config('quote.resume_days', 14));

        if ($quotation->status === QuoteStatus::Expired) {
            $profile = MotorRiskProfile::fromProposal('private_car', $quotation->latestVersion?->proposal_data ?? []);
            $values = $profile->values;
            $referred = ($values['convictions'] ?? null) === 'yes'
                || ($values['claims'] ?? null) === 'yes'
                || trim((string) ($values['disclosures'] ?? '')) !== '';
            $quotation->status = $referred ? QuoteStatus::Referred : QuoteStatus::Draft;
        }

        $quotation->save();

        $this->activity->record($quotation, 'quote.continued', 'A new customer continuation link was issued. The previous link no longer opens this quotation. No insurer was contacted.', $quotation->customer_id, [
            'insurer_called' => false,
            'expires_at' => $quotation->resume_expires_at?->toIso8601String(),
        ]);

        return route('quote.resume', $token);
    }
}

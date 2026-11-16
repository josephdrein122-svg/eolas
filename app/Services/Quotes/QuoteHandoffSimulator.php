<?php

namespace App\Services\Quotes;

use App\Enums\QuoteWorkflowState;
use App\Models\InsurerQuoteSelection;
use App\Models\Quotation;
use App\Models\QuoteHandoff;
use App\Models\User;
use App\Services\ActivityRecorder;
use Illuminate\Support\Facades\DB;

/**
 * Development and UAT simulation of a broker handoff.
 *
 * Guide v29 sendToBroker imports one existing Hosted eQuotes quotation. It
 * needs the RequestorID plus the quote reference and insurer sequence returned
 * by getQuote. It cannot transfer a risk that has no insurer sequence, and
 * this class never builds or sends that request. A risk handoff without a
 * selected insurer needs a separate Open GI operation, which is not available
 * here. Neither path invents a sequence, premium, APMPolicyReference or Ionad code.
 */
class QuoteHandoffSimulator
{
    public function __construct(private ActivityRecorder $activity) {}

    public function allowed(): bool
    {
        return config('integrations.providers.hosted_quotes.simulate_broker_handoff') === true
            && ! app()->environment('production');
    }

    public function simulate(Quotation $quotation, ?InsurerQuoteSelection $selection, User $user): QuoteHandoff
    {
        abort_unless($this->allowed(), 403);

        if ($selection !== null && $selection->quotation_id !== $quotation->id) {
            abort(404);
        }

        return DB::transaction(function () use ($quotation, $selection, $user): QuoteHandoff {
            $snapshot = is_array($selection?->snapshot) ? $selection->snapshot : [];
            $reference = is_string($snapshot['quote_reference'] ?? null) ? $snapshot['quote_reference'] : null;
            $sequence = is_string($snapshot['sequence'] ?? null) ? $snapshot['sequence'] : null;
            $kind = $selection === null ? 'no_insurer' : 'selected_insurer';
            $note = $kind === 'no_insurer'
                ? 'A completed risk was prepared for broker quotation. No insurer was selected. Open GI was not contacted. sendToBroker needs a quote reference and insurer sequence, so it was not used for this risk handoff.'
                : 'Simulated broker handoff recorded for '.$selection->insurer_name.'. Open GI was not contacted and has not accepted this quotation.';

            QuoteHandoff::query()
                ->where('quotation_id', $quotation->id)
                ->whereNull('superseded_at')
                ->update(['superseded_at' => now()]);

            $handoff = QuoteHandoff::query()->create([
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'quote_version_id' => $quotation->latestVersion?->id,
                'insurer_quote_selection_id' => $selection?->id,
                'kind' => $kind,
                'mode' => 'simulated',
                'status' => 'awaiting_real_broker_transfer',
                'quote_reference' => $reference,
                'insurer_sequence' => $sequence,
                'snapshot' => [
                    'kind' => $kind,
                    'mode' => 'simulated',
                    'status' => 'awaiting_real_broker_transfer',
                    'quote_reference' => $reference,
                    'insurer_sequence' => $sequence,
                    'selection_id' => $selection?->id,
                    'version_number' => $quotation->latestVersion?->version_number,
                    'insurer_name' => $selection?->insurer_name,
                    'annual_premium' => $selection?->annual_premium,
                    'provider_called' => false,
                    'open_gi_accepted' => false,
                    'ionad_received' => false,
                    'note' => $note,
                    'occurred_at' => now()->toIso8601String(),
                ],
                'initiated_by' => $user->id,
                'occurred_at' => now(),
            ]);

            $quotation->update([
                'workflow_state' => $kind === 'no_insurer'
                    ? QuoteWorkflowState::BrokerHandoffNoInsurer
                    : QuoteWorkflowState::BrokerTransferSimulated,
            ]);

            $this->activity->record(
                $quotation,
                'quote.broker_handoff_simulated',
                $note,
                $quotation->customer_id,
                [
                    'handoff_id' => $handoff->id,
                    'kind' => $kind,
                    'quote_reference' => $reference,
                    'insurer_sequence' => $sequence,
                    'provider_called' => false,
                ],
            );

            return $handoff;
        });
    }
}

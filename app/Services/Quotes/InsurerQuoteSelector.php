<?php

namespace App\Services\Quotes;

use App\Enums\QuoteWorkflowState;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\MotorQuoteAttempt;
use App\Models\Quotation;
use App\Models\User;
use App\Services\ActivityRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InsurerQuoteSelector
{
    public function __construct(private ActivityRecorder $activity) {}

    public function select(Quotation $quotation, InsurerQuoteOption $option, User $user): InsurerQuoteSelection
    {
        $version = $quotation->latestVersion;
        if ($version === null || $option->quote_version_id !== $version->id) {
            throw ValidationException::withMessages([
                'option' => 'Select a quotation from the current rating.',
            ]);
        }

        $latestAttemptId = MotorQuoteAttempt::query()
            ->where('quotation_id', $quotation->id)
            ->orderByDesc('attempt_number')
            ->value('id');
        $response = is_array($option->response_data) ? $option->response_data : [];
        if (is_string($latestAttemptId) && ($response['attempt_id'] ?? null) !== $latestAttemptId) {
            throw ValidationException::withMessages([
                'option' => 'Select a quotation from the current rating.',
            ]);
        }

        if (! OfferedMotorQuote::allows($option)) {
            throw ValidationException::withMessages([
                'option' => 'This response cannot be selected as a customer quotation.',
            ]);
        }

        return DB::transaction(function () use ($quotation, $option, $user, $response, $version): InsurerQuoteSelection {
            $current = InsurerQuoteSelection::query()
                ->where('quotation_id', $quotation->id)
                ->whereNull('superseded_at')
                ->first();

            if ($current?->insurer_quote_option_id === $option->id) {
                return $current;
            }

            $changed = $current !== null;
            $current?->update(['superseded_at' => now()]);

            $snapshot = [
                'option_id' => $option->id,
                'attempt_id' => $response['attempt_id'] ?? null,
                'attempt_number' => $response['attempt_number'] ?? null,
                'version_id' => $version->id,
                'version_number' => $version->version_number,
                'insurer_name' => is_string($response['insurer_name'] ?? null) ? $response['insurer_name'] : 'Insurer',
                'scheme' => $response['scheme'] ?? null,
                'scheme_id' => $response['scheme_id'] ?? null,
                'quote_reference' => $option->external_reference ?: ($response['quote_reference'] ?? null),
                'sequence' => $response['sequence'] ?? null,
                'total' => (string) $option->total,
                'gross_premium' => $option->gross_premium,
                'ipt' => $option->ipt,
                'fees' => $option->fees,
                'broker_fee' => $option->broker_fee,
                'excess' => $option->excess,
                'compulsory_excess' => $option->compulsory_excess,
                'voluntary_excess' => $option->voluntary_excess,
                'pre_ipt_premium' => $response['pre_ipt_premium'] ?? null,
                'currency' => $option->currency,
                'outcome' => $option->outcome?->value,
                'captured_at' => now()->toIso8601String(),
            ];

            $selection = InsurerQuoteSelection::query()->create([
                'brand_id' => $quotation->brand_id,
                'quotation_id' => $quotation->id,
                'quote_version_id' => $version->id,
                'insurer_quote_option_id' => $option->id,
                'insurer_name' => $snapshot['insurer_name'],
                'annual_premium' => $option->total,
                'excess' => $option->excess,
                'snapshot' => $snapshot,
                'selected_by' => $user->id,
                'selected_at' => now(),
            ]);

            $quotation->update([
                'workflow_state' => QuoteWorkflowState::QuoteSelected,
            ]);

            $this->activity->record(
                $quotation,
                $changed ? 'quote.insurer_selection_changed' : 'quote.insurer_selected',
                $changed
                    ? 'Selected insurer changed to '.$snapshot['insurer_name'].'. Cover was not bound.'
                    : $snapshot['insurer_name'].' was selected. Cover was not bound.',
                $quotation->customer_id,
                [
                    'selection_id' => $selection->id,
                    'option_id' => $option->id,
                    'quote_reference' => $snapshot['quote_reference'],
                    'sequence' => $snapshot['sequence'],
                    'annual_premium' => $snapshot['total'],
                    'provider_called' => false,
                ],
            );

            return $selection;
        });
    }

    public function clear(Quotation $quotation): void
    {
        DB::transaction(function () use ($quotation): void {
            $current = InsurerQuoteSelection::query()
                ->where('quotation_id', $quotation->id)
                ->whereNull('superseded_at')
                ->first();

            if ($current === null) {
                return;
            }

            $current->update(['superseded_at' => now()]);
            $quotation->update([
                'workflow_state' => QuoteWorkflowState::Rated,
            ]);

            $this->activity->record(
                $quotation,
                'quote.insurer_selection_cleared',
                'The selected insurer quotation was cleared. Cover was not bound.',
                $quotation->customer_id,
                [
                    'selection_id' => $current->id,
                    'provider_called' => false,
                ],
            );
        });
    }
}

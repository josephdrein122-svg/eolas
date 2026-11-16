<?php

namespace App\Services\EmailIntelligence;

use App\Models\HistoricalMarketResponse;
use App\Models\ImportedEmailEvent;
use App\Models\User;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * A reviewer confirms, corrects, or sets aside one extracted quotation.
 */
class QuotationVerification
{
    /**
     * @var list<string>
     */
    private const FIELDS = [
        'premium', 'compulsory_excess', 'voluntary_excess', 'cover_type', 'exclusions', 'outcome', 'sporting_profession',
    ];

    public function verify(HistoricalMarketResponse $response, User $actor): void
    {
        $this->guard($response);

        if (in_array($response->outcome, ['quoted', 'revised'], true) && ($response->premium === null || (float) $response->premium <= 1)) {
            throw ValidationException::withMessages([
                'observation' => 'A quotation needs one premium before it can be verified.',
            ]);
        }

        $response->forceFill([
            'confirmation' => 'verified',
            'include_in_intelligence' => true,
        ])->save();
        $this->event($response, 'observation_verified', 'A reviewer verified this extracted quotation.', $actor);
    }

    public function reject(HistoricalMarketResponse $response, User $actor): void
    {
        if ($response->confirmation === 'verified') {
            throw ValidationException::withMessages([
                'observation' => 'A verified quotation stays in the history. It cannot be rejected from here.',
            ]);
        }

        $response->forceFill([
            'confirmation' => 'rejected',
            'include_in_intelligence' => false,
        ])->save();
        $this->event($response, 'observation_rejected', 'A reviewer rejected this extracted observation.', $actor);
    }

    public function markForReview(HistoricalMarketResponse $response, User $actor): void
    {
        $this->guard($response);
        $response->forceFill([
            'confirmation' => 'needs_review',
            'include_in_intelligence' => true,
        ])->save();
        $this->event($response, 'observation_review', 'A reviewer marked this extracted quotation for further review.', $actor);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function edit(HistoricalMarketResponse $response, array $changes, User $actor): void
    {
        $this->guard($response);
        $changed = [];

        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $changes)) {
                continue;
            }

            $value = is_string($changes[$field]) ? trim($changes[$field]) : $changes[$field];
            $value = $value === '' ? null : $value;

            if ($field === 'sporting_profession') {
                $quote = $response->quote;
                $risk = is_array($quote?->risk) ? $quote->risk : [];
                $risk['sporting_profession'] = $value;
                $quote?->forceFill(['risk' => $risk])->save();
                $changed[] = $field;

                continue;
            }

            if (in_array($field, ['premium', 'compulsory_excess', 'voluntary_excess'], true)) {
                if ($value !== null && preg_match('/^\d+(\.\d{1,2})?$/', (string) $value) !== 1) {
                    throw ValidationException::withMessages([$field => 'Enter the amount in pounds and pence.']);
                }

                if ($value !== null && in_array((float) $value, [1.0, 9999.0], true)) {
                    throw ValidationException::withMessages([$field => 'That amount is not a usable premium or excess.']);
                }

                $response->{$field} = $value === null ? null : Money::of((string) $value);
                $changed[] = $field;

                continue;
            }

            if ($field === 'outcome' && ! in_array($value, ['quoted', 'revised', 'declined', 'referred'], true)) {
                throw ValidationException::withMessages(['outcome' => 'Choose a stored outcome.']);
            }

            $response->{$field} = $value;
            $changed[] = $field;
        }

        if ($changed === []) {
            return;
        }

        $response->save();
        $this->event($response, 'observation_edited', 'A reviewer edited '.implode(', ', $changed).'. The original email was left unchanged.', $actor);
    }

    private function guard(HistoricalMarketResponse $response): void
    {
        $response->loadMissing('email');

        if ($response->email?->import_status === 'rejected') {
            throw ValidationException::withMessages([
                'observation' => 'This message was rejected. The extracted quotation stays out of the comparison.',
            ]);
        }
    }

    private function event(HistoricalMarketResponse $response, string $event, string $description, User $actor): void
    {
        ImportedEmailEvent::query()->create([
            'brand_id' => $response->brand_id,
            'imported_email_id' => $response->imported_email_id,
            'event' => $event,
            'description' => $description,
            'actor_id' => $actor->id,
        ]);
    }
}

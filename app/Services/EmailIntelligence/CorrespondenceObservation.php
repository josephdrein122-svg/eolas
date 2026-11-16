<?php

namespace App\Services\EmailIntelligence;

use App\Models\EmailExtraction;
use App\Models\HistoricalMarketQuote;
use App\Models\HistoricalMarketResponse;
use App\Models\ImportedEmail;
use App\Models\ImportedEmailEvent;
use App\Models\UnderwriterOrganisation;
use App\Support\Money;

/**
 * Turns one imported message into a reviewable underwriting observation.
 * A verified message is left unchanged.
 */
class CorrespondenceObservation
{
    public function __construct(
        private SenderAlias $aliases,
        private CorrespondenceInterpreter $interpreter,
    ) {}

    public function record(ImportedEmail $email, bool $forwarded = false): void
    {
        if (in_array($email->import_status, ['verified', 'rejected'], true)) {
            return;
        }

        if (HistoricalMarketResponse::query()->where('imported_email_id', $email->id)->exists()) {
            $this->fillMissingSport($email);

            return;
        }

        $alias = $this->aliases->resolve($email->sender_email, $email->sender_name);
        $decision = $this->interpreter->interpret($email->subject, $email->body);
        $organisation = $alias['underwriter'] === null ? null : $this->organisation($email, $alias['underwriter']);
        $usable = $alias['ambiguous'] === false
            && $forwarded === false
            && $organisation instanceof UnderwriterOrganisation
            && $decision['confidence'] === 'high'
            && $decision['product_code'] !== 'other'
            && in_array($decision['outcome'], ['quoted', 'revised', 'declined', 'referred'], true);

        if ($organisation instanceof UnderwriterOrganisation && $email->underwriter_organisation_id === null) {
            $email->forceFill(['underwriter_organisation_id' => $organisation->id])->save();
        }

        $this->remember($email, 'sender_organisation', $alias['sender'], 'Parsed sender identity.');
        $this->remember($email, 'premium', $usable ? $decision['premium'] : null, $decision['excerpt']);
        $this->remember($email, 'sporting_profession', $decision['sporting_profession'], $decision['sporting_profession']);
        $this->remember($email, 'vehicle_value', $decision['vehicle_value'], $decision['vehicle_value'] === null ? null : 'Vehicle value stated in the message.');
        $this->remember($email, 'compulsory_excess', $decision['compulsory_excess'], null);
        $this->remember($email, 'voluntary_excess', $decision['voluntary_excess'], null);

        if ($alias['ambiguous'] || $forwarded) {
            $this->event($email, 'sender_review', $forwarded
                ? 'The message is forwarded, so the sender alias was not applied.'
                : 'The sender identity is ambiguous, so no underwriter was assigned.');
        }

        if (! $usable) {
            return;
        }

        $quote = $this->quoteFor($email, $decision, $organisation);

        HistoricalMarketResponse::query()->create([
            'brand_id' => $email->brand_id,
            'historical_market_quote_id' => $quote->id,
            'imported_email_id' => $email->id,
            'underwriter_organisation_id' => $organisation->id,
            'sequence' => ((int) $quote->responses()->max('sequence')) + 1,
            'outcome' => $decision['outcome'],
            'insurer_name' => $organisation->name,
            'underwriter_name' => $alias['sender'],
            'premium' => $decision['premium'] === null ? null : Money::of($decision['premium']),
            'ipt' => null,
            'insurer_fee' => null,
            'broker_fee' => null,
            'compulsory_excess' => $decision['compulsory_excess'] === null ? null : Money::of($decision['compulsory_excess']),
            'voluntary_excess' => $decision['voluntary_excess'] === null ? null : Money::of($decision['voluntary_excess']),
            'cover_type' => $decision['cover_type'] ?? null,
            'conditions' => null,
            'exclusions' => $decision['exclusions'] ?? null,
            'underwriter_reference' => null,
            'quoted_on' => $email->sent_at?->toDateString(),
            'valid_until' => null,
            'include_in_intelligence' => true,
            'confirmation' => 'provisional',
            'source_evidence' => null,
        ]);

        $this->event($email, 'observation_recorded', 'A '.$decision['outcome'].' observation was recorded for '.$organisation->name.'. It is awaiting review.');
    }

    public function refreshStoredRisk(): int
    {
        $updated = 0;

        HistoricalMarketResponse::query()->with(['email', 'quote'])->where('confirmation', '!=', 'verified')->orderBy('id')->chunk(100, function ($responses) use (&$updated): void {
            foreach ($responses as $response) {
                $email = $response->email;
                $quote = $response->quote;

                if (! $email instanceof ImportedEmail || $quote === null) {
                    continue;
                }

                $decision = $this->interpreter->interpret($email->subject, $email->body);
                $risk = is_array($quote->risk) ? $quote->risk : [];
                $changed = false;

                foreach (['sporting_profession', 'vehicle_value', 'vehicle', 'driver_age', 'driving_experience', 'ncb_years', 'annual_mileage', 'cover_type', 'business_use', 'claims', 'convictions', 'location_area'] as $field) {
                    if (($risk[$field] ?? null) === null && ($decision[$field] ?? null) !== null) {
                        $risk[$field] = $decision[$field];
                        $changed = true;
                    }
                }

                if ($changed) {
                    $quote->forceFill(['risk' => $risk])->save();
                    $updated++;
                }
            }
        });

        return $updated;
    }

    /**
     * @param  list<array<string, mixed>>  $evidence
     */
    public function recordFromPdf(ImportedEmail $email, ?string $amount, array $evidence): string
    {
        if (in_array($email->import_status, ['verified', 'rejected'], true) || $evidence === []) {
            return 'skipped';
        }

        $existing = HistoricalMarketResponse::query()->where('imported_email_id', $email->id)->first();

        if ($existing instanceof HistoricalMarketResponse && $existing->confirmation === 'verified') {
            return 'skipped';
        }

        if ($existing instanceof HistoricalMarketResponse) {
            $existing->source_evidence = $evidence;

            if ($existing->premium !== null && $amount !== null && number_format((float) $existing->premium, 2, '.', '') !== $amount) {
                $existing->confirmation = 'needs_review';
                $existing->save();
                $this->event($email, 'pdf_read', 'A PDF annual premium differs from the message premium, so the observation was marked for review. The stored premium was not replaced.');

                return 'review';
            }

            if ($existing->premium === null && $amount !== null) {
                $existing->premium = Money::of($amount);
                $existing->outcome = in_array($existing->outcome, ['declined', 'referred'], true) ? $existing->outcome : 'quoted';
                $existing->confirmation = 'provisional';
                $existing->save();
                $this->event($email, 'pdf_read', 'A provisional annual premium was read from a PDF. It is not verified.');

                return 'priced';
            }

            $existing->save();

            return 'attached';
        }

        $alias = $this->aliases->resolve($email->sender_email, $email->sender_name);
        $organisation = $alias['underwriter'] === null || $alias['ambiguous'] ? null : $this->organisation($email, $alias['underwriter']);

        if (! $organisation instanceof UnderwriterOrganisation) {
            return 'skipped';
        }

        $decision = $this->interpreter->interpret($email->subject, $email->body);
        $decision['premium'] = $amount;
        $decision['outcome'] = 'quoted';
        $decision['confidence'] = 'review';
        $quote = $this->quoteFor($email, $decision, $organisation);
        $scanned = collect($evidence)->contains(fn (array $item): bool => ($item['scanned'] ?? false) === true);

        HistoricalMarketResponse::query()->create([
            'brand_id' => $email->brand_id,
            'historical_market_quote_id' => $quote->id,
            'imported_email_id' => $email->id,
            'underwriter_organisation_id' => $organisation->id,
            'sequence' => ((int) $quote->responses()->max('sequence')) + 1,
            'outcome' => 'quoted',
            'insurer_name' => $organisation->name,
            'underwriter_name' => $alias['sender'],
            'premium' => $amount === null ? null : Money::of($amount),
            'quoted_on' => $email->sent_at?->toDateString(),
            'include_in_intelligence' => true,
            'confirmation' => $amount === null ? 'needs_review' : 'provisional',
            'source_evidence' => $evidence,
            'cover_type' => $decision['cover_type'] ?? null,
            'exclusions' => $decision['exclusions'] ?? null,
        ]);
        $this->event($email, 'pdf_read', $amount === null
            ? 'A PDF had no readable annual premium and was flagged for review.'
            : 'A provisional annual premium was read from a PDF. It is not verified.');

        return $amount === null ? 'attached' : 'priced';
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    private function quoteFor(ImportedEmail $email, array $decision, UnderwriterOrganisation $organisation): HistoricalMarketQuote
    {
        $key = ($email->thread_id ?: $email->id).':'.$organisation->id;
        $existing = HistoricalMarketQuote::query()->where('evidence_key', $key)->first();
        $risk = $existing instanceof HistoricalMarketQuote && is_array($existing->risk) ? $existing->risk : [];

        foreach (['sporting_profession', 'vehicle_value', 'vehicle', 'driver_age', 'driving_experience', 'ncb_years', 'annual_mileage', 'cover_type', 'business_use', 'claims', 'convictions', 'location_area'] as $field) {
            if (($risk[$field] ?? null) === null && ($decision[$field] ?? null) !== null) {
                $risk[$field] = $decision[$field];
            }
        }

        if (($risk['sporting_profession'] ?? null) === null) {
            $risk['sporting_profession'] = $this->professionForThread($email);
        }

        if (($risk['product'] ?? null) === null && $decision['product_code'] !== null) {
            $risk['product'] = $decision['product_code'];
        }

        if (config('eolas_ai.historical_test_mode') === true) {
            $risk['historical_test'] = true;
            $risk['analysis_on'] = now()->toDateString();
        }

        $attributes = [
            'thread_id' => $email->thread_id,
            'product_code' => $decision['product_code'] ?? ($existing->product_code ?? null),
            'risk' => $risk,
        ];

        if ($existing instanceof HistoricalMarketQuote) {
            $existing->forceFill($attributes)->save();

            return $existing;
        }

        return HistoricalMarketQuote::query()->create([
            'brand_id' => $email->brand_id,
            'thread_id' => $email->thread_id,
            'evidence_key' => $key,
            'quotation_id' => null,
            'product_code' => $decision['product_code'],
            'risk' => $risk,
            'placement_outcome' => 'unknown',
        ]);
    }

    private function fillMissingSport(ImportedEmail $email): void
    {
        $response = HistoricalMarketResponse::query()->where('imported_email_id', $email->id)->first();
        $quote = $response?->quote;

        if ($quote === null) {
            return;
        }

        $risk = is_array($quote->risk) ? $quote->risk : [];

        if (($risk['sporting_profession'] ?? null) !== null) {
            return;
        }

        $profession = $this->professionForThread($email);

        if ($profession === null) {
            return;
        }

        $risk['sporting_profession'] = $profession;
        $quote->forceFill(['risk' => $risk])->save();
    }

    private function professionForThread(ImportedEmail $email): ?string
    {
        if ($email->thread_id === null || $email->thread_id === '') {
            return null;
        }

        $found = null;

        $messages = ImportedEmail::query()->where('thread_id', $email->thread_id)->get(['subject', 'body']);

        foreach ($messages as $message) {
            $profession = $this->interpreter->interpret($message->subject, $message->body)['sporting_profession'];

            if ($profession === null) {
                continue;
            }

            if ($found !== null && $found !== $profession) {
                return null;
            }

            $found = $profession;
        }

        return $found;
    }

    private function organisation(ImportedEmail $email, string $name): UnderwriterOrganisation
    {
        $existing = UnderwriterOrganisation::query()
            ->whereRaw('lower(name) = ?', [strtolower($name)])
            ->first();

        if ($existing instanceof UnderwriterOrganisation) {
            return $existing;
        }

        return UnderwriterOrganisation::query()->create([
            'brand_id' => $email->brand_id,
            'name' => $name,
            'kind' => 'insurer',
            'information_source' => 'Historical correspondence import',
            'status' => 'active',
        ]);
    }

    private function remember(ImportedEmail $email, string $field, ?string $value, ?string $excerpt): void
    {
        $existing = EmailExtraction::query()->where('imported_email_id', $email->id)->where('field', $field)->first();

        if ($existing instanceof EmailExtraction) {
            if ($existing->value !== null || $value === null) {
                return;
            }

            $existing->forceFill([
                'value' => $value,
                'source_excerpt' => $excerpt,
                'validation_status' => 'suggested',
            ])->save();

            return;
        }

        if ($value === null && $excerpt === null) {
            return;
        }

        EmailExtraction::query()->create([
            'brand_id' => $email->brand_id,
            'imported_email_id' => $email->id,
            'field' => $field,
            'value' => $value,
            'source_excerpt' => $excerpt,
            'attachment_name' => null,
            'validation_status' => $value === null ? 'uncertain' : 'suggested',
        ]);
    }

    private function event(ImportedEmail $email, string $event, string $description): void
    {
        ImportedEmailEvent::query()->create([
            'brand_id' => $email->brand_id,
            'imported_email_id' => $email->id,
            'event' => $event,
            'description' => $description,
            'actor_id' => $email->imported_by,
        ]);
    }
}

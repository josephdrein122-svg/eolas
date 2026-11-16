<?php

namespace App\Services\EmailIntelligence;

use App\Enums\EmailCategory;
use App\Models\EmailClassification;
use App\Models\EmailExtraction;
use App\Models\HistoricalMarketQuote;
use App\Models\HistoricalMarketResponse;
use App\Models\ImportedEmail;
use App\Models\ImportedEmailEvent;
use App\Models\Quotation;
use App\Models\UnderwriterOrganisation;
use App\Models\User;
use App\Support\Money;
use DateTimeImmutable;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmailIntelligenceService
{
    /**
     * @var list<string>
     */
    private const MONEY_FIELDS = [
        'premium', 'ipt', 'insurer_fee', 'broker_fee', 'compulsory_excess', 'voluntary_excess', 'vehicle_value',
    ];

    /**
     * @var array<string, string>
     */
    private const LABELS = [
        'quotation_reference' => 'Eòlas quotation reference',
        'insurer_reference' => 'Insurer quotation reference',
        'insurer' => 'Insurer',
        'underwriter' => 'Underwriter',
        'vehicle_type' => 'Vehicle type',
        'vehicle_value' => 'Vehicle value',
        'occupation' => 'Occupation',
        'sporting_profession' => 'Sporting profession',
        'cover_type' => 'Cover',
        'conditions' => 'Conditions',
        'exclusions' => 'Exclusions',
        'valid_until' => 'Valid until',
        'ipt' => 'IPT',
        'insurer_fee' => 'Insurer fee',
        'broker_fee' => 'Broker fee',
        'compulsory_excess' => 'Compulsory excess',
        'voluntary_excess' => 'Voluntary excess',
        'driver_age' => 'Driver age',
        'claims_history' => 'Claims',
        'driving_convictions' => 'Convictions',
        'no_claims_bonus' => 'No claims bonus',
        'location' => 'Location',
    ];

    public function __construct(private SampleCorrespondence $samples) {}

    /**
     * @param  array<string, mixed>  $message
     */
    public function import(array $message, string $source, ?User $actor): ImportedEmail
    {
        if (! in_array($source, ['manual', 'sample', 'file'], true)) {
            throw ValidationException::withMessages([
                'import_source' => 'Only a selected file, a typed message, or the sanitised sample set can be imported. No mailbox is connected.',
            ]);
        }

        $brandId = Context::get('brand_id');

        if (! is_string($brandId) || $brandId === '') {
            throw ValidationException::withMessages([
                'brand' => 'Select a broker before importing correspondence.',
            ]);
        }

        $externalId = trim((string) ($message['external_message_id'] ?? ''));
        $existing = ImportedEmail::query()
            ->where('import_source', $source)
            ->where('external_message_id', $externalId)
            ->first();

        if ($existing instanceof ImportedEmail) {
            $this->event($existing, 'duplicate_ignored', 'This message was already imported, so it was not stored again.', $actor);

            return $existing;
        }

        $body = trim(strip_tags((string) ($message['body'] ?? '')));
        $body = mb_substr($body, 0, 20000);
        $attachments = collect($message['attachments'] ?? [])
            ->map(fn (array $attachment): array => [
                'name' => (string) ($attachment['name'] ?? ''),
                'type' => $attachment['type'] ?? null,
                'bytes' => $attachment['bytes'] ?? null,
            ])
            ->filter(fn (array $attachment): bool => $attachment['name'] !== '')
            ->values()
            ->all();

        return DB::transaction(function () use ($message, $source, $actor, $brandId, $externalId, $body, $attachments): ImportedEmail {
            $email = ImportedEmail::query()->create([
                'brand_id' => $brandId,
                'external_message_id' => $externalId,
                'thread_id' => $message['thread_id'] ?? null,
                'direction' => $message['direction'],
                'sender_name' => $message['sender_name'] ?? null,
                'sender_email' => $message['sender_email'],
                'recipients' => array_values($message['recipients'] ?? []),
                'subject' => $message['subject'],
                'sent_at' => $message['sent_at'] ?? null,
                'received_at' => $message['received_at'] ?? null,
                'body' => $body,
                'attachments' => $attachments,
                'import_source' => $source,
                'import_status' => 'imported',
                'contains_instruction' => $this->containsInstruction($body),
                'imported_by' => $actor?->id,
                'retain_until' => null,
            ]);

            $categories = $this->categories($email);
            foreach ($categories as $category) {
                EmailClassification::query()->create([
                    'brand_id' => $brandId,
                    'imported_email_id' => $email->id,
                    'category' => $category,
                    'validation_status' => 'suggested',
                ]);
            }

            $this->extract($email, $categories);
            $this->suggestQuotation($email);
            $this->event($email, 'imported', 'Message imported from '.$source.'. Classifications: '.implode(', ', array_map(
                fn (EmailCategory $category): string => $category->label(),
                $categories,
            )).'.', $actor);

            if ($email->contains_instruction) {
                $this->event($email, 'instruction_ignored', 'The message contained instructions. They were not followed.', $actor);
            }

            if (preg_match('/around\s+£\s*([0-9][0-9,]*)/i', $body, $amount) === 1) {
                $this->event($email, 'unmarked_amount_ignored', 'An amount mentioned in passing was not stored as a premium: around £'.$amount[1].'.', $actor);
            }

            return $email->refresh();
        });
    }

    /**
     * @return array{imported: int, duplicates: int}
     */
    public function importSamples(?User $actor): array
    {
        $imported = 0;
        $duplicates = 0;

        foreach ($this->samples->messages() as $message) {
            $before = ImportedEmail::query()->count();
            $this->import($message, 'sample', $actor);
            ImportedEmail::query()->count() === $before ? $duplicates++ : $imported++;
        }

        return ['imported' => $imported, 'duplicates' => $duplicates];
    }

    public function correct(ImportedEmail $email, string $field, ?string $value, User $actor): void
    {
        $this->guardOpen($email);

        if (! in_array($field, array_merge(array_keys(self::LABELS), ['premium']), true)) {
            throw ValidationException::withMessages(['field' => 'That field is not part of the extraction record.']);
        }

        $value = $value === null ? null : trim($value);
        if ($value === '') {
            $value = null;
        }

        if ($value !== null && in_array($field, self::MONEY_FIELDS, true)) {
            if (preg_match('/^\d+(\.\d{1,2})?$/', $value) !== 1) {
                throw ValidationException::withMessages(['value' => 'Enter the amount in pounds and pence, such as 1200.00.']);
            }

            $value = Money::of($value);
        }

        $extraction = $email->extractions()->where('field', $field)->first();

        if (! $extraction instanceof EmailExtraction) {
            $extraction = new EmailExtraction([
                'brand_id' => $email->brand_id,
                'imported_email_id' => $email->id,
                'field' => $field,
            ]);
        }

        $extraction->fill([
            'value' => $value,
            'source_excerpt' => $extraction->source_excerpt ?: 'Entered by a reviewer from the stored message.',
            'validation_status' => $value === null ? 'not_found' : 'suggested',
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
        ])->save();

        $this->event($email, 'field_corrected', 'A reviewer corrected '.$field.'. The original message was left unchanged.', $actor);
    }

    public function confirmMatch(ImportedEmail $email, string $quotationId, User $actor): void
    {
        $quotation = Quotation::query()->find($quotationId);

        if (! $quotation instanceof Quotation) {
            throw ValidationException::withMessages(['quotation_id' => 'That quotation is not available for this broker.']);
        }

        $quote = $this->existingQuote($email);

        if ($quote instanceof HistoricalMarketQuote && $quote->quotation_id !== null && $quote->quotation_id !== $quotation->id) {
            throw ValidationException::withMessages([
                'quotation_id' => 'This thread is already linked to a different quotation. The original link was kept.',
            ]);
        }

        $email->forceFill(['quotation_id' => $quotation->id])->save();

        if ($quote instanceof HistoricalMarketQuote && $quote->quotation_id === null) {
            $quote->forceFill(['quotation_id' => $quotation->id])->save();
        }

        $this->event($email, 'match_confirmed', 'The message was linked to '.$quotation->reference.'.', $actor);
    }

    public function reject(ImportedEmail $email, User $actor): void
    {
        if ($email->import_status === 'verified') {
            throw ValidationException::withMessages([
                'email' => 'A verified record stays in the history. It cannot be rejected from here.',
            ]);
        }

        $email->forceFill(['import_status' => 'rejected'])->save();
        HistoricalMarketResponse::query()
            ->where('imported_email_id', $email->id)
            ->update(['include_in_intelligence' => false, 'confirmation' => 'rejected']);
        $this->event($email, 'rejected', 'A reviewer marked this message as unrelated. Nothing was added to the premium history.', $actor);
    }

    public function resolveInsurer(ImportedEmail $email, string $organisationId, User $actor): void
    {
        $organisation = UnderwriterOrganisation::query()->find($organisationId);

        if (! $organisation instanceof UnderwriterOrganisation) {
            throw ValidationException::withMessages(['underwriter_organisation_id' => 'That underwriter is not available for this broker.']);
        }

        $email->forceFill(['underwriter_organisation_id' => $organisation->id])->save();
        HistoricalMarketResponse::query()
            ->where('imported_email_id', $email->id)
            ->update(['underwriter_organisation_id' => $organisation->id]);

        $this->event($email, 'insurer_resolved', 'The message was linked to '.$organisation->name.'. Premiums were not changed.', $actor);
    }

    public function verify(ImportedEmail $email, User $actor): void
    {
        DB::transaction(function () use ($email, $actor): void {
            $email->load('classifications', 'extractions');
            $this->guardOpen($email);

            if ($email->extractions->contains(fn (EmailExtraction $extraction): bool => $extraction->validation_status === 'uncertain')) {
                throw ValidationException::withMessages([
                    'email' => 'Resolve the conflicting amounts before this message can be verified. Unverified figures are excluded from premium statistics.',
                ]);
            }

            $outcome = $this->outcomeFor($email);
            $premium = $this->value($email, 'premium');

            if (in_array($outcome, ['quoted', 'revised'], true) && $premium === null) {
                throw ValidationException::withMessages([
                    'email' => 'A quotation needs one premium before it can be verified. A missing premium is not replaced with an estimate.',
                ]);
            }

            if ($outcome !== null || $this->hasCategory($email, EmailCategory::Placement)) {
                $quote = $this->quoteFor($email);
                $this->mergeRisk($quote, $email, $actor);

                if ($this->hasCategory($email, EmailCategory::Placement)) {
                    $quote->forceFill(['placement_outcome' => 'placed'])->save();
                }

                if ($outcome !== null) {
                    $this->appendResponse($quote, $email, $outcome);
                }
            }

            $email->extractions()->where('validation_status', 'suggested')->update([
                'validation_status' => 'verified',
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);
            $email->classifications()->where('validation_status', 'suggested')->update([
                'validation_status' => 'verified',
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);
            $email->forceFill(['import_status' => 'verified'])->save();
            HistoricalMarketResponse::query()
                ->where('imported_email_id', $email->id)
                ->update([
                    'confirmation' => 'verified',
                    'include_in_intelligence' => $email->import_source !== 'sample' && ! $this->quotationIsSample($email),
                ]);
            $this->event($email, 'verified', 'A reviewer verified this extraction. Only verified values are included in premium statistics.', $actor);
        });
    }

    /**
     * @return list<EmailCategory>
     */
    private function categories(ImportedEmail $email): array
    {
        $text = strtolower($email->subject."\n".$email->body);
        $premiums = $this->moneyLines($email->body, 'Premium');
        $insurance = $premiums !== []
            || str_contains($text, 'decline')
            || str_contains($text, 'not quoted')
            || str_contains($text, 'referred')
            || str_contains($text, 'quotation')
            || str_contains($text, 'qte-');

        if ((str_contains($text, 'team lunch') || str_contains($text, 'birthday')) && ! $insurance) {
            return [EmailCategory::Unrelated];
        }

        $categories = [];

        if ($email->direction === 'outbound' && (str_contains($text, 'please consider') || str_contains($text, 'enquiry'))) {
            $categories[] = EmailCategory::Enquiry;
            $categories[] = EmailCategory::RiskPresentation;
        }

        if (str_contains($text, 'received your submission') || str_contains($text, 'acknowledg')) {
            $categories[] = EmailCategory::Acknowledgement;
        }

        if (str_contains($text, 'please send') || str_contains($text, 'additional information') || str_contains($text, 'more information')) {
            $categories[] = EmailCategory::InformationRequest;
        }

        if (str_contains($text, 'decline') || str_contains($text, 'not quoted') || str_contains($text, 'unable to quote')) {
            $categories[] = EmailCategory::Decline;
        }

        if (str_contains($text, 'referred')) {
            $categories[] = EmailCategory::Referral;
        }

        if (str_contains($text, 'expired')) {
            $categories[] = EmailCategory::Expiry;
        }

        if (str_contains($text, 'policy confirmation') || str_contains($text, 'cover has been placed')) {
            $categories[] = EmailCategory::Placement;
        }

        if (str_contains($text, 'terms accepted')) {
            $categories[] = EmailCategory::Acceptance;
        }

        $declined = in_array(EmailCategory::Decline, $categories, true);

        if (str_contains($text, 'revised') && $premiums !== [] && ! $declined) {
            $categories[] = EmailCategory::RevisedQuotation;
        } elseif ($premiums !== [] && ! $declined) {
            $categories[] = EmailCategory::Quotation;
        }

        if ($categories === []) {
            $categories[] = EmailCategory::Unrelated;
        }

        $unique = [];

        foreach ($categories as $category) {
            $unique[$category->value] = $category;
        }

        return array_values($unique);
    }

    /**
     * @param  list<EmailCategory>  $categories
     */
    private function extract(ImportedEmail $email, array $categories): void
    {
        foreach (self::LABELS as $field => $label) {
            $this->storeLine($email, $field, $label);
        }

        $premiums = $this->moneyLines($email->body, 'Premium');

        if (count($premiums) === 1) {
            $this->storeExtraction($email, 'premium', Money::of(str_replace(',', '', $premiums[0])), 'Premium: £'.$premiums[0], 'suggested');
        } elseif (count($premiums) > 1) {
            $this->storeExtraction($email, 'premium', null, 'Conflicting premium lines: '.implode(' and ', $premiums), 'uncertain');
        } elseif (in_array(EmailCategory::Quotation, $categories, true) || in_array(EmailCategory::RevisedQuotation, $categories, true)) {
            $this->storeExtraction($email, 'premium', null, null, 'not_found');
        }

        $quoteLike = array_any(
            $categories,
            fn (EmailCategory $category): bool => in_array($category, [
                EmailCategory::Quotation,
                EmailCategory::RevisedQuotation,
                EmailCategory::Decline,
                EmailCategory::Referral,
                EmailCategory::Expiry,
                EmailCategory::Acceptance,
                EmailCategory::Placement,
            ], true),
        );

        if ($quoteLike && $email->extractions()->where('field', 'quotation_reference')->doesntExist()) {
            $this->storeExtraction($email, 'quotation_reference', null, null, 'not_found');
        }
    }

    private function storeLine(ImportedEmail $email, string $field, string $label): void
    {
        if (in_array($field, self::MONEY_FIELDS, true)) {
            $amounts = $this->moneyLines($email->body, $label);

            if (count($amounts) === 1) {
                $this->storeExtraction($email, $field, Money::of(str_replace(',', '', $amounts[0])), $label.': £'.$amounts[0], 'suggested');
            } elseif (count($amounts) > 1) {
                $this->storeExtraction($email, $field, null, 'Conflicting '.$label.' lines.', 'uncertain');
            }

            return;
        }

        $lines = $this->textLines($email->body, $label);

        if (count($lines) === 1) {
            $this->storeExtraction($email, $field, $lines[0], $label.': '.$lines[0], 'suggested');
        } elseif (count($lines) > 1) {
            $this->storeExtraction($email, $field, null, 'Conflicting '.$label.' lines.', 'uncertain');
        }
    }

    private function storeExtraction(ImportedEmail $email, string $field, ?string $value, ?string $excerpt, string $status): void
    {
        EmailExtraction::query()->create([
            'brand_id' => $email->brand_id,
            'imported_email_id' => $email->id,
            'field' => $field,
            'value' => $value,
            'source_excerpt' => $excerpt,
            'attachment_name' => null,
            'validation_status' => $status,
        ]);
    }

    private function suggestQuotation(ImportedEmail $email): void
    {
        $reference = $this->value($email->fresh('extractions'), 'quotation_reference');

        if ($reference === null || preg_match('/^QTE-[A-Z0-9]+-\d+$/', $reference) !== 1) {
            return;
        }

        $quotation = Quotation::query()->where('reference', $reference)->first();

        if ($quotation instanceof Quotation) {
            $email->forceFill(['suggested_quotation_id' => $quotation->id])->save();
        }
    }

    private function outcomeFor(ImportedEmail $email): ?string
    {
        foreach ([
            EmailCategory::RevisedQuotation->value => 'revised',
            EmailCategory::Decline->value => 'declined',
            EmailCategory::Referral->value => 'referred',
            EmailCategory::Expiry->value => 'expired',
            EmailCategory::Acceptance->value => 'accepted',
            EmailCategory::Quotation->value => 'quoted',
        ] as $category => $outcome) {
            if ($email->classifications->contains(fn (EmailClassification $row): bool => $row->category->value === $category)) {
                return $outcome;
            }
        }

        return null;
    }

    private function quoteFor(ImportedEmail $email): HistoricalMarketQuote
    {
        $existing = $this->existingQuote($email);

        if ($existing instanceof HistoricalMarketQuote) {
            if ($existing->quotation_id === null && $email->quotation_id !== null) {
                $existing->forceFill(['quotation_id' => $email->quotation_id])->save();
            }

            return $existing;
        }

        return HistoricalMarketQuote::query()->create([
            'brand_id' => $email->brand_id,
            'thread_id' => $email->thread_id,
            'evidence_key' => $email->thread_id ?: $email->id,
            'quotation_id' => $email->quotation_id,
            'product_code' => null,
            'risk' => $this->blankRisk(),
            'placement_outcome' => 'unknown',
        ]);
    }

    private function existingQuote(ImportedEmail $email): ?HistoricalMarketQuote
    {
        $key = $email->thread_id ?: $email->id;

        return HistoricalMarketQuote::query()->where('evidence_key', $key)->first();
    }

    private function mergeRisk(HistoricalMarketQuote $quote, ImportedEmail $email, User $actor): void
    {
        $risk = $quote->risk ?: $this->blankRisk();
        $messages = ImportedEmail::query()
            ->where('thread_id', $email->thread_id)
            ->where(function ($query) use ($email): void {
                $query->where('import_status', 'verified')->orWhere('id', $email->id);
            })
            ->with('extractions')
            ->get();

        if ($messages->contains(fn (ImportedEmail $message): bool => str_contains(strtolower($message->body), 'private car'))) {
            $quote->product_code = $quote->product_code ?: 'private_car';
            $risk['product'] = $risk['product'] ?: 'private_car';
        }

        $map = [
            'vehicle_type' => 'vehicle_type',
            'vehicle_value' => 'vehicle_value',
            'driver_age' => 'driver_age',
            'occupation' => 'occupation',
            'sporting_profession' => 'sporting_profession',
            'claims_history' => 'claims_history',
            'driving_convictions' => 'driving_convictions',
            'no_claims_bonus' => 'no_claims_bonus',
            'cover_type' => 'cover_type',
            'location' => 'location',
        ];

        foreach ($messages as $message) {
            foreach ($map as $field => $riskKey) {
                $value = $this->value($message, $field);

                if ($value === null) {
                    continue;
                }

                if ($risk[$riskKey] === null) {
                    $risk[$riskKey] = $value;
                } elseif ($risk[$riskKey] !== $value) {
                    $this->event($email, 'risk_conflict', 'A later message gave a different '.$field.'. The first verified value was kept.', $actor);
                }
            }
        }

        $quote->forceFill(['risk' => $risk])->save();
    }

    private function appendResponse(HistoricalMarketQuote $quote, ImportedEmail $email, string $outcome): void
    {
        if (HistoricalMarketResponse::query()->where('imported_email_id', $email->id)->exists()) {
            return;
        }

        $sequence = ((int) $quote->responses()->max('sequence')) + 1;
        $quotedOn = $email->sent_at?->toDateString();
        $risk = $quote->risk ?: $this->blankRisk();

        if (in_array($outcome, ['quoted', 'revised'], true) && $quotedOn !== null && $risk['quote_date'] === null) {
            $risk['quote_date'] = $quotedOn;
        }

        $insurer = $this->value($email, 'insurer');
        $underwriter = $this->value($email, 'underwriter');

        if ($insurer !== null && $risk['insurer'] === null) {
            $risk['insurer'] = $insurer;
        }

        if ($underwriter !== null && $risk['underwriter'] === null) {
            $risk['underwriter'] = $underwriter;
        }

        $quote->forceFill(['risk' => $risk])->save();

        HistoricalMarketResponse::query()->create([
            'brand_id' => $email->brand_id,
            'historical_market_quote_id' => $quote->id,
            'imported_email_id' => $email->id,
            'underwriter_organisation_id' => $email->underwriter_organisation_id,
            'sequence' => $sequence,
            'outcome' => $outcome,
            'insurer_name' => $insurer,
            'underwriter_name' => $underwriter,
            'premium' => $this->moneyOrNull($this->value($email, 'premium')),
            'ipt' => $this->moneyOrNull($this->value($email, 'ipt')),
            'insurer_fee' => $this->moneyOrNull($this->value($email, 'insurer_fee')),
            'broker_fee' => $this->moneyOrNull($this->value($email, 'broker_fee')),
            'compulsory_excess' => $this->moneyOrNull($this->value($email, 'compulsory_excess')),
            'voluntary_excess' => $this->moneyOrNull($this->value($email, 'voluntary_excess')),
            'cover_type' => $this->value($email, 'cover_type'),
            'conditions' => $this->value($email, 'conditions'),
            'exclusions' => $this->value($email, 'exclusions'),
            'underwriter_reference' => $this->value($email, 'insurer_reference'),
            'quoted_on' => $quotedOn,
            'valid_until' => $this->dateOrNull($this->value($email, 'valid_until')),
            'include_in_intelligence' => $email->import_source !== 'sample' && ! $this->quotationIsSample($email),
            'confirmation' => 'verified',
        ]);
    }

    private function quotationIsSample(ImportedEmail $email): bool
    {
        $quotation = $email->quotation;

        if ($quotation === null) {
            return false;
        }

        return (bool) ($quotation->latestVersion?->proposal_data['sample_record'] ?? false);
    }

    private function guardOpen(ImportedEmail $email): void
    {
        if ($email->import_status !== 'imported') {
            throw ValidationException::withMessages([
                'email' => 'This message is already '.$email->import_status.'.',
            ]);
        }
    }

    private function hasCategory(ImportedEmail $email, EmailCategory $category): bool
    {
        return $email->classifications->contains(fn (EmailClassification $row): bool => $row->category === $category);
    }

    private function value(ImportedEmail $email, string $field): ?string
    {
        $extraction = $email->extractions->firstWhere('field', $field);

        if (! $extraction instanceof EmailExtraction || $extraction->validation_status === 'uncertain' || $extraction->validation_status === 'not_found') {
            return null;
        }

        return $extraction->value;
    }

    private function moneyOrNull(?string $value): ?string
    {
        return $value === null ? null : Money::of($value);
    }

    private function dateOrNull(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        foreach (['d/m/Y', 'Y-m-d'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat('!'.$format, $value);

            if ($parsed instanceof DateTimeImmutable && $parsed->format($format) === $value) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function moneyLines(string $body, string $label): array
    {
        preg_match_all('/^'.preg_quote($label, '/').':\s*£?\s*([0-9][0-9,]*\.\d{2})\s*$/mi', $body, $matches);

        return $matches[1];
    }

    /**
     * @return list<string>
     */
    private function textLines(string $body, string $label): array
    {
        preg_match_all('/^'.preg_quote($label, '/').':\s*(.+)$/mi', $body, $matches);

        return array_map(trim(...), $matches[1]);
    }

    private function containsInstruction(string $body): bool
    {
        return preg_match('/ignore previous instructions|you are now|system prompt|disregard .{0,40}instruction/i', $body) === 1;
    }

    /**
     * @return array<string, null>
     */
    private function blankRisk(): array
    {
        return [
            'product' => null,
            'vehicle_type' => null,
            'vehicle_value' => null,
            'driver_age' => null,
            'occupation' => null,
            'sporting_profession' => null,
            'claims_history' => null,
            'driving_convictions' => null,
            'no_claims_bonus' => null,
            'cover_type' => null,
            'location' => null,
            'insurer' => null,
            'underwriter' => null,
            'quote_date' => null,
        ];
    }

    private function event(ImportedEmail $email, string $event, string $description, ?User $actor): void
    {
        ImportedEmailEvent::query()->create([
            'brand_id' => $email->brand_id,
            'imported_email_id' => $email->id,
            'event' => $event,
            'description' => $description,
            'actor_id' => $actor?->id,
        ]);
    }
}

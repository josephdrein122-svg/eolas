<?php

namespace App\Services\Quotes;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Models\Insurer;
use App\Models\InsurerQuoteOption;
use App\Models\Quotation;
use App\Services\ActivityRecorder;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * Writes labelled test results onto the current quotation version.
 * It does not call an insurer and does not replace results already stored.
 */
class InsurerResultFixtures
{
    public function __construct(private ActivityRecorder $activity) {}

    public function load(Quotation $quotation): int
    {
        abort_unless($quotation->source === 'agent', 404);
        $version = $quotation->latestVersion;
        abort_if($version === null, 404);

        if ($version->options()->where('result_source', 'fixture')->exists()) {
            return 0;
        }

        $north = Insurer::query()->where('code', 'DEMO-N')->first();
        $south = Insurer::query()->where('code', 'DEMO-S')->first();

        if ($north === null || $south === null) {
            throw ValidationException::withMessages([
                'fixtures' => 'The demonstration insurers are not available, so no test result was stored.',
            ]);
        }

        $recordedAt = now();
        $rows = [
            $this->row($north->id, InsurerOutcome::Quoted, QuoteStatus::Quoted, [
                'gross_premium' => '1100.00',
                'ipt' => '132.00',
                'fees' => '0.00',
                'broker_fee' => '25.00',
                'total' => Money::sum('1100.00', '132.00', '25.00'),
                'excess' => '500.00',
                'compulsory_excess' => '350.00',
                'voluntary_excess' => '150.00',
                'cover_type' => 'Comprehensive',
                'external_reference' => 'FIXTURE-QUOTED',
                'expires_at' => $recordedAt->copy()->addDays(30),
                'conditions' => ['Test fixture: sample condition supplied with the fixture.'],
                'endorsements' => ['Test fixture endorsement'],
            ]),
            $this->row($south->id, InsurerOutcome::Referred, QuoteStatus::Referred, [
                'reason_code' => 'FIX-REF',
                'reason_text' => 'Test fixture referral: further information was requested.',
                'referral' => [
                    'reason' => 'Test fixture referral: further information was requested.',
                    'reference' => 'FIXTURE-REF-1',
                    'department' => 'Test fixture referrals',
                    'required_information' => 'A sample licensing document.',
                    'instructions' => 'Test fixture instruction. This is not an insurer instruction and cannot be overridden here.',
                ],
                'external_reference' => 'FIXTURE-REFERRED',
            ]),
            $this->row($north->id, InsurerOutcome::Declined, QuoteStatus::Declined, [
                'reason_code' => 'FIX-DEC',
                'reason_text' => 'Test fixture decline: vehicle outside the sample appetite.',
                'external_reference' => 'FIXTURE-DECLINED',
            ]),
            $this->row($south->id, InsurerOutcome::Declined, QuoteStatus::Declined, [
                'external_reference' => 'FIXTURE-DECLINED-NO-REASON',
            ]),
            $this->row($north->id, InsurerOutcome::TechnicalError, QuoteStatus::Draft, [
                'reason_text' => 'Test fixture: the sample connection failed before an insurer decision.',
                'external_reference' => 'FIXTURE-TECHNICAL',
            ]),
            $this->row($south->id, InsurerOutcome::Timeout, QuoteStatus::Draft, [
                'reason_text' => 'Test fixture: the sample request timed out before an insurer decision.',
                'external_reference' => 'FIXTURE-TIMEOUT',
            ]),
            $this->row($north->id, InsurerOutcome::NotAttempted, QuoteStatus::Draft, [
                'external_reference' => 'FIXTURE-NOT-ATTEMPTED',
            ]),
        ];

        foreach ($rows as $row) {
            InsurerQuoteOption::query()->create([
                ...$row,
                'quote_version_id' => $version->id,
                'provider' => null,
                'result_source' => 'fixture',
                'currency' => 'GBP',
                'quoted_at' => $recordedAt,
                'response_data' => [
                    'fixture' => true,
                    'customer_visible' => false,
                    'note' => 'Labelled test fixture. No insurer was contacted.',
                ],
            ]);
        }

        $this->activity->record($quotation, 'quote.fixtures_loaded', 'Labelled test insurer results were stored on this version. No insurer was contacted.', $quotation->customer_id, [
            'result_source' => 'fixture',
            'count' => count($rows),
            'insurer_called' => false,
            'version' => $version->version_number,
        ]);

        return count($rows);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function row(string $insurerId, InsurerOutcome $outcome, QuoteStatus $status, array $extra): array
    {
        return [
            'insurer_id' => $insurerId,
            'outcome' => $outcome,
            'status' => $status,
            ...$extra,
        ];
    }
}

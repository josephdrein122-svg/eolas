<?php

namespace App\Services\Rating;

use App\Integrations\Nvt\MockNvtClient;

/**
 * Builds the NewBusinessQuote request from the foundation taxi answers and
 * keeps every returned insurer result.
 */
class TaxiMockNvtRater implements ProductRater
{
    public function __construct(private MockNvtClient $nvt) {}

    public function code(): string
    {
        return 'taxi';
    }

    public function quote(array $answers): RatingResult
    {
        $request = [
            'message' => 'NewBusinessQuote',
            'vehicle' => [
                'registration' => $answers['registration'] ?? null,
                'make' => $answers['make'] ?? null,
                'model' => $answers['model'] ?? null,
                'year' => $answers['year'] ?? null,
                'fuel' => $answers['fuel'] ?? null,
                'seating_capacity' => $answers['seating_capacity'] ?? null,
            ],
            'cover' => [
                'required' => $answers['cover_required'] ?? null,
                'inception_date' => $answers['inception_date'] ?? null,
            ],
            'drivers' => [[
                'first_name' => $answers['driver_first_name'] ?? null,
                'last_name' => $answers['driver_last_name'] ?? null,
                'date_of_birth' => $answers['driver_date_of_birth'] ?? null,
                'licence_years' => $answers['licence_years'] ?? null,
            ]],
            'licence' => [
                'number' => $answers['taxi_licence_number'] ?? null,
                'authority' => $answers['licensing_authority'] ?? null,
                'employment_status' => $answers['employment_status'] ?? null,
            ],
            'history' => [
                'previous_insurer' => $answers['previous_insurer'] ?? null,
                'ncb_years' => $answers['ncb_years'] ?? null,
            ],
            'underwriting' => [
                'convictions' => $answers['convictions'] ?? null,
                'claims' => $answers['claims'] ?? null,
                'medical_conditions' => $answers['medical_conditions'] ?? null,
            ],
        ];

        return new RatingResult(
            demonstration: true,
            label: 'Mocked NVT responses. These are not insurer quotations.',
            net: null,
            commission: null,
            ipt: null,
            fees: null,
            discount: null,
            total: null,
            options: $this->nvt->newBusinessQuote($request),
        );
    }
}

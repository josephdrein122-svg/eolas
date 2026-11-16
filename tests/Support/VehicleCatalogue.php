<?php

namespace Tests\Support;

use App\Enums\IntegrationProvider;
use App\Models\IntegrationAuditEvent;

class VehicleCatalogue
{
    public static function store(): void
    {
        IntegrationAuditEvent::query()->create([
            'provider' => IntegrationProvider::OpenQuote,
            'operation' => 'getVehicleSpecs',
            'status' => 'ok',
            'response_meta' => [
                'response_xml' => (string) file_get_contents(base_path('tests/Fixtures/open-gi-vehicle-specs.xml')),
            ],
            'occurred_at' => now(),
        ]);
    }
}

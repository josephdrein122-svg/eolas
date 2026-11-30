<?php

namespace Tests\Unit;

use App\Integrations\Nvt\NvtAnswerTranslator;
use PHPUnit\Framework\TestCase;

class NvtAnswerTranslatorTest extends TestCase
{
    public function test_a_confirmed_daytime_location_is_kept_and_a_blank_abi_code_comes_from_the_lookup(): void
    {
        $translator = new NvtAnswerTranslator;
        $prepared = $translator->prepare([
            'abi_code' => '',
            'date_of_birth' => '1984-04-12',
            'resident_since_birth' => 'yes',
            'vehicle_lookup_snapshot' => json_encode(['abi_code' => '12345678']),
        ]);
        $kept = $translator->withoutUnverified([
            'kept_day' => 'Driveway',
            'owner' => 'Depot',
            'legal_type' => '008',
        ], [
            'VehicleKeptNight' => ['4' => 'Driveway'],
            'Keeper' => ['P' => 'Proposer/Policyholder'],
            'CompanyType' => ['001' => 'Sole Trader'],
        ]);

        $this->assertSame('12345678', $prepared['abi_code']);
        $this->assertSame('1984-04-12', $prepared['resident_date']);
        $this->assertSame('Driveway', $kept['answers']['kept_day']);
        $this->assertArrayNotHasKey('owner', $kept['answers']);
        $this->assertArrayNotHasKey('legal_type', $kept['answers']);
        $this->assertCount(2, $kept['messages']);
    }

    public function test_an_all_zero_abi_code_is_not_copied_from_the_lookup(): void
    {
        $prepared = (new NvtAnswerTranslator)->prepare([
            'abi_code' => '',
            'vehicle_lookup_snapshot' => json_encode(['abi_code' => '00000000']),
        ]);

        $this->assertSame('', $prepared['abi_code']);
    }
}

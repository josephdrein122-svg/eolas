<?php

namespace Tests\Unit;

use App\Integrations\Nvt\NvtResponseReader;
use PHPUnit\Framework\TestCase;

class NvtVehicleResponseTest extends TestCase
{
    public function test_preferred_vehicle_fields_win_and_full_response_fills_the_rest(): void
    {
        $vehicle = (new NvtResponseReader)->vehicle([
            'Status' => 'Success',
            'Content' => ['DLVAResult' => [
                'Vehicle' => [
                    'Make' => 'Ford',
                    'Model' => 'Galaxy',
                    'FuelType' => 'Diesel',
                    'Transmission' => 'Manual',
                    'YearOfRegistration' => '2021',
                    'EngineSize' => '1997',
                    'ABICode' => '12345678',
                    'BodyType' => 'Hatchback',
                ],
                'FullResponse' => json_encode([
                    'DataItems' => [
                        'VehicleRegistration' => [
                            'Make' => 'Fallback',
                            'Colour' => 'Blue',
                            'WheelPlan' => '2 AXLE RIGID BODY',
                            'AbiBrokerNetCode' => '99999999',
                        ],
                        'VehicleHistory' => ['ColourChangeDetails' => ['CurrentColour' => 'Red']],
                    ],
                ]),
            ]],
        ]);

        $this->assertSame('Ford', $vehicle['make']);
        $this->assertSame('12345678', $vehicle['abi_code']);
        $this->assertSame('Hatchback', $vehicle['body']);
        $this->assertSame('Blue', $vehicle['colour']);
        $this->assertSame('2 AXLE RIGID BODY', $vehicle['wheel_plan']);
        $this->assertSame('Success', $vehicle['status']);
    }

    public function test_nested_full_response_supplies_fallbacks_when_the_vehicle_object_is_missing(): void
    {
        $vehicle = (new NvtResponseReader)->vehicle([
            'Status' => 'Success',
            'Content' => ['DVLAResult' => [
                'FullResponse' => [
                    'DataItems' => [
                        'VehicleRegistration' => [
                            'Make' => 'Toyota',
                            'Model' => 'Prius',
                            'FuelType' => 'Hybrid',
                            'TransmissionType' => 'Automatic',
                            'YearOfManufacture' => '2019',
                            'EngineCapacity' => '1798',
                            'AbiBrokerNetCode' => '87654321',
                            'WheelPlan' => '2 AXLE RIGID BODY',
                        ],
                        'VehicleHistory' => ['ColourChangeDetails' => ['CurrentColour' => 'Silver']],
                    ],
                ],
            ]],
        ]);

        $this->assertSame('Toyota', $vehicle['make']);
        $this->assertSame('Prius', $vehicle['model']);
        $this->assertSame('Hybrid', $vehicle['fuel']);
        $this->assertSame('Automatic', $vehicle['transmission']);
        $this->assertSame('2019', $vehicle['year']);
        $this->assertSame('1798', $vehicle['engine_size']);
        $this->assertSame('87654321', $vehicle['abi_code']);
        $this->assertSame('Silver', $vehicle['colour']);
    }

    public function test_missing_details_and_invalid_nested_json_do_not_invent_values(): void
    {
        $reader = new NvtResponseReader;
        $missing = $reader->vehicle([
            'Status' => 'Success',
            'Content' => ['DLVAResult' => ['Vehicle' => ['Make' => 'Ford']]],
        ]);
        $invalid = $reader->vehicle([
            'Status' => 'Failed',
            'Content' => ['DLVAResult' => ['FullResponse' => '{not json']],
        ]);
        $unexpected = $reader->vehicle(['Content' => 'vehicle']);

        $this->assertSame('Ford', $missing['make']);
        $this->assertNull($missing['abi_code']);
        $this->assertNull($missing['model']);
        $this->assertNull($invalid['make']);
        $this->assertSame('Failed', $invalid['status']);
        $this->assertNull($unexpected['make']);
        $this->assertNull($unexpected['status']);
    }
}

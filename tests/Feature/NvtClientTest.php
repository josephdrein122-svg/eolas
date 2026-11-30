<?php

namespace Tests\Feature;

use App\Integrations\Nvt\NvtClient;
use App\Integrations\Nvt\NvtQuoteMapper;
use App\Models\IntegrationAuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NvtClientTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_disabled_nvt_client_does_not_call_the_quote_endpoint(): void
    {
        config([
            'integrations.providers.nvt.enabled' => false,
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
        ]);

        $result = app(NvtClient::class)->newBusinessQuote($this->answers(), 'TX-WEB-1001');

        $this->assertFalse($result['called']);
        $this->assertTrue($result['disabled']);
        Http::assertNothingSent();
        $this->assertSame('disabled', IntegrationAuditEvent::query()->where('operation', 'nvt.quote')->value('status'));
        $this->assertFalse(IntegrationAuditEvent::query()->value('request_meta')['live_call_made']);
    }

    public function test_an_enabled_full_quote_posts_the_confirmed_json_document(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.quote_authorised' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.endpoints.uat.quote' => 'https://nvt.test/NewBusinessQuote',
        ]);
        Http::fake([
            'https://nvt.test/NewBusinessQuote' => Http::response([
                'Content' => ['Quotes' => [
                    ['Quote' => ['Insurer' => 'North', 'Premium' => '900.00', 'Status' => 'complete', 'Reference' => 'N-1', 'SchemeName' => 'Scheme A', 'VoluntaryExcess' => '250.00', 'PolicyExcess' => '400.00']],
                    ['Quote' => ['Insurer' => 'South', 'Premium' => '700.00', 'Status' => 'referred', 'Reference' => 'S-1']],
                    ['Quote' => ['Insurer' => 'East', 'Premium' => '0', 'Status' => 'declined', 'Reference' => 'E-1']],
                ]],
            ]),
        ]);

        $result = app(NvtClient::class)->newBusinessQuote($this->completeAnswers(), 'TX-WEB-1001', 'FQT');

        $this->assertFalse($result['called']);
        $missing = implode(' ', $result['missing'] ?? []);
        $this->assertStringContainsString('Where the vehicle is kept during the day has no confirmed NVT code', $missing);
        $this->assertStringContainsString('Registered owner has no confirmed NVT code', $missing);
        Http::assertNothingSent();

        $mapped = app(NvtQuoteMapper::class)->map($this->completeAnswers(), 'TX-WEB-1001', 'FQT');
        $this->assertSame('FQT', $mapped['request']['Source']);
        $this->assertSame('TX', $mapped['request']['Product']);
        $this->assertSame('TX12ABC', $mapped['request']['Vehicles'][0]['Registration']);
        $this->assertSame('N', $mapped['request']['Vehicles'][0]['LeftHandDrive']);
        $this->assertSame('008', $mapped['request']['CompanyDetails'][0]['LegalType']);
        $this->assertSame('PATEL123456AB1CD', $mapped['request']['Drivers'][0]['LicenceNumber']);
        $this->assertSame('500', $mapped['request']['Policies'][0]['VolXS']);
        $this->assertArrayNotHasKey('password', $result);
    }

    public function test_a_quick_quote_is_not_sent_while_its_fixed_codes_are_unanswered(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.quote_authorised' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.endpoints.uat.quote' => 'https://nvt.test/NewBusinessQuote',
        ]);

        $result = app(NvtClient::class)->newBusinessQuote($this->answers(), 'TX-WEB-1001', 'SQT');

        $this->assertFalse($result['called']);
        $this->assertSame('SQT', $result['request']['Source']);
        $this->assertContains('Policies.0.VolXS', $result['missing']);
        Http::assertNothingSent();
    }

    public function test_vehicle_lookup_and_enumerations_stay_disabled_without_a_configured_call(): void
    {
        config(['integrations.providers.nvt.enabled' => false]);

        $vehicle = app(NvtClient::class)->vehicleLookup('ab12 cde');
        $usage = app(NvtClient::class)->enumeration('Usage');
        $unknown = app(NvtClient::class)->enumeration('BindPolicy');

        $this->assertFalse($vehicle['called']);
        $this->assertFalse($usage['called']);
        $this->assertFalse($unknown['called']);
        $this->assertSame('That enumeration is not one of the confirmed taxi lists.', $unknown['message']);
        Http::assertNothingSent();
    }

    public function test_missing_answers_are_not_sent_when_nvt_is_enabled(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.quote_authorised' => true,
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
        ]);
        $result = app(NvtClient::class)->newBusinessQuote($this->answers(), null, 'FQT');

        $this->assertFalse($result['called']);
        $this->assertContains('ExternalReference', $result['missing']);
        $this->assertSame('helen.taxi@example.com', $result['request']['Contact']['EmailAddress']);
        Http::assertNothingSent();
    }

    public function test_authentication_failure_timeout_and_malformed_responses_are_reported(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.quote_authorised' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.vehicle_lookup_enabled' => true,
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
        ]);
        Http::fake([
            'https://nvt.test/getDVLAAPI' => Http::response(['message' => 'rejected'], 401),
        ]);

        $rejected = app(NvtClient::class)->vehicleLookup('AB12 CDE');

        $this->assertSame(401, $rejected['http_status']);
        $this->assertSame('unauthorised', IntegrationAuditEvent::query()->where('operation', 'nvt.vehicle')->value('status'));

        Http::fake([
            'https://nvt.test/getDVLAAPI' => function (): never {
                throw new ConnectionException('cURL error 28: Operation timed out');
            },
        ]);

        $timedOut = app(NvtClient::class)->vehicleLookup('AB12 CDE');

        $this->assertSame('NVT timed out before an insurer decision.', $timedOut['message']);
    }

    public function test_a_response_that_is_not_json_is_not_treated_as_a_quotation(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.quote_authorised' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.vehicle_lookup_enabled' => true,
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
        ]);
        Http::fake([
            'https://nvt.test/getDVLAAPI' => Http::response(' ', 200, ['Content-Type' => 'text/plain']),
        ]);

        $malformed = app(NvtClient::class)->vehicleLookup('AB12 CDE');

        $this->assertSame('NVT returned a response that could not be read.', $malformed['message']);
        $this->assertSame('malformed', IntegrationAuditEvent::query()->where('operation', 'nvt.vehicle')->value('status'));
    }

    public function test_taxi_vehicle_lookup_uses_the_live_endpoint_when_that_environment_is_selected(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.taxi_environment' => 'live',
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'live-user',
            'integrations.providers.nvt.password' => 'live-secret',
            'integrations.providers.nvt.vehicle_lookup_enabled' => true,
            'integrations.providers.nvt.endpoints.live.vehicle' => 'https://nvt.live/getDVLAAPI',
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
        ]);
        Http::fake([
            'https://nvt.live/getDVLAAPI' => Http::response([
                'Status' => 'Success',
                'Content' => ['DLVAResult' => ['Vehicle' => [
                    'Make' => 'Ford',
                    'Model' => 'Galaxy',
                    'ABICode' => '12345678',
                ]]],
            ]),
        ]);

        $result = app(NvtClient::class)->vehicleLookup('AB12 CDE');

        $this->assertTrue($result['called']);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://nvt.live/getDVLAAPI');
        Http::assertNotSent(fn ($request): bool => $request->url() === 'https://nvt.test/getDVLAAPI');
    }

    public function test_vehicle_lookup_and_licensing_use_the_confirmed_json_operations(): void
    {
        config([
            'integrations.providers.nvt.enabled' => true,
            'integrations.providers.nvt.quote_authorised' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.intermediary' => 'riviera',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.vehicle_lookup_enabled' => true,
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
            'integrations.providers.nvt.endpoints.uat.enumeration' => 'https://nvt.test/getEnumerationAPI',
        ]);
        Http::fake([
            'https://nvt.test/getDVLAAPI' => Http::response([
                'Status' => 'Success',
                'Content' => ['DLVAResult' => ['Vehicle' => [
                    'Make' => 'Ford',
                    'Model' => 'Galaxy',
                    'ABICode' => '12345678',
                    'YearOfRegistration' => '2021',
                ]]],
            ]),
            'https://nvt.test/getEnumerationAPI' => Http::response([
                'ok' => true,
                'enumerations' => [
                    ['DE_SHOW' => 'Y', 'DE_SEQ' => 2, 'DE_CODE' => 'BTN', 'DE_DESC' => 'Brighton'],
                    ['DE_SHOW' => 'N', 'DE_SEQ' => 1, 'DE_CODE' => 'HID', 'DE_DESC' => 'Hidden'],
                ],
            ]),
        ]);

        $vehicle = app(NvtClient::class)->vehicleLookup('ab12 cde');
        $authorities = app(NvtClient::class)->licensingAuthorities();

        $this->assertSame('12345678', $vehicle['vehicle']['abi_code']);
        $this->assertSame(['BTN'], array_column($authorities['enumerations'], 'code'));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://nvt.test/getDVLAAPI'
            && str_starts_with($request->header('Authorization')[0] ?? '', 'Basic ')
            && $request['Registration'] === 'AB12 CDE'
            && $request['Intermediary'] === 'riviera');
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://nvt.test/getEnumerationAPI'
            && $request['Type'] === 'TaxiLicenceAuth'
            && $request['Product'] === 'TX'
            && $request['Intermediary'] === 'riviera');
    }

    public function test_vehicle_lookup_can_be_tested_without_enabling_a_quotation(): void
    {
        config([
            'integrations.providers.nvt.enabled' => false,
            'integrations.providers.nvt.vehicle_lookup_enabled' => true,
            'integrations.providers.nvt.environment' => 'uat',
            'integrations.providers.nvt.username' => 'uat-user',
            'integrations.providers.nvt.password' => 'uat-secret',
            'integrations.providers.nvt.endpoints.uat.vehicle' => 'https://nvt.test/getDVLAAPI',
            'integrations.providers.nvt.endpoints.uat.quote' => 'https://nvt.test/NewBusinessQuote',
        ]);
        Http::fake([
            'https://nvt.test/getDVLAAPI' => Http::response([
                'Status' => 'Success',
                'Content' => ['DLVAResult' => ['Vehicle' => ['Make' => 'Ford', 'ABICode' => '12345678']]],
            ]),
        ]);

        $vehicle = app(NvtClient::class)->vehicleLookup('AB12 CDE');
        $quote = app(NvtClient::class)->newBusinessQuote($this->answers(), 'TX-WEB-1001', 'FQT');

        $this->assertTrue($vehicle['called']);
        $this->assertSame('Ford', $vehicle['vehicle']['make']);
        $this->assertFalse($quote['called']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'NewBusinessQuote'));
    }

    /**
     * @return array<string, mixed>
     */
    private function answers(): array
    {
        return [
            'address_line_1' => '18 Kingsway',
            'address_line_2' => 'Brighton',
            'city' => 'East Sussex',
            'postcode' => 'BN1 4GH',
            'email' => 'helen.taxi@example.com',
            'phone' => '01273000000',
            'ncb_years' => 3,
            'inception_date' => '2026-12-01',
            'estimated_value' => '12000',
            'year' => 2021,
            'registration' => 'TX12 ABC',
            'abi_code' => '12345678',
            'licensing_authority' => 'BRIGHTON',
            'licence_date' => '2008-06-01',
            'first_name' => 'Helen',
            'last_name' => 'Cartwright',
            'date_of_birth' => '1984-04-12',
            'usage' => 'public hire',
            'ncb_earned_on' => 'private car',
            'cover_required' => 'comprehensive',
            'kept_overnight' => 'driveway',
            'keeper' => 'proposer',
            'seats' => 6,
            'licence_type' => 'full',
            'marital_status' => 'single',
            'occupation' => 'taxi driver',
            'annual_mileage' => 35000,
            'imported' => 'no',
            'right_hand_drive' => 'yes',
            'ncb_protected' => 'no',
            'gender' => 'Female',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function completeAnswers(): array
    {
        return $this->answers() + [
            'voluntary_excess' => '500',
            'kept_day' => 'depot',
            'owner' => 'company',
            'title' => 'Ms',
            'resident_date' => '1990-01-01',
            'occupation_code' => 'TX1',
            'employment_code' => '999',
            'legal_type' => '008',
            'licence_number' => 'PATEL123456AB1CD',
        ];
    }
}

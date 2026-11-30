<?php

namespace Tests\Unit;

use App\Integrations\Nvt\NvtQuoteMapper;
use App\Integrations\Nvt\NvtResponseReader;
use PHPUnit\Framework\TestCase;

class NvtQuoteMapperTest extends TestCase
{
    public function test_a_full_quote_uses_the_confirmed_document_without_sample_personal_data(): void
    {
        $mapped = (new NvtQuoteMapper)->map($this->completeAnswers(), 'TX-WEB-1001', 'FQT');
        $request = $mapped['request'];

        $this->assertSame([], $mapped['missing']);
        $this->assertSame([], $mapped['unverified_sections']);
        $this->assertSame('FQT', $request['Source']);
        $this->assertSame('TX', $request['Product']);
        $this->assertSame('TX-WEB-1001', $request['ExternalReference']);
        $this->assertSame('TX-WEB-1001', $request['ExternalCustomerRef']);
        $this->assertSame('18 Kingsway', $request['Contact']['HouseName']);
        $this->assertSame('Brighton', $request['Contact']['Address1']);
        $this->assertSame('East Sussex', $request['Contact']['Address3']);
        $this->assertSame('', $request['Contact']['HouseNo']);
        $this->assertSame('008', $request['CompanyDetails'][0]['LegalType']);
        $this->assertSame('comprehensive', $request['Policies'][0]['CoverType']);
        $this->assertSame('N', $request['Policies'][0]['NCBProtected']);
        $this->assertSame('35000', $request['Policies'][0]['PolicyUsages'][0]['TotalMileage']);
        $this->assertSame('30000', $request['Policies'][0]['PolicyUsages'][0]['BusinessMileage']);
        $this->assertNotContains('business_mileage', $mapped['unplaced']);
        $this->assertSame('TX12ABC', $request['Vehicles'][0]['Registration']);
        $this->assertSame('TX', $request['Vehicles'][0]['VehicleType']);
        $this->assertSame('N', $request['Vehicles'][0]['LeftHandDrive']);
        $this->assertSame('N', $request['Vehicles'][0]['Import']);
        $this->assertSame('depot', $request['Vehicles'][0]['VehicleKeptDay']);
        $this->assertSame('company', $request['Vehicles'][0]['Owner']);
        $this->assertSame('P', $request['Drivers'][0]['RelationshipToProposer']);
        $this->assertSame('Female', $request['Drivers'][0]['Person']['Sex']);
        $this->assertSame('1990-01-01', $request['Drivers'][0]['Person']['ResidentDate']);
        $this->assertSame('B', $request['Drivers'][0]['Qualifications'][0]['QualificationCode']);
        $this->assertSame('PATEL123456AB1CD', $request['Drivers'][0]['LicenceNumber']);
        $this->assertSame('Ms', $request['Drivers'][0]['Person']['Title']);
        $this->assertSame('TX1', $request['Drivers'][0]['Person']['MainOccupation']);
        $this->assertSame('999', $request['Drivers'][0]['Person']['MainEmployment']);
        $this->assertSame('008', $request['CompanyDetails'][0]['LegalType']);
        $this->assertSame('500', $request['Policies'][0]['VolXS']);
        $this->assertArrayNotHasKey('registrationNumber', $request);
        $this->assertContains('private_mileage', $mapped['unplaced']);
        $this->assertContains('accidents', $mapped['unplaced']);
        $this->assertNotContains('Drivers.LicenceNumber', $mapped['omitted']);
        $this->assertNotContains('Policies.VolXS', $mapped['omitted']);
        $this->assertNotContains('CompanyDetails.LegalType', $mapped['omitted']);
        $this->assertNotContains('Drivers.Person.ResidentDate', $mapped['omitted']);
        $this->assertContains('Source', (new NvtQuoteMapper)->map($this->completeAnswers(), 'TX-WEB-1001', null)['missing']);
    }

    public function test_a_full_quote_does_not_invent_licence_occupation_residency_or_excess(): void
    {
        $mapped = (new NvtQuoteMapper)->map($this->answers(), 'TX-WEB-1001', 'FQT');
        $encoded = (string) json_encode($mapped['request']);

        $this->assertContains('Policies.0.VolXS', $mapped['missing']);
        $this->assertNotContains('Drivers.0.LicenceNumber', $mapped['missing']);
        $this->assertContains('Drivers.LicenceNumber', $mapped['omitted']);
        $this->assertArrayNotHasKey('LicenceNumber', $mapped['request']['Drivers'][0]);
        $this->assertContains('Drivers.0.Person.ResidentDate', $mapped['missing']);
        $this->assertContains('Drivers.0.Person.MainOccupation', $mapped['missing']);
        $this->assertContains('CompanyDetails.0.LegalType', $mapped['missing']);
        $this->assertStringNotContainsString('AAAPY559037VB9SV', $encoded);
        $this->assertStringNotContainsString('D34', $encoded);
        $this->assertStringNotContainsString('562', $encoded);
        $this->assertStringNotContainsString('003', $encoded);
        $this->assertArrayNotHasKey('ResidentDate', $mapped['request']['Drivers'][0]['Person']);
    }

    public function test_a_quick_quote_keeps_source_sqt_and_does_not_use_the_short_script_defaults(): void
    {
        $answers = $this->answers();
        $answers['annual_mileage'] = 12000;
        $quick = (new NvtQuoteMapper)->map($answers, 'TX-WEB-1001', 'sqt');
        $request = $quick['request'];

        $this->assertSame('SQT', $request['Source']);
        $this->assertSame('Female', $request['Drivers'][0]['Person']['Sex']);
        $this->assertSame('comprehensive', $request['Policies'][0]['CoverType']);
        $this->assertSame('12000', $request['Policies'][0]['PolicyUsages'][0]['TotalMileage']);
        $this->assertContains('Policies.0.VolXS', $quick['missing']);
        $this->assertArrayNotHasKey('LicenceNumber', $request['Drivers'][0]);

        $answers['voluntary_excess'] = '150';
        $complete = (new NvtQuoteMapper)->map($answers, 'TX-WEB-1001', 'SQT');

        $this->assertSame([], $complete['missing']);
        $this->assertSame('150', $complete['request']['Policies'][0]['VolXS']);
        $this->assertNotContains('Policies.VolXS', $complete['omitted']);
    }

    public function test_every_insurer_result_is_kept_in_the_received_order(): void
    {
        $quotes = (new NvtResponseReader)->quotes([
            'bestQuote' => ['insurer' => 'Cheapest', 'premium' => '100.00', 'status' => 'quoted'],
            'raw' => ['Content' => [
                'QuoteID' => 'Q-1001',
                'Quotes' => [
                    ['insurer' => 'North', 'premium' => '900.00', 'status' => 'complete'],
                    ['insurer' => 'South', 'premium' => '700.00', 'status' => 'Decline'],
                    ['insurer' => 'Refer', 'premium' => '800.00', 'status' => 'referred'],
                ],
            ]],
        ]);

        $this->assertSame(['North', 'South', 'Refer'], array_column($quotes, 'insurer'));
        $this->assertSame(['quoted', 'declined', 'referred'], array_column($quotes, 'status'));
        $this->assertSame('700.00', $quotes[1]['premium']);
        $this->assertSame('Q-1001', $quotes[0]['quote_id']);
    }

    public function test_confirmed_excess_and_scheme_fields_are_kept_with_each_result(): void
    {
        $quotes = (new NvtResponseReader)->quotes([
            'Content' => ['Quotes' => [
                ['Quote' => [
                    'Insurer' => 'North',
                    'Premium' => '900.00',
                    'Status' => 'complete',
                    'SchemeName' => 'Taxi scheme',
                    'VoluntaryExcess' => '200.00',
                    'PolicyExcess' => '350.00',
                    'Reference' => 'Q-200',
                ]],
                ['Quote' => [
                    'Insurer' => 'East',
                    'Premium' => '0',
                    'Status' => 'declined',
                    'Reference' => 'Q-201',
                ]],
            ]],
        ]);

        $this->assertSame(['North', 'East'], array_column($quotes, 'insurer'));
        $this->assertSame('Taxi scheme', $quotes[0]['scheme']);
        $this->assertSame('200.00', $quotes[0]['voluntary_excess']);
        $this->assertSame('350.00', $quotes[0]['policy_excess']);
        $this->assertSame('Q-200', $quotes[0]['quote_id']);
        $this->assertSame('declined', $quotes[1]['status']);
        $this->assertNull($quotes[1]['premium']);
    }

    public function test_a_filter_decline_with_no_price_is_not_stored_as_a_premium(): void
    {
        $quotes = (new NvtResponseReader)->quotes([
            'Status' => 'Success',
            'TransactionID' => 1957,
            'Content' => [
                'QuoteID' => 697428,
                'Quotes' => [[
                    'Quote' => [
                        'Status' => 'Filter Decline',
                        'Insurer' => 'KinetiQ (Courier)',
                        'Premium' => '0',
                        'Reference' => '',
                        'SchemeName' => 'JMICO',
                        'StatusMessage' => 'no scheme product for this vehicle type (PC)',
                    ],
                ]],
            ],
        ]);

        $this->assertSame('declined', $quotes[0]['status']);
        $this->assertNull($quotes[0]['premium']);
        $this->assertSame('Filter Decline', $quotes[0]['provider_status']);
        $this->assertSame('no scheme product for this vehicle type (PC)', $quotes[0]['reason']);
        $this->assertSame('697428', $quotes[0]['nvt_quote_id']);
        $this->assertSame('1957', $quotes[0]['transaction_id']);
    }

    public function test_scheme_results_are_kept_without_the_aggregate_premium(): void
    {
        $quotes = (new NvtResponseReader)->quotes([
            'REQUEST' => [
                'RESULT' => [[
                    'RS_INSURER' => 'G2i',
                    'RS_SCHEMENAME' => 'KGM NVT IHP',
                    'RS_PREMIUM' => '2131.1',
                    'RS_STATUS' => 'Complete',
                    'RS_FEE' => '100',
                    'SCHEMERESULT' => [
                        [
                            'RSS_INSURER' => 'ERS Private Car',
                            'RSS_SCHEMENAME' => 'ERSPC',
                            'RSS_PREMIUM' => '0',
                            'RSS_STATUS' => 'Decline',
                            'RSS_STATUSMESSAGE' => 'Filter Fail',
                            'RSS_REFERENCE' => '3543717261',
                        ],
                        [
                            'RSS_INSURER' => 'Sabre 7.5%',
                            'RSS_SCHEMENAME' => 'Sa75',
                            'RSS_PREMIUM' => '0',
                            'RSS_STATUS' => 'Decline',
                            'RSS_STATUSMESSAGE' => 'No Prices found',
                        ],
                        [
                            'RSS_INSURER' => 'Sabre Full Cycle EDI',
                            'RSS_SCHEMENAME' => 'SaFC',
                            'RSS_PREMIUM' => '0',
                            'RSS_STATUS' => 'Decline',
                            'RSS_STATUSMESSAGE' => 'No Prices found',
                        ],
                        [
                            'RSS_INSURER' => 'G2I KGM',
                            'RSS_SCHEMENAME' => 'KGM NVT IHP',
                            'RSS_PREMIUM' => '2031.1',
                            'RSS_STATUS' => 'Complete',
                            'RSS_POLXS' => '500',
                            'RSS_VOLXS' => '250',
                            'RSS_FEE' => '100',
                            'RSS_INSPREMTAX' => '217.62',
                            'RSS_REFERENCE' => '6716098790',
                        ],
                    ],
                    'VEHICLERESULT' => [[
                        'VRS_INSURER' => 'G2i',
                        'VRS_SCHEMENAME' => 'KGM NVT IHP',
                        'VRS_PREMIUM' => '2131.1',
                        'VRS_STATUS' => 'Complete',
                    ]],
                ]],
            ],
        ]);

        $this->assertSame(['ERS Private Car', 'Sabre 7.5%', 'Sabre Full Cycle EDI', 'G2I KGM'], array_column($quotes, 'insurer'));
        $this->assertSame(['declined', 'declined', 'declined', 'quoted'], array_column($quotes, 'status'));
        $this->assertSame('2031.10', $quotes[3]['premium']);
        $this->assertSame('100.00', $quotes[3]['fees']);
        $this->assertSame('217.62', $quotes[3]['ipt']);
        $this->assertSame('500.00', $quotes[3]['policy_excess']);
        $this->assertSame('250.00', $quotes[3]['voluntary_excess']);
        $this->assertSame('6716098790', $quotes[3]['quote_id']);
        $this->assertSame('KGM NVT IHP', $quotes[3]['scheme']);
        $this->assertSame('Filter Fail', $quotes[0]['reason']);
        $this->assertNotContains('2131.10', array_column($quotes, 'premium'));
        $this->assertSame([], $quotes[3]['source']);
    }

    public function test_an_unrecognised_scheme_value_is_kept_with_the_quotation(): void
    {
        $quotes = (new NvtResponseReader)->quotes([
            'SCHEMERESULT' => [[
                'RSS_INSURER' => 'Eridge',
                'RSS_PREMIUM' => '10',
                'RSS_STATUS' => 'Complete',
                'RSS_BROKERFEE' => '4.50',
            ]],
        ]);

        $this->assertSame('10.00', $quotes[0]['premium']);
        $this->assertSame(['RSS_BROKERFEE' => '4.50'], $quotes[0]['source']);
    }

    public function test_optional_cover_is_kept_from_the_panel(): void
    {
        $addons = (new NvtResponseReader)->addons([
            'Content' => ['AddOns' => [
                ['AddOn' => ['Name' => 'Breakdown Cover', 'Code' => 'BDC', 'Included' => 'N', 'Premium' => '95.20', 'Description' => 'Roadside assistance']],
                ['AddOn' => ['Name' => 'Public Liability', 'Code' => 'PL', 'Included' => 'Y', 'Premium' => '0']],
                ['AddOn' => ['Name' => 'Protected Excess of &pound;500', 'Code' => 'PE500', 'Included' => 'N', 'Premium' => '40']],
            ]],
        ]);

        $this->assertSame('Breakdown Cover', $addons[0]['name']);
        $this->assertFalse($addons[0]['included']);
        $this->assertSame('95.20', $addons[0]['premium']);
        $this->assertTrue($addons[1]['included']);
        $this->assertSame('Protected Excess of £500', $addons[2]['name']);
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
            'private_mileage' => 5000,
            'business_mileage' => 30000,
            'abi_code' => '12345678',
            'postcode' => 'BN1 4GH',
            'email' => 'helen.taxi@example.com',
            'phone' => '01273000000',
            'ncb_years' => 3,
            'inception_date' => '2026-12-01',
            'estimated_value' => '12000',
            'year' => 2021,
            'registration' => 'TX12 ABC',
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
            'qualifications' => 'yes',
            'qualification_details' => 'B',
            'accidents' => 'no',
            'convictions' => 'no',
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

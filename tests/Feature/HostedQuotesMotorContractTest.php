<?php

namespace Tests\Feature;

use App\Integrations\HostedQuotes\HostedQuotesException;
use App\Integrations\HostedQuotes\HostedQuotesQuoteResponse;
use App\Integrations\HostedQuotes\HostedQuotesRequestXml;
use App\Integrations\HostedQuotes\SendToBrokerRequest;
use App\Integrations\HostedQuotes\SendToBrokerResponse;
use App\Services\Commercial\PostcodePattern;
use App\Services\Motor\MotorJourneyAnswers;
use App\Services\Motor\MotorMakeLookup;
use App\Services\Motor\MotorRatingReadiness;
use App\Services\Motor\MotorRiskXml;
use Tests\TestCase;

class HostedQuotesMotorContractTest extends TestCase
{
    public function test_a_retrieved_abi_code_is_written_as_an_attribute_and_the_vt_attribute_is_not(): void
    {
        $built = app(MotorRiskXml::class)->build(['owner' => '1'], null, null, [
            'owner' => ['abi_code' => '1', 'vt' => '8', 'vt_code' => 'PRO'],
            'fuel' => ['abi_code' => '', 'vt' => '2', 'vt_code' => 'P'],
            'occupation' => ['abi_code' => 'C89', 'vt' => '1531', 'vt_code' => 'ZoC'],
        ]);

        $this->assertStringContainsString('<OccType abiCode="C89"/>', $built['xml']);
        $this->assertStringNotContainsString('BusType', $built['xml']);
        $this->assertStringNotContainsString('FullPart', $built['xml']);
        $this->assertStringContainsString('<Owner abiCode="1"/>', $built['xml']);
        $this->assertStringNotContainsString('FuelType', $built['xml']);
        $this->assertStringNotContainsString('vt=', $built['xml']);
        $this->assertStringNotContainsString('ZoC', $built['xml']);
        $this->assertStringNotContainsString('PRO', $built['xml']);
        $this->assertNotEmpty($built['blockers']);

        $plain = app(MotorRiskXml::class)->build(['owner' => '1']);
        $this->assertStringNotContainsString('Owner', $plain['xml']);

        $xsd = resource_path('schemas/open-gi/HostedQuoteRiskMotor.xsd');

        if (is_file($xsd)) {
            config(['integrations.providers.hosted_quotes.motor_xsd' => $xsd]);
            $checked = app(MotorRiskXml::class)->build(['registration' => 'DEV24 JNY'], null, null, [
                'owner' => ['abi_code' => '1', 'vt' => '8', 'vt_code' => 'PRO'],
            ]);
            $this->assertTrue($checked['schema_valid'], implode(' ', $checked['schema_errors']));
        }
    }

    public function test_an_employed_occupation_writes_the_selected_business_and_full_time_codes(): void
    {
        $employed = app(MotorRiskXml::class)->build([
            'employment_status' => 'E',
            'occupation' => '225',
            'industry' => 'office services',
            'employer_business_type' => '510',
            'occupation_full_time' => 'N',
        ], null, null, [
            'employment_status' => ['abi_code' => 'E', 'vt_code' => 'E'],
            'occupation' => ['abi_code' => '225', 'vt_code' => '225'],
            'employer_business_type' => ['abi_code' => '510', 'vt_code' => '510'],
            'occupation_full_time' => ['abi_code' => 'N', 'vt_code' => 'N'],
        ]);

        $this->assertStringContainsString('<EmpStat abiCode="E"/>', $employed['xml']);
        $this->assertStringContainsString('<OccType abiCode="225"/>', $employed['xml']);
        $this->assertStringContainsString('<BusType abiCode="510"/>', $employed['xml']);
        $this->assertStringContainsString('<FullPart abiCode="N"/>', $employed['xml']);
        $this->assertStringNotContainsString('office services', $employed['xml']);
        $this->assertStringNotContainsString('abiCode="432"', $employed['xml']);
        $this->assertStringNotContainsString('abiCode="Y"', $employed['xml']);
        $this->assertFalse(collect($employed['missing'])->contains(fn (string $gap): bool => str_contains($gap, 'Employer\'s business')));

        $incomplete = app(MotorRiskXml::class)->build([
            'employment_status' => 'E',
            'occupation' => '225',
        ], null, null, [
            'employment_status' => ['abi_code' => 'E', 'vt_code' => 'E'],
            'occupation' => ['abi_code' => '225', 'vt_code' => '225'],
        ]);
        $this->assertStringNotContainsString('BusType', $incomplete['xml']);
        $this->assertStringNotContainsString('FullPart', $incomplete['xml']);
        $this->assertTrue(collect($incomplete['missing'])->contains(fn (string $gap): bool => str_contains($gap, 'Employer\'s business')));
        $this->assertTrue(collect($incomplete['missing'])->contains(fn (string $gap): bool => str_contains($gap, 'Full-time')));

        $retired = app(MotorRiskXml::class)->build([
            'employment_status' => 'R',
            'occupation' => 'R01',
        ], null, null, [
            'employment_status' => ['abi_code' => 'R', 'vt_code' => 'R'],
            'occupation' => ['abi_code' => 'R01', 'vt_code' => 'R01'],
        ]);
        $this->assertFalse(collect($retired['missing'])->contains(fn (string $gap): bool => str_contains($gap, 'Employer\'s business')));

        $xsd = resource_path('schemas/open-gi/HostedQuoteRiskMotor.xsd');

        if (is_file($xsd)) {
            config(['integrations.providers.hosted_quotes.motor_xsd' => $xsd]);
            $checked = app(MotorRiskXml::class)->build(['registration' => 'DEV24 JNY'], null, null, [
                'employment_status' => ['abi_code' => 'E', 'vt_code' => 'E'],
                'occupation' => ['abi_code' => '225', 'vt_code' => '225'],
                'employer_business_type' => ['abi_code' => '510', 'vt_code' => '510'],
                'occupation_full_time' => ['abi_code' => 'N', 'vt_code' => 'N'],
            ]);
            $this->assertTrue($checked['schema_valid'], implode(' ', $checked['schema_errors']));
        }
    }

    public function test_quote_workings_keep_a_cdlerr_message_beside_the_host_reason(): void
    {
        $parsed = app(HostedQuotesQuoteResponse::class)->parse(<<<'XML'
<Response>
 <QuoteRequest Id="99">
  <Quotes ref="RIV-EXAMPLE">
   <Quote seq="11">
    <Premium>0</Premium>
    <InsurerName>ABC Insurance</InsurerName>
    <SchemeID>243</SchemeID>
    <ReferOrRefuse>REFUSE</ReferOrRefuse>
    <ReferOrRefuseReason>BASE RATE</ReferOrRefuseReason>
    <Workings>CDLERR: Error reason(s): Occupation Employers Business Not Input, Declines Found</Workings>
   </Quote>
  </Quotes>
 </QuoteRequest>
</Response>
XML);

        $this->assertSame('BASE RATE', $parsed['outcomes'][0]['decision_reason']);
        $this->assertSame('CDLERR: Error reason(s): Occupation Employers Business Not Input, Declines Found', $parsed['outcomes'][0]['workings']);
    }

    public function test_the_motor_quote_request_uses_the_guide_shape_and_does_not_invent_an_identifier(): void
    {
        $xml = app(HostedQuotesRequestXml::class)->motorQuote('SampleAgg', 'OGI001', '99');

        $this->assertStringContainsString('<Product>Motor</Product>', $xml);
        $this->assertStringContainsString('<RequestorID>SampleAgg</RequestorID>', $xml);
        $this->assertStringContainsString('<Quote Id="99">', $xml);
        $this->assertStringContainsString('<BrokerReference>OGI001</BrokerReference>', $xml);
        $this->assertStringNotContainsString('SelectList', $xml);

        $selected = app(HostedQuotesRequestXml::class)->motorQuote('SampleAgg', 'OGI001', '99', '4');
        $this->assertStringContainsString('<SelectList>4</SelectList>', $selected);

        try {
            app(HostedQuotesRequestXml::class)->motorQuote('SampleAgg', 'OGI001', '99', 'NUDC');
            $this->fail('A scheme code was accepted as a SelectList.');
        } catch (HostedQuotesException $exception) {
            $this->assertSame('select_list_unverified', $exception->classification);
        }

        $this->expectException(HostedQuotesException::class);
        app(HostedQuotesRequestXml::class)->motorQuote('SampleAgg', 'OGI001', '');
    }

    public function test_a_get_quote_response_keeps_a_refusal_separate_from_a_premium(): void
    {
        $parsed = app(HostedQuotesQuoteResponse::class)->parse(<<<'XML'
<Response>
 <QuoteRequest ChargeBasis="P" Id="99" brokerRef="OGI001">
  <Quotes ref="OQT-0003FE">
   <Quote seq="1">
    <Premium>369.54</Premium>
    <VolXS>200</VolXS>
    <TotalXS>300</TotalXS>
    <InsurerName>CGNU Insurance</InsurerName>
    <SchemeReference>NUDC</SchemeReference>
    <SchemeID>6</SchemeID>
    <GuaranteeFlag>G</GuaranteeFlag>
    <eSuccess>FPR,IQS</eSuccess>
   </Quote>
   <Quote seq="3">
    <InsurerName>Broker Direct</InsurerName>
    <SchemeReference>NUFG</SchemeReference>
    <SchemeID>19</SchemeID>
    <ReferOrRefuse>REFUSE</ReferOrRefuse>
    <ReferOrRefuseReason>DRIVERS AGE</ReferOrRefuseReason>
   </Quote>
  </Quotes>
 </QuoteRequest>
</Response>
XML);

        $this->assertSame('99', $parsed['request_id']);
        $this->assertSame('OQT-0003FE', $parsed['quote_reference']);
        $this->assertNotSame($parsed['request_id'], $parsed['quote_reference']);
        $this->assertSame('quoted', $parsed['outcomes'][0]['outcome']);
        $this->assertSame('369.54', $parsed['outcomes'][0]['premium']);
        $this->assertSame('1', $parsed['outcomes'][0]['sequence']);
        $this->assertSame('refuse', $parsed['outcomes'][1]['outcome']);
        $this->assertNull($parsed['outcomes'][1]['premium']);
        $this->assertNull($parsed['outcomes'][1]['display_premium']);
        $this->assertSame('3', $parsed['outcomes'][1]['sequence']);
        $this->assertSame('G', $parsed['outcomes'][0]['guarantee_flag']);
        $this->assertSame('FPR,IQS', $parsed['outcomes'][0]['provider_marker']);
    }

    public function test_a_historical_multi_insurer_response_keeps_a_premium_separate_from_each_refusal(): void
    {
        $parsed = app(HostedQuotesQuoteResponse::class)->parse(<<<'XML'
<Response>
 <QuoteRequest ChargeBasis="P" Id="99" brokerRef="HISTORICAL">
  <Quotes>
   <Quote seq="1">
    <Premium>2142.56</Premium>
    <InsurerName>Sabre</InsurerName>
   </Quote>
   <Quote seq="2">
    <InsurerName>Eridge</InsurerName>
    <ReferOrRefuse>REFUSE</ReferOrRefuse>
    <ReferOrRefuseReason>BASE RATE</ReferOrRefuseReason>
   </Quote>
   <Quote seq="3">
    <InsurerName>MHR Hire</InsurerName>
    <ReferOrRefuse>REFUSE</ReferOrRefuse>
    <ReferOrRefuseReason>BASE RATE</ReferOrRefuseReason>
   </Quote>
   <Quote seq="4">
    <InsurerName>ERS</InsurerName>
    <ReferOrRefuse>REFUSE</ReferOrRefuse>
    <ReferOrRefuseReason>BASE RATE</ReferOrRefuseReason>
   </Quote>
   <Quote seq="5">
    <InsurerName>KGM Taxi</InsurerName>
    <ReferOrRefuse>REFUSE</ReferOrRefuse>
    <ReferOrRefuseReason>BASE RATE</ReferOrRefuseReason>
   </Quote>
  </Quotes>
 </QuoteRequest>
</Response>
XML);

        $this->assertSame('99', $parsed['request_id']);
        $this->assertNull($parsed['quote_reference']);
        $this->assertCount(5, $parsed['outcomes']);
        $this->assertSame(['Sabre', 'Eridge', 'MHR Hire', 'ERS', 'KGM Taxi'], array_column($parsed['outcomes'], 'insurer'));
        $this->assertSame(['1', '2', '3', '4', '5'], array_column($parsed['outcomes'], 'sequence'));
        $this->assertSame('quoted', $parsed['outcomes'][0]['outcome']);
        $this->assertSame('2142.56', $parsed['outcomes'][0]['premium']);
        $this->assertSame('2142.56', $parsed['outcomes'][0]['display_premium']);
        $this->assertSame('mixed', $parsed['result']);
        $this->assertSame('refusal', $parsed['outcomes'][1]['classification']);

        foreach (array_slice($parsed['outcomes'], 1) as $outcome) {
            $this->assertSame('refuse', $outcome['outcome']);
            $this->assertNull($outcome['premium']);
            $this->assertNull($outcome['display_premium']);
            $this->assertSame('BASE RATE', $outcome['decision_reason']);
        }
    }

    public function test_an_unmodelled_quote_child_is_kept_apart_from_the_premium(): void
    {
        $parsed = app(HostedQuotesQuoteResponse::class)->parse(<<<'XML'
<Response>
 <QuoteRequest Id="99">
  <Quotes ref="OQT-0003FE">
   <Quote seq="1">
    <Premium>369.54</Premium>
    <IPT>44.34</IPT>
    <AdminFee>kept</AdminFee>
   </Quote>
  </Quotes>
 </QuoteRequest>
</Response>
XML);

        $this->assertSame('369.54', $parsed['outcomes'][0]['premium']);
        $this->assertSame('44.34', $parsed['outcomes'][0]['ipt']);
        $this->assertSame([['name' => 'AdminFee', 'value' => 'kept']], $parsed['outcomes'][0]['provider_fields']);
        $this->assertSame('quoted', $parsed['result']);
        $this->assertSame('OQT-0003FE', $parsed['quote_reference']);
        $this->assertSame('1', $parsed['outcomes'][0]['sequence']);
    }

    public function test_send_to_broker_builds_the_documented_import_and_does_not_send_it(): void
    {
        $builder = app(SendToBrokerRequest::class);
        $missing = $builder->build('SampleAgg', 'OQT-NPWM404', '3', null);

        $this->assertNull($missing['xml']);
        $this->assertFalse($missing['sent']);

        $instream = $builder->build('SampleAgg', 'OQT-NPWM404', '3', 'instream');
        $xstream = $builder->build('SampleAgg', 'OQT-NPWM404', '3', 'xstream');

        $this->assertFalse($instream['sent']);
        $this->assertStringContainsString('<Quote ref="OQT-NPWM404" seq="3"/>', (string) $instream['xml']);
        $this->assertStringContainsString('<Exec>WEB</Exec>', (string) $instream['xml']);
        $this->assertStringNotContainsString('create-brooms', (string) $instream['xml']);
        $this->assertStringContainsString('<char20.1>create-apm</char20.1>', (string) $xstream['xml']);
        $this->assertStringNotContainsString('create-brooms', (string) $xstream['xml']);

        $response = app(SendToBrokerResponse::class);
        $delivered = $response->parse('<Response><Status><State>S</State><Description>Delivered Successfully</Description><APMPolicyReference>FODX001PC1</APMPolicyReference></Status></Response>');
        $queued = $response->parse('<Response><Status><State>Q</State><Description>Queued</Description></Status></Response>');
        $retrieval = $response->parseRetrieval('<Response><ImportStatus><import seq="4"><State>U</State><Description>Undeliverable</Description></import></ImportStatus></Response>');

        $this->assertSame('delivered', $delivered['status']);
        $this->assertSame('FODX001PC1', $delivered['import_reference']);
        $this->assertFalse($delivered['policy_issued']);
        $this->assertSame('queued', $queued['status']);
        $this->assertSame('undeliverable', $retrieval[0]['status']);
        $this->assertFalse($retrieval[0]['policy_issued']);
    }

    public function test_an_open_gi_short_code_is_written_as_text_and_a_missing_abi_code_blocks_the_field(): void
    {
        $built = app(MotorRiskXml::class)->build([
            'convictions' => 'Y',
            'conviction_details' => 'SP',
            'vehicle_modified' => 'Y',
            'modification_details' => 'AL',
            'fuel' => 'P',
        ], null, null, [
            'conviction_details' => ['abi_code' => '', 'vt' => '1', 'vt_code' => 'SP'],
            'modification_details' => ['abi_code' => '', 'vt' => '1', 'vt_code' => 'AL'],
            'fuel' => ['abi_code' => '', 'vt' => '1', 'vt_code' => 'P'],
        ]);

        $this->assertStringContainsString('<OffenceCode>SP</OffenceCode>', $built['xml']);
        $this->assertStringContainsString('<Description>AL</Description>', $built['xml']);
        $this->assertStringNotContainsString('FuelType', $built['xml']);
        $this->assertStringNotContainsString('vt=', $built['xml']);
        $this->assertStringNotContainsString('<P>', $built['xml']);
        $this->assertTrue(collect($built['blockers'])->contains(fn (string $blocker): bool => str_contains($blocker, 'Fuel')));
    }

    public function test_a_sentinel_or_refused_premium_is_not_a_display_price(): void
    {
        $parser = app(HostedQuotesQuoteResponse::class);
        $sentinel = $parser->parse('<Response><QuoteRequest><Quotes><Quote seq="1"><Premium>1.00</Premium><InsurerName>Example</InsurerName></Quote></Quotes></QuoteRequest></Response>');
        $refused = $parser->parse('<Response><QuoteRequest><Quotes><Quote seq="2"><Premium>50</Premium><ReferOrRefuse>REFER</ReferOrRefuse><InsurerName>Example</InsurerName></Quote></Quotes></QuoteRequest></Response>');

        $this->assertNull($sentinel['outcomes'][0]['display_premium']);
        $this->assertSame('not_recorded', $sentinel['outcomes'][0]['outcome']);
        $this->assertNull($refused['outcomes'][0]['display_premium']);
        $this->assertSame('refer', $refused['outcomes'][0]['outcome']);
        $this->assertSame('referral', $refused['outcomes'][0]['classification']);
        $this->assertSame('no_price', $sentinel['result']);
        $this->assertSame('referral', $refused['result']);

        $providerWords = $parser->parse('<Response><QuoteRequest Id="99"><Quotes ref="URIV-EXAMPLE"><Quote seq="1"><InsurerName>Sabre</InsurerName><SchemeReference>SaT</SchemeReference><ReferOrRefuse>REFER TO COMPANY</ReferOrRefuse><ReferOrRefuseReason>DRIVERS</ReferOrRefuseReason></Quote><Quote seq="2"><InsurerName>Eridge</InsurerName><ReferOrRefuse>REFUSED</ReferOrRefuse><ReferOrRefuseReason>BASE RATE</ReferOrRefuseReason></Quote></Quotes></QuoteRequest></Response>');

        $this->assertSame('referral', $providerWords['outcomes'][0]['classification']);
        $this->assertSame('refusal', $providerWords['outcomes'][1]['classification']);
        $this->assertNull($providerWords['outcomes'][0]['display_premium']);
        $this->assertNull($providerWords['outcomes'][1]['display_premium']);
        $this->assertSame('mixed', $providerWords['result']);

        $validation = $parser->parse('<Response><Error><Id>3018</Id><Message>Invalid SelectList Value</Message></Error></Response>');
        $empty = $parser->parse('<Response><QuoteRequest Id="99"><Quotes></Quotes></QuoteRequest></Response>');

        $this->assertSame('provider_validation', $validation['result']);
        $this->assertSame('3018', $validation['provider_code']);
        $detailed = $parser->parse('<Response><Error><Id>3011</Id><Message>Quote failure</Message><Details>Failed Quote: Invalid car code. Reason:No car code entered in quote data.</Details></Error></Response>');
        $this->assertSame('3011', $detailed['provider_code']);
        $this->assertStringContainsString('No car code entered', (string) $detailed['provider_message']);
        $this->assertSame([], $validation['outcomes']);
        $this->assertSame('no_price', $empty['result']);
        $this->assertSame([], $empty['outcomes']);

        $historical = $parser->parse(<<<'XML'
<Response>
    <QuoteRequest Id="99" brokerRef="RIVI1031" ChargeBasis="P">
        <Quotes ref="RIV-CBD33DJ30">
            <Quote seq="1">
                <Premium>1158.60</Premium>
                <VolXS>100</VolXS>
                <TotalXS>450.00</TotalXS>
                <IPTAmount>124.14</IPTAmount>
                <PreIPTPremium>1034.46</PreIPTPremium>
                <GuaranteeFlag>G</GuaranteeFlag>
                <eSuccess>HRS</eSuccess>
                <InsurerName>ABC Insurance</InsurerName>
                <SchemeReference>ABCI</SchemeReference>
                <SchemeID>243</SchemeID>
            </Quote>
            <Quote seq="2">
                <Premium>9999.00</Premium>
                <GuaranteeFlag>G</GuaranteeFlag>
                <InsurerName>ERS Special Risk</InsurerName>
                <SchemeReference>ERSS</SchemeReference>
                <SchemeID>241</SchemeID>
            </Quote>
        </Quotes>
    </QuoteRequest>
</Response>
XML);

        $this->assertSame('RIV-CBD33DJ30', $historical['quote_reference']);
        $this->assertSame('1158.60', $historical['outcomes'][0]['display_premium']);
        $this->assertSame('124.14', $historical['outcomes'][0]['ipt']);
        $this->assertSame('1034.46', $historical['outcomes'][0]['pre_ipt_premium']);
        $this->assertSame('quoted', $historical['outcomes'][0]['classification']);
        $this->assertSame('G', $historical['outcomes'][0]['guarantee_flag']);
        $this->assertNull($historical['outcomes'][1]['display_premium']);
        $this->assertSame('manual_review', $historical['outcomes'][1]['classification']);
        $this->assertSame('mixed', $historical['result']);
    }

    public function test_make_is_written_as_text_and_each_usage_path_keeps_its_own_code(): void
    {
        $built = app(MotorRiskXml::class)->build([
            'make' => 'FORD',
            'commuting' => 'N',
            'personal_business' => 'Y',
            'medical_condition' => 'no',
        ], null, null, [
            'make' => ['abi_code' => '', 'vt_code' => 'FORD', 'vt' => '1'],
            'commuting' => ['abi_code' => 'N', 'vt_code' => 'N'],
            'personal_business' => ['abi_code' => 'Y', 'vt_code' => 'Y'],
        ]);

        $optional = app(MotorRiskXml::class)->build([
            'licence_held' => '12',
            'residency_period' => '4',
            'overnight_postcode' => 'WR2 6NJ',
            'seats' => '5',
            'household_vehicles' => '2',
            'gender' => 'M',
            'title' => 'Mr',
        ], null, null, [
            'gender' => ['abi_code' => 'M', 'vt_code' => 'M'],
            'licence_unit' => ['vt_code' => 'Y'],
            'ncb_protected' => ['abi_code' => 'N', 'vt_code' => 'N'],
        ]);

        $this->assertStringContainsString('<LicHeld>12</LicHeld>', $optional['xml']);
        $this->assertStringContainsString('<ResPeriod>4</ResPeriod>', $optional['xml']);
        $this->assertStringContainsString('<OvernightPostCode>WR2 6NJ</OvernightPostCode>', $optional['xml']);
        $this->assertStringContainsString('<Seats>5</Seats>', $optional['xml']);
        $this->assertStringContainsString('<TotalVehiclesInHousehold>2</TotalVehiclesInHousehold>', $optional['xml']);
        $this->assertStringContainsString('<Gender abiCode="M"/>', $optional['xml']);
        $this->assertStringContainsString('<LicUnit>Y</LicUnit>', $optional['xml']);
        $this->assertStringNotContainsString('<Title>', $optional['xml']);
        $this->assertTrue(collect($optional['blockers'])->contains(fn (string $blocker): bool => str_contains($blocker, 'Title')));

        $withoutGender = app(MotorRiskXml::class)->build(['seats' => '5']);
        $this->assertStringNotContainsString('Gender', $withoutGender['xml']);
        $this->assertStringNotContainsString('NCBType', $withoutGender['xml']);
        $this->assertStringNotContainsString('Private Hire', $withoutGender['xml']);

        $this->assertStringContainsString('<Make>FORD</Make>', $built['xml']);
        $this->assertStringNotContainsString('Make abiCode', $built['xml']);
        $this->assertStringContainsString('<Commuting abiCode="N"/>', $built['xml']);
        $this->assertStringContainsString('<PersonalBus abiCode="Y"/>', $built['xml']);
        $this->assertStringNotContainsString('<EmpBus', $built['xml']);
        $this->assertFalse(collect($built['blockers'])->contains(fn (string $blocker): bool => str_contains($blocker, 'medical')));

        $disclosed = app(MotorRiskXml::class)->build(['medical_condition' => 'yes']);
        $this->assertTrue(collect($disclosed['blockers'])->contains(fn (string $blocker): bool => str_contains($blocker, 'medical')));
    }

    public function test_a_verified_claim_type_is_written_and_free_text_stays_blocked(): void
    {
        $written = app(MotorRiskXml::class)->build([
            'claims' => 'Y',
            'claim_details' => 'W',
            'claim_value' => '250',
        ], null, null, [
            'claims' => ['abi_code' => 'Y', 'vt_code' => 'Y'],
            'claim_details' => ['abi_code' => 'W', 'vt_code' => 'W', 'vt' => '4'],
        ]);

        $this->assertStringContainsString('<ClmType abiCode="W"/>', $written['xml']);
        $this->assertStringContainsString('<ClaimValue>250</ClaimValue>', $written['xml']);
        $this->assertStringNotContainsString('vt=', $written['xml']);
        $this->assertFalse(collect($written['blockers'])->contains(fn (string $blocker): bool => str_contains($blocker, 'Claim')));

        $noted = app(MotorRiskXml::class)->build([
            'claims' => 'yes',
            'claim_details' => 'Windscreen claim in 2024',
        ]);

        $this->assertStringNotContainsString('ClmType', $noted['xml']);
        $this->assertTrue(collect($noted['blockers'])->contains(fn (string $blocker): bool => str_contains($blocker, 'claim-type')));
    }

    public function test_the_make_lookup_is_prepared_without_a_field_path_or_a_request(): void
    {
        $prepared = app(MotorMakeLookup::class)->prepared(true);

        $this->assertFalse($prepared['sent']);
        $this->assertStringContainsString('<ListName>UQR26</ListName>', $prepared['request']);
        $this->assertStringContainsString('<Product>Motor</Product>', $prepared['request']);
        $this->assertStringContainsString('<RequestorID>[configured]</RequestorID>', $prepared['request']);
        $this->assertStringNotContainsString('<Field>', $prepared['request']);
        $this->assertStringNotContainsString('<BrokerReference>', $prepared['request']);
        $this->assertStringNotContainsString('UQR26', app(MotorRatingReadiness::class)->fictional()['xml']);
    }

    public function test_the_fictional_motor_risk_validates_when_the_schema_is_available(): void
    {
        $xsd = resource_path('schemas/open-gi/HostedQuoteRiskMotor.xsd');

        if (! is_file($xsd)) {
            $this->assertTrue(true);

            return;
        }

        config(['integrations.providers.hosted_quotes.motor_xsd' => $xsd]);
        $fictional = app(MotorRatingReadiness::class)->fictional();

        $this->assertTrue($fictional['schema_valid'], implode(' ', $fictional['schema_errors']));
        $this->assertStringNotContainsString('C89', $fictional['xml']);
        $this->assertStringContainsString('<DateOfBirth>01/05/1966</DateOfBirth>', $fictional['xml']);
        $this->assertStringNotContainsString('vt=', $fictional['xml']);
        $this->assertTrue(collect($fictional['blockers'])->contains(fn (string $blocker): bool => str_contains($blocker, '3011')));
    }

    public function test_the_saved_all_sport_quotation_postcodes_keep_their_values_and_open_gi_spacing(): void
    {
        $built = app(MotorRiskXml::class)->build([
            'postcode' => 'TQ4 6BU',
            'overnight_postcode' => 'tq46ha',
        ]);

        $this->assertStringContainsString('<PostCode>TQ4 6BU</PostCode>', $built['xml']);
        $this->assertStringContainsString('<OvernightPostCode>TQ4 6HA</OvernightPostCode>', $built['xml']);
        $this->assertStringNotContainsString('tq46ha', $built['xml']);
        $this->assertStringNotContainsString('<PostCode>TQ4 6HA</PostCode>', $built['xml']);
        $answers = [
            'licence_date' => '1997-09-13',
            'licence_held' => '29',
            'inception_date' => '2026-12-01',
            'postcode' => 'TQ4 6BU',
            'overnight_postcode' => 'TQ4 6HA',
            'vehicle_kept_at_address' => 'no',
            'employer_business' => 'N',
            'business_mileage' => '0',
            'private_mileage' => '10000',
        ];
        $derived = app(MotorJourneyAnswers::class)->derive($answers, $answers);
        $this->assertSame($answers['licence_held'], $derived['licence_held']);
        $this->assertSame($answers['overnight_postcode'], $derived['overnight_postcode']);
        $this->assertSame($answers['business_mileage'], $derived['business_mileage']);
        $selection = ['licence_unit' => ['vt_code' => 'Y', 'provider_code' => true]];
        $this->assertSame(
            app(MotorRiskXml::class)->build($answers, 'Alex', 'Example', $selection)['xml'],
            app(MotorRiskXml::class)->build($derived, 'Alex', 'Example', $selection)['xml'],
        );

        $calculated = app(MotorJourneyAnswers::class)->derive([
            'licence_date' => '1997-09-13',
            'inception_date' => '2026-12-01',
            'date_of_birth' => '1978-02-21',
            'uk_resident_since_birth' => 'yes',
            'postcode' => 'TQ4 6BU',
            'vehicle_kept_at_address' => 'yes',
            'employer_business' => 'no',
            'personal_business' => 'yes',
            'business_mileage' => '2500',
        ], []);
        $this->assertSame('29', $calculated['licence_held']);
        $this->assertSame('Y', $calculated['licence_unit']);
        $this->assertSame('48', $calculated['residency_period']);
        $this->assertSame('Y', $calculated['residency_unit']);
        $this->assertSame('TQ4 6BU', $calculated['overnight_postcode']);
        $this->assertSame('2500', $calculated['business_mileage']);
        $cleared = app(MotorJourneyAnswers::class)->derive([
            'employer_business' => 'no',
            'personal_business' => 'no',
            'business_mileage' => '2500',
        ], []);
        $this->assertSame('0', $cleared['business_mileage']);
        $copied = app(MotorJourneyAnswers::class)->derive([
            'employer_business' => 'no',
            'annual_mileage' => '8000',
        ], []);
        $this->assertSame('8000', $copied['private_mileage']);
        $this->assertSame('0', $copied['business_mileage']);
        $this->assertSame($answers['private_mileage'], $derived['private_mileage']);

        $this->assertSame('TQ4 6BU', PostcodePattern::normalize('TQ4 6BU'));
        $this->assertSame('CF15 9SJ', PostcodePattern::normalize('CF15 9SJ'));
    }
}

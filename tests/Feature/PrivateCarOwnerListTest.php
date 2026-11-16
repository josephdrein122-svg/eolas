<?php

namespace Tests\Feature;

use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\HostedQuotes\HostedQuotesExchange;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\HostedQuoteList;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Motor\MotorListOptions;
use App\Services\Motor\MotorRiskCatalogue;
use App\Services\Motor\MotorRiskXml;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrivateCarOwnerListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
            InsuranceCatalogueSeeder::class,
        ]);

        config([
            'integrations.providers.hosted_quotes.external_calls_authorised' => false,
            'integrations.providers.hosted_quotes.enumeration_retrieval_authorised' => false,
            'integrations.providers.hosted_quotes.accounts.riviera_group.requestor_id' => 'REQ-RIV',
            'integrations.providers.hosted_quotes.brands.G2I.requestor_id' => 'REQ-G2I',
        ]);
    }

    public function test_riviera_owner_and_keeper_use_retrieved_values_and_other_brokers_do_not(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $this->storeOwnerList($riviera, 'fixture');

        $this->get(route('quote.riviera.private-car'))
            ->assertOk()
            ->assertSee('value="policyholder"', false)
            ->assertDontSee('value="CivP"', false);

        $this->storeOwnerList($riviera);
        app(HostedQuotesEnumerationService::class)->replaceValues($riviera, 'Motor', 'UQR08', 'Vehicle/Keeper', [[
            'abi_code' => 'FAKE',
            'abi_description' => 'Fixture owner',
            'vt' => '99',
            'vt_code' => 'FX',
            'vt_description' => 'Fixture owner',
        ]], [], 'fixture');

        $this->get(route('quote.riviera.private-car'))
            ->assertOk()
            ->assertSee('Who is the registered owner?')
            ->assertSee('Who is the registered keeper?')
            ->assertSee('Proposer')
            ->assertSee('Employer')
            ->assertSee('CivilPartn')
            ->assertSee('value="Er"', false)
            ->assertSee('value="Pa"', false)
            ->assertSee('value="CivP"', false)
            ->assertSee('data-searchable', false)
            ->assertDontSee('value="policyholder"', false)
            ->assertDontSee('Fixture owner');

        $this->get(route('quote.all-sport.private-car'))
            ->assertOk()
            ->assertSee('value="CivP"', false)
            ->assertSee('CivilPartn')
            ->assertDontSee('value="policyholder"', false);

        $this->get(route('quote.g2i.private-car'))
            ->assertOk()
            ->assertSee('value="P"', false)
            ->assertSee('Proposer/Policyholder')
            ->assertDontSee('value="policyholder"', false)
            ->assertDontSee('value="CivP"', false);

        $this->post(route('quote.riviera.private-car.store'), [
            'registration' => 'RV12CAR',
            'make' => 'Ford',
            'model' => 'Focus',
            'owner' => 'Employer',
            'keeper' => 'P',
        ])->assertSessionHasErrors('owner');

        $this->post(route('quote.riviera.private-car.store'), [
            'registration' => 'RV12CAR',
            'make' => 'Ford',
            'model' => 'Focus',
            'owner' => 'er',
            'keeper' => 'P',
        ])->assertSessionHasErrors('owner');

        $started = $this->post(route('quote.riviera.private-car.store'), [
            'registration' => 'RV12CAR',
            'make' => 'Ford',
            'model' => 'Focus',
            'owner' => 'Er',
            'keeper' => 'P',
        ]);
        $started->assertRedirect();
        $token = basename((string) $started->headers->get('Location'));
        $quotation = Quotation::withoutGlobalScopes()->where('resume_token_hash', hash('sha256', $token))->firstOrFail();
        $risk = $quotation->latestVersion?->proposal_data['motor_risk'] ?? [];

        $this->assertSame('Er', $risk['values']['owner']);
        $this->assertSame('P', $risk['values']['keeper']);
        $this->assertSame([
            'vt' => '17',
            'vt_code' => 'Er',
            'vt_description' => 'Employer',
            'abi_code' => '',
        ], [
            'vt' => $risk['selections']['owner']['vt'],
            'vt_code' => $risk['selections']['owner']['vt_code'],
            'vt_description' => $risk['selections']['owner']['vt_description'],
            'abi_code' => $risk['selections']['owner']['abi_code'],
        ]);
        $this->assertSame('P', $risk['selections']['keeper']['vt_code']);
        $this->assertSame('1', $risk['selections']['keeper']['vt']);
        $this->assertSame('', $risk['selections']['keeper']['abi_code']);

        $built = app(MotorRiskXml::class)->build($risk['values']);
        $this->assertStringNotContainsString('Owner', $built['xml']);
        $this->assertStringNotContainsString('Keeper', $built['xml']);
        $this->assertStringNotContainsString('vt="Er"', $built['xml']);
        $this->assertSame(0, app(HostedQuotesExchange::class)->soapCalls);
        $this->assertFalse(config('integrations.providers.hosted_quotes.external_calls_authorised'));
        $this->assertFalse(config('integrations.providers.hosted_quotes.enumeration_retrieval_authorised'));
        $this->assertFalse(config('integrations.providers.nvt.quote_authorised'));
        $this->assertFalse(config('integrations.providers.brooms.enabled'));
    }

    public function test_an_old_owner_label_stays_until_a_verified_value_is_chosen(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $started = $this->post(route('quote.riviera.private-car.store'), [
            'registration' => 'RV12OLD',
            'make' => 'Ford',
            'model' => 'Focus',
            'owner' => 'policyholder',
            'keeper' => 'spouse',
        ]);
        $started->assertRedirect();
        $token = basename((string) $started->headers->get('Location'));
        $quotation = Quotation::withoutGlobalScopes()->where('resume_token_hash', hash('sha256', $token))->firstOrFail();

        $this->storeOwnerList($riviera);
        $quotation->current_step = 'vehicle';
        $quotation->save();

        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('The saved answer is policyholder. It is not one of the verified list values.')
            ->assertSee('The saved answer is spouse. It is not one of the verified list values.')
            ->assertSee('Choose the matching entry. The saved answer stays until you do.');

        $this->post(route('quote.resume.update', $token), [
            'registration' => 'RV12OLD',
            'make' => 'Ford',
            'model' => 'Focus',
            'owner' => '',
            'keeper' => '',
        ])->assertRedirect();

        $quotation->refresh();
        $this->assertSame('policyholder', $quotation->latestVersion?->proposal_data['motor_risk']['values']['owner']);
        $this->assertSame('spouse', $quotation->latestVersion?->proposal_data['motor_risk']['values']['keeper']);
        $this->assertSame('policyholder', $quotation->latestVersion?->proposal_data['answers']['vehicle']['owner']);
    }

    public function test_internal_new_quote_and_requote_store_verified_identifiers_without_rewriting_the_old_answer(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $this->storeOwnerList($riviera);
        $administrator = $this->staff($riviera);
        $agentQuote = $this->quotation($riviera, 'QTE-RIV-OWNER', 'agent', 'policyholder');

        $this->actingAs($administrator)
            ->get(route('quotations.show', ['quotation' => $agentQuote, 'section' => 'vehicle']))
            ->assertOk()
            ->assertSee('Proposer')
            ->assertSee('value="Er"', false)
            ->assertSee('data-searchable', false)
            ->assertSee('The saved answer is policyholder. It is not one of the verified list values.');

        $this->actingAs($administrator)
            ->put(route('quotations.agent.update', $agentQuote), [
                'section' => 'vehicle',
                'intent' => 'save',
                'risk' => ['owner' => 'Employer', 'keeper' => 'P'],
            ])
            ->assertSessionHasErrors('risk.owner');

        $this->actingAs($administrator)
            ->put(route('quotations.agent.update', $agentQuote), [
                'section' => 'vehicle',
                'intent' => 'save',
                'risk' => ['owner' => 'er', 'keeper' => 'P'],
            ])
            ->assertSessionHasErrors('risk.owner');

        $this->actingAs($administrator)
            ->put(route('quotations.agent.update', $agentQuote), [
                'section' => 'vehicle',
                'intent' => 'save',
                'risk' => ['owner' => '', 'keeper' => ''],
            ])
            ->assertRedirect();

        $agentQuote->refresh();
        $this->assertSame('policyholder', $agentQuote->latestVersion?->proposal_data['motor_risk']['values']['owner']);

        $this->actingAs($administrator)
            ->put(route('quotations.agent.update', $agentQuote), [
                'section' => 'vehicle',
                'intent' => 'version',
                'risk' => ['owner' => 'Er', 'keeper' => 'CivP'],
            ])
            ->assertRedirect();

        $agentQuote->refresh();
        $versions = $agentQuote->versions()->reorder()->orderBy('version_number')->get();
        $this->assertSame('policyholder', $versions[0]->proposal_data['motor_risk']['values']['owner']);
        $this->assertSame('Er', $versions[1]->proposal_data['motor_risk']['values']['owner']);
        $this->assertSame('CivP', $versions[1]->proposal_data['motor_risk']['selections']['keeper']['vt_code']);
        $this->assertSame('11', $versions[1]->proposal_data['motor_risk']['selections']['keeper']['vt']);
        $this->assertSame('CivilPartn', $versions[1]->proposal_data['motor_risk']['selections']['keeper']['vt_description']);

        $specialist = $this->quotation($riviera, 'QTE-RIV-REQUOTE', 'quote_buy', 'leasing');

        $this->actingAs($administrator)
            ->get(route('quotations.show', ['quotation' => $specialist, 'section' => 'requote']))
            ->assertOk()
            ->assertSee('The saved answer is leasing. It is not one of the verified list values.')
            ->assertSee('data-searchable', false);

        $this->actingAs($administrator)
            ->put(route('quotations.private-car.update', $specialist), [
                'intent' => 'version',
                'risk' => ['owner' => 'Proposer'],
            ])
            ->assertSessionHasErrors('risk.owner');

        $this->actingAs($administrator)
            ->put(route('quotations.private-car.update', $specialist), [
                'intent' => 'version',
                'risk' => ['owner' => 'Pa', 'keeper' => ''],
            ])
            ->assertRedirect();

        $specialist->refresh();
        $specialistVersions = $specialist->versions()->reorder()->orderBy('version_number')->get();
        $this->assertSame('leasing', $specialistVersions[0]->proposal_data['motor_risk']['values']['owner']);
        $this->assertSame('Pa', $specialistVersions[1]->proposal_data['motor_risk']['values']['owner']);
        $this->assertSame('16', $specialistVersions[1]->proposal_data['motor_risk']['selections']['owner']['vt']);
        $this->assertSame('Pa', $specialistVersions[1]->proposal_data['motor_risk']['selections']['owner']['vt_code']);
        $this->assertSame('Parent', $specialistVersions[1]->proposal_data['motor_risk']['selections']['owner']['vt_description']);
        $this->assertSame('', $specialistVersions[1]->proposal_data['motor_risk']['selections']['owner']['abi_code']);
        $this->assertSame(0, app(HostedQuotesExchange::class)->soapCalls);
    }

    public function test_prepared_motor_lists_show_their_status_without_requesting_them(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $this->storeOwnerList($riviera);
        $administrator = $this->staff($riviera);

        $this->actingAs($administrator)
            ->get(route('integrations.hosted-quotes'))
            ->assertOk()
            ->assertSee('Prepared Motor list retrievals')
            ->assertSee('Nothing in this table is requested from this page.')
            ->assertSeeInOrder(['UQR08', '12', 'Retrieved', 'UQR33', '0', 'Not retrieved', 'UQR30', 'UQR05', 'UQR07', 'UQR17', 'UQR35'])
            ->assertSee('UQR33 getList — not sent')
            ->assertSee('&lt;ListName&gt;UQR35&lt;/ListName&gt;', false)
            ->assertSee('View all 12 genuine UQR08 values')
            ->assertDontSee('REQ-RIV');

        $this->actingAs($this->staff($allSport))
            ->get(route('integrations.hosted-quotes'))
            ->assertOk()
            ->assertSee('Prepared Motor list retrievals')
            ->assertSeeInOrder(['UQR08', '12', 'Retrieved', 'UQR33', '0', 'Not retrieved'])
            ->assertDontSee('REQ-RIV');

        $this->actingAs($this->staff(Brand::query()->where('code', 'G2I')->firstOrFail()))
            ->get(route('integrations.hosted-quotes'))
            ->assertOk()
            ->assertSeeInOrder(['UQR08', '0', 'Not retrieved', 'UQR33', '0', 'Not retrieved']);

        $this->assertSame(0, app(HostedQuotesExchange::class)->soapCalls);
        $this->assertFalse(config('integrations.providers.hosted_quotes.external_calls_authorised'));
        $this->assertFalse(config('integrations.providers.hosted_quotes.enumeration_retrieval_authorised'));

        $this->actingAs($administrator)
            ->post(route('integrations.hosted-quotes.motor-enumerations'), ['list_name' => 'UQR33'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Motor enumeration retrieval is not authorised. No external request was sent.');

        $this->assertSame(0, app(HostedQuotesExchange::class)->soapCalls);
    }

    public function test_a_retrieved_priority_list_replaces_only_that_brokers_dropdown_and_keeps_the_old_answer(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        app(HostedQuotesEnumerationService::class)->replaceValues($riviera, 'Motor', 'uQR35', 'Person/Occupation/OccType', [[
            'abi_code' => 'FIX',
            'abi_description' => 'Fixture occupation',
            'vt' => '9',
            'vt_code' => 'FIX',
            'vt_description' => 'Fixture occupation',
        ]], [], 'fixture');
        app(HostedQuotesEnumerationService::class)->replaceValues($riviera, 'Motor', 'UQR33', 'Vehicle/NightLocation', [[
            'abi_code' => '01',
            'abi_description' => 'Locked garage',
            'vt' => '4',
            'vt_code' => 'G0',
            'vt_description' => 'Locked garage',
        ]], [], 'provider');

        $this->get(route('quote.riviera.private-car'))
            ->assertOk()
            ->assertSee('Locked garage')
            ->assertSee('value="01"', false)
            ->assertDontSee('Fixture occupation');

        $this->get(route('quote.all-sport.private-car'))
            ->assertOk()
            ->assertSee('Locked garage')
            ->assertSee('value="01"', false);

        $this->get(route('quote.g2i.private-car'))
            ->assertOk()
            ->assertSee('value="4"', false)
            ->assertSee('Driveway')
            ->assertDontSee('value="01"', false);

        $started = $this->post(route('quote.riviera.private-car.store'), [
            'registration' => 'RV33CAR',
            'make' => 'Ford',
            'model' => 'Focus',
            'overnight_parking' => 'Driveway',
        ]);
        $started->assertSessionHasErrors('overnight_parking');

        $started = $this->post(route('quote.riviera.private-car.store'), [
            'registration' => 'RV33CAR',
            'make' => 'Ford',
            'model' => 'Focus',
            'overnight_parking' => '01',
        ]);
        $started->assertRedirect();
        $token = basename((string) $started->headers->get('Location'));
        $quotation = Quotation::withoutGlobalScopes()->where('resume_token_hash', hash('sha256', $token))->firstOrFail();
        $selection = $quotation->latestVersion?->proposal_data['motor_risk']['selections']['overnight_parking'] ?? [];

        $this->assertSame('01', $quotation->latestVersion?->proposal_data['motor_risk']['values']['overnight_parking']);
        $this->assertSame('4', $selection['vt']);
        $this->assertSame('G0', $selection['vt_code']);
        $this->assertSame('Locked garage', $selection['vt_description']);
        $this->assertSame('01', $selection['abi_code']);
        $this->assertSame('Locked garage', $selection['abi_description']);
        $this->assertStringNotContainsString('NightLocation', app(MotorRiskXml::class)->build(['overnight_parking' => '01'])['xml']);
        $this->assertStringNotContainsString('CoverType', app(MotorRiskXml::class)->build(['cover_type' => '01'])['xml']);

        $items = [];

        for ($number = 1; $number <= 12; $number++) {
            $items[] = [
                'abi_code' => sprintf('A%02d', $number),
                'abi_description' => 'Verified occupation '.$number,
                'vt' => (string) $number,
                'vt_code' => 'OC'.$number,
                'vt_description' => 'Verified occupation '.$number,
            ];
        }

        $service = app(HostedQuotesEnumerationService::class);
        $service->replaceValues($riviera, 'Motor', 'UQR35', 'Person/Occupation/OccType', $items, [], 'provider');
        $service->replaceValues($riviera, 'Motor', 'UQR07', 'Person/Occupation/EmpStat', [[
            'abi_code' => 'E1', 'abi_description' => 'Verified employment', 'vt' => '2', 'vt_code' => 'EM', 'vt_description' => 'Verified employment',
        ]], [], 'provider');
        $service->replaceValues($riviera, 'Motor', 'UQR17', 'Person/MaritalStatus', [[
            'abi_code' => 'M1', 'abi_description' => 'Verified marital', 'vt' => '3', 'vt_code' => 'MR', 'vt_description' => 'Verified marital',
        ]], [], 'provider');
        $service->replaceValues($riviera, 'Motor', 'UQR05', 'Person/LicType', [[
            'abi_code' => 'L1', 'abi_description' => 'Verified licence', 'vt' => '1', 'vt_code' => 'FL', 'vt_description' => 'Verified licence',
        ]], [], 'provider');
        $service->replaceValues($riviera, 'Motor', 'UQR30', 'Vehicle/CoverType', [[
            'abi_code' => '01', 'abi_description' => 'Verified cover', 'vt' => '1', 'vt_code' => 'CP', 'vt_description' => 'Verified cover',
        ]], [], 'provider');

        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('Verified occupation 1')
            ->assertSee('value="A01"', false)
            ->assertSee('Verified employment')
            ->assertSee('Verified marital')
            ->assertSee('data-searchable', false)
            ->assertDontSee('Fixture occupation');

        $quotation->current_step = 'driving';
        $quotation->save();
        $this->get(route('quote.resume', $token))->assertOk()->assertSee('Verified licence');

        $quotation->current_step = 'cover';
        $quotation->save();
        $this->get(route('quote.resume', $token))->assertOk()->assertSee('Verified cover')->assertDontSee('value="comprehensive"', false);

        $older = $this->quotation($riviera, 'QTE-RIV-PARK', 'agent', 'policyholder');
        $version = $older->latestVersion;
        $proposal = $version->proposal_data;
        $proposal['motor_risk']['values']['overnight_parking'] = 'driveway';
        $version->proposal_data = $proposal;
        $version->save();

        $administrator = $this->staff($riviera);
        $this->actingAs($administrator)
            ->get(route('quotations.show', ['quotation' => $older, 'section' => 'driver']))
            ->assertOk()
            ->assertSee('Verified occupation 1')
            ->assertSee('Verified employment')
            ->assertSee('Verified marital')
            ->assertSee('Verified licence');

        $this->actingAs($administrator)
            ->put(route('quotations.agent.update', $older), [
                'section' => 'driver',
                'intent' => 'save',
                'risk' => ['occupation' => 'A01', 'licence_type' => 'full'],
            ])
            ->assertSessionHasErrors('risk.licence_type');

        $this->actingAs($administrator)
            ->put(route('quotations.agent.update', $older), [
                'section' => 'cover',
                'intent' => 'save',
                'risk' => ['cover_type' => '01'],
            ])
            ->assertRedirect();

        $older->refresh();
        $cover = $older->latestVersion?->proposal_data['motor_risk']['selections']['cover_type'] ?? [];
        $this->assertSame('01', $older->latestVersion?->proposal_data['motor_risk']['values']['cover_type']);
        $this->assertSame('CP', $cover['vt_code']);
        $this->assertSame('Verified cover', $cover['abi_description']);
        $this->assertSame('driveway', $older->latestVersion?->proposal_data['motor_risk']['values']['overnight_parking']);

        $this->actingAs($administrator)
            ->get(route('quotations.show', ['quotation' => $older, 'section' => 'vehicle']))
            ->assertOk()
            ->assertSee('The saved answer is driveway. It is not one of the verified list values.');

        $this->get(route('quote.all-sport.private-car'))
            ->assertOk()
            ->assertSee('Locked garage');

        $this->assertSame(1, app(HostedQuotesEnumerationService::class)->providerSummary($allSport, 'Motor', 'UQR33')['count']);
        $this->assertSame(0, HostedQuoteList::query()->where('brand_id', $allSport->id)->count());
        $this->assertSame(0, app(HostedQuotesEnumerationService::class)->providerSummary(Brand::query()->where('code', 'G2I')->firstOrFail(), 'Motor', 'UQR33')['count']);
        $this->assertSame(0, app(HostedQuotesExchange::class)->soapCalls);
    }

    public function test_fuel_yes_no_offence_and_modification_lists_stay_with_the_broker_that_retrieved_them(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $service = app(HostedQuotesEnumerationService::class);
        $service->replaceValues($riviera, 'Motor', 'UQR32', 'Vehicle/FuelType', [
            ['abi_code' => '', 'abi_description' => '', 'vt' => '1', 'vt_code' => 'P', 'vt_description' => 'Petrol'],
            ['abi_code' => '', 'abi_description' => '', 'vt' => '03', 'vt_code' => 'E', 'vt_description' => 'Elec.'],
        ], [], 'provider');
        $service->replaceValues($riviera, 'Motor', 'UQR19', 'Vehicle/Modified', [
            ['abi_code' => '', 'abi_description' => '', 'vt' => '1', 'vt_code' => 'Y', 'vt_description' => 'Yes'],
            ['abi_code' => '', 'abi_description' => '', 'vt' => '2', 'vt_code' => 'N', 'vt_description' => 'No'],
        ], [], 'provider');
        $service->replaceValues($riviera, 'Motor', 'UQR15', 'Person/Conviction/OffenceCode', [[
            'abi_code' => '', 'abi_description' => '', 'vt' => '1', 'vt_code' => 'SP', 'vt_description' => 'Speeding',
        ]], [], 'provider');
        $service->replaceValues($riviera, 'Motor', 'UQR99', 'Vehicle/Modification/Description', [[
            'abi_code' => '', 'abi_description' => '', 'vt' => '1', 'vt_code' => 'AL', 'vt_description' => 'Alloy wheels',
        ]], [], 'provider');

        $stored = HostedQuoteList::query()->where('brand_id', $riviera->id)->where('list_name', 'UQR32')->firstOrFail();
        $this->assertSame('03', $stored->values()->where('vt_code', 'E')->value('vt'));

        $lists = app(MotorListOptions::class);
        $catalogue = app(MotorRiskCatalogue::class);
        $rivieraFields = [];
        $allSportFields = [];

        foreach ($catalogue->fields('private_car') as $field) {
            $rivieraFields[$field['name']] = $lists->apply($riviera, $field);
            $allSportFields[$field['name']] = $lists->apply($allSport, $field);
        }

        $this->assertSame(['P' => 'Petrol', 'E' => 'Elec.'], $rivieraFields['fuel']['options']);
        $this->assertSame(['Y' => 'Yes', 'N' => 'No'], $rivieraFields['convictions']['options']);
        $this->assertSame(['Y' => 'Yes', 'N' => 'No'], $rivieraFields['claims']['options']);
        $this->assertSame(['Y' => 'Yes', 'N' => 'No'], $rivieraFields['vehicle_modified']['options']);
        $this->assertSame(['SP' => 'Speeding'], $rivieraFields['conviction_details']['options']);
        $this->assertSame('select', $rivieraFields['conviction_details']['type']);
        $this->assertSame(['AL' => 'Alloy wheels'], $rivieraFields['modification_details']['options']);
        $got2 = Brand::query()->where('code', 'G2I')->firstOrFail();
        $got2Fields = [];

        foreach ($catalogue->fields('private_car') as $field) {
            $got2Fields[$field['name']] = $lists->apply($got2, $field);
        }

        $this->assertSame($rivieraFields['fuel']['options'], $allSportFields['fuel']['options']);
        $this->assertSame($rivieraFields['convictions']['options'], $allSportFields['convictions']['options']);
        $this->assertSame('select', $allSportFields['conviction_details']['type']);
        $this->assertSame($rivieraFields['modification_details']['options'], $allSportFields['modification_details']['options']);
        $this->assertSame('petrol', array_key_first($got2Fields['fuel']['options']));
        $this->assertSame(['yes' => 'Yes', 'no' => 'No'], $got2Fields['convictions']['options']);
        $this->assertSame('textarea', $got2Fields['conviction_details']['type']);
        $this->assertSame('textarea', $got2Fields['modification_details']['type']);
        $this->assertSame(2, $service->providerSummary($allSport, 'Motor', 'UQR32')['count']);
        $this->assertSame(0, $service->providerSummary($got2, 'Motor', 'UQR32')['count']);
        $this->assertSame(0, HostedQuoteList::query()->where('brand_id', $allSport->id)->count());
        $this->assertStringNotContainsString('FuelType', app(MotorRiskXml::class)->build(['fuel' => 'P'])['xml']);
        $this->assertSame(0, app(HostedQuotesExchange::class)->soapCalls);
    }

    public function test_uqr35_finds_the_genuine_provider_list_and_a_fixture_cannot_replace_it(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $service = app(HostedQuotesEnumerationService::class);
        $items = [
            ['abi_code' => '', 'abi_description' => '', 'vt' => '10', 'vt_code' => 'DUP', 'vt_description' => 'Duplicate without ABI'],
            ['abi_code' => 'D10', 'abi_description' => 'Duplicate with ABI', 'vt' => '10', 'vt_code' => 'DUP', 'vt_description' => 'Duplicate with ABI'],
        ];

        for ($number = 1; $number <= 10; $number++) {
            $items[] = [
                'abi_code' => '',
                'abi_description' => '',
                'vt' => (string) (20 + $number),
                'vt_code' => 'CY'.$number,
                'vt_description' => 'Development cyclist '.$number,
            ];
        }

        $service->replaceValues($riviera, 'Motor', 'uQR35', 'Person/Occupation/OccType', $items, [], 'provider');
        $service->replaceValues($riviera, 'Motor', 'UQR35', 'Person/Occupation/OccType', [[
            'abi_code' => 'FIX',
            'abi_description' => 'Fixture occupation',
            'vt' => '9',
            'vt_code' => 'FIX',
            'vt_description' => 'Fixture occupation',
        ]], [], 'fixture');

        $options = $service->providerOptions($riviera, 'Motor', 'UQR35');

        $this->assertSame('Development cyclist 1', $options['CY1']);
        $this->assertSame('Duplicate without ABI', $options['DUP']);
        $this->assertSame('Duplicate with ABI', $options['D10']);
        $this->assertArrayNotHasKey('FIX', $options);
        $this->assertSame($options, $service->providerOptions($allSport, 'Motor', 'UQR35'));
        $this->assertSame([], $service->providerOptions(Brand::query()->where('code', 'G2I')->firstOrFail(), 'Motor', 'UQR35'));
        $this->assertSame(0, HostedQuoteList::query()->where('brand_id', $allSport->id)->count());
        $this->assertSame([], $service->providerOptions($riviera, 'Home', 'UQR35'));

        $list = HostedQuoteList::query()->where('brand_id', $riviera->id)->where('list_name', 'uQR35')->where('source', 'provider')->firstOrFail();
        $this->assertSame(12, $list->values()->where('status', 'active')->count());
        $blocked = $service->replaceValues($riviera, 'Motor', 'uQR35', 'Person/Occupation/OccType', [[
            'abi_code' => 'FIX',
            'abi_description' => 'Fixture occupation',
            'vt' => '9',
            'vt_code' => 'FIX',
            'vt_description' => 'Fixture occupation',
        ]], [], 'fixture');
        $this->assertSame([], $blocked['removed']);
        $this->assertSame(12, $list->fresh()->values()->where('status', 'active')->count());
        $this->assertSame('uQR35', $list->fresh()->list_name);

        $quotation = $this->quotation($riviera, 'QTE-RIV-OCC', 'agent', 'policyholder');
        $this->actingAs($this->staff($riviera))
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'driver']))
            ->assertOk()
            ->assertSee('data-searchable', false)
            ->assertSee('Development cyclist 1')
            ->assertSee('Duplicate without ABI')
            ->assertSee('Duplicate with ABI')
            ->assertDontSee('Fixture occupation');

        $this->actingAs($this->staff($riviera))
            ->put(route('quotations.agent.update', $quotation), [
                'section' => 'driver',
                'intent' => 'save',
                'risk' => ['occupation' => 'CY1'],
            ])
            ->assertRedirect();

        $saved = $quotation->fresh()->latestVersion?->proposal_data['motor_risk']['selections']['occupation'] ?? [];
        $this->assertSame('CY1', $quotation->fresh()->latestVersion?->proposal_data['motor_risk']['values']['occupation']);
        $this->assertSame('21', $saved['vt']);
        $this->assertSame('CY1', $saved['vt_code']);
        $this->assertSame('', $saved['abi_code']);
        $this->assertSame('Development cyclist 1', $saved['vt_description']);

        $this->actingAs($this->staff($riviera))
            ->put(route('quotations.agent.update', $quotation), [
                'section' => 'driver',
                'intent' => 'save',
                'risk' => ['occupation' => 'D10'],
            ])
            ->assertRedirect();

        $abi = $quotation->fresh()->latestVersion?->proposal_data['motor_risk']['selections']['occupation'] ?? [];
        $this->assertSame('D10', $abi['abi_code']);
        $this->assertSame('DUP', $abi['vt_code']);
        $this->assertSame('10', $abi['vt']);
        $this->assertSame(2, $list->fresh()->values()->where('vt', '10')->where('status', 'active')->count());
    }

    private function storeOwnerList(Brand $brand, string $source = 'provider'): void
    {
        $rows = [
            ['1', 'P', 'Proposer'],
            ['2', 'D2', 'Driver 2'],
            ['3', 'D3', 'Driver 3'],
            ['4', 'D4', 'Driver 4'],
            ['5', 'D5', 'Driver 5'],
            ['6', 'C', 'Company'],
            ['7', 'S', 'Spouse'],
            ['8', 'V', 'Vcl Lsg Co'],
            ['9', 'O', 'Other'],
            ['11', 'CivP', 'CivilPartn'],
            ['16', 'Pa', 'Parent'],
            ['17', 'Er', 'Employer'],
        ];
        $items = [];

        foreach ($rows as [$vt, $code, $description]) {
            $items[] = [
                'abi_code' => '',
                'abi_description' => '',
                'vt' => $vt,
                'vt_code' => $code,
                'vt_description' => $description,
            ];
        }

        app(HostedQuotesEnumerationService::class)->replaceValues(
            $brand,
            'Motor',
            'UQR08',
            'Vehicle/Owner',
            $items,
            [],
            $source,
        );
    }

    private function quotation(Brand $brand, string $reference, string $source, string $owner): Quotation
    {
        $customer = Customer::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-'.$reference,
            'status' => 'active',
            'display_name' => 'Casey Driver',
            'first_name' => 'Casey',
            'last_name' => 'Driver',
        ]);
        $quotation = Quotation::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'customer_id' => $customer->id,
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'reference' => $reference,
            'status' => 'draft',
            'source' => $source,
            'currency' => 'GBP',
        ]);
        $quotation->versions()->create([
            'version_number' => 1,
            'status' => 'draft',
            'proposal_data' => ['motor_risk' => ['values' => ['owner' => $owner, 'keeper' => 'spouse']]],
        ]);

        return $quotation;
    }

    private function staff(Brand $brand): User
    {
        $user = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach(
            Role::query()->where('slug', 'super-administrator')->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );

        return $user;
    }
}

<?php

namespace Tests\Feature;

use App\Integrations\Brooms\BroomsPolicyFields;
use App\Integrations\Brooms\OpenInterchangeBrandCode;
use App\Integrations\HostedQuotes\HostedQuotesEnumerationService;
use App\Integrations\HostedQuotes\HostedQuotesExchange;
use App\Integrations\HostedQuotes\HostedQuotesRequestXml;
use App\Integrations\HostedQuotes\HostedQuotesSettings;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\HostedQuoteList;
use App\Models\InsurancePolicy;
use App\Models\Product;
use App\Models\Quotation;
use App\Services\Motor\MotorRiskRecorder;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class HostedQuotesSharedAccountTest extends TestCase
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
            'integrations.providers.hosted_quotes.accounts.riviera_group.requestor_id' => 'REQ-SHARED',
            'integrations.providers.hosted_quotes.accounts.riviera_group.broker_reference' => 'REF-SHARED',
            'integrations.providers.hosted_quotes.brands.G2I.requestor_id' => 'REQ-G2I',
        ]);
    }

    public function test_riviera_and_all_sport_share_one_account_and_keep_their_own_quotations(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $got2 = Brand::query()->where('code', 'G2I')->firstOrFail();
        $settings = app(HostedQuotesSettings::class);

        $this->assertSame('riviera_group', $settings->accountKey($riviera));
        $this->assertSame('riviera_group', $settings->accountKey($allSport));
        $this->assertNull($settings->accountKey($got2));
        $this->assertSame('REQ-SHARED', $settings->requestorId($riviera));
        $this->assertSame($settings->requestorId($riviera), $settings->requestorId($allSport));
        $this->assertSame($settings->brokerReference($riviera), $settings->brokerReference($allSport));
        $this->assertSame($settings->fingerprint($riviera), $settings->fingerprint($allSport));
        $this->assertSame('REQ-G2I', $settings->requestorId($got2));
        $this->assertNotSame($settings->fingerprint($riviera), $settings->fingerprint($got2));

        app(HostedQuotesEnumerationService::class)->replaceValues($riviera, 'Motor', 'UQR08', 'Vehicle/Owner', [[
            'abi_code' => '1',
            'abi_description' => 'Proposer',
            'vt' => '1',
            'vt_code' => 'P',
            'vt_description' => 'Proposer',
        ]], [], 'provider');
        $stored = HostedQuoteList::query()->count();

        app(HostedQuotesEnumerationService::class)->replaceValues($allSport, 'Motor', 'UQR08', 'Vehicle/Owner', [[
            'abi_code' => '1',
            'abi_description' => 'Proposer',
            'vt' => '1',
            'vt_code' => 'P',
            'vt_description' => 'Proposer',
        ]], [], 'provider');

        $this->assertSame($stored, HostedQuoteList::query()->count());
        $this->assertSame(0, HostedQuoteList::query()->where('brand_id', $allSport->id)->count());
        $this->assertSame(0, HostedQuoteList::query()->where('brand_id', $got2->id)->count());
        $this->assertSame(['1' => 'Proposer'], app(HostedQuotesEnumerationService::class)->providerOptions($allSport, 'Motor', 'UQR08'));
        $this->assertSame([], app(HostedQuotesEnumerationService::class)->providerOptions($got2, 'Motor', 'UQR08'));

        $customer = Customer::query()->create([
            'brand_id' => $allSport->id,
            'legal_entity_id' => $allSport->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-ASI-SHARED',
            'status' => 'active',
            'display_name' => 'Casey Driver',
            'first_name' => 'Casey',
            'last_name' => 'Driver',
        ]);
        $quotation = Quotation::query()->create([
            'brand_id' => $allSport->id,
            'legal_entity_id' => $allSport->legal_entity_id,
            'customer_id' => $customer->id,
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'reference' => 'QTE-ASI-SHARED',
            'status' => 'draft',
            'source' => 'agent',
            'currency' => 'GBP',
        ]);
        $quotation->versions()->create([
            'version_number' => 1,
            'status' => 'draft',
            'proposal_data' => ['motor_risk' => ['values' => ['owner' => 'policyholder', 'make' => 'Ford']]],
        ]);

        app(MotorRiskRecorder::class)->save($quotation, ['owner' => '', 'make' => 'Ford'], []);

        $quotation->refresh();
        $this->assertSame($allSport->id, $quotation->brand_id);
        $this->assertSame('policyholder', $quotation->latestVersion?->proposal_data['motor_risk']['values']['owner']);
        $this->assertSame('Ford', $quotation->latestVersion?->proposal_data['motor_risk']['values']['make']);
        $this->assertArrayNotHasKey('owner', $quotation->latestVersion?->proposal_data['motor_risk']['selections'] ?? []);

        $started = $this->post(route('quote.all-sport.private-car.store'), [
            'registration' => 'AS12CAR',
            'make' => 'Ford',
            'model' => 'Focus',
            'owner' => '1',
            'keeper' => '1',
        ]);
        $started->assertRedirect();
        $created = Quotation::withoutGlobalScopes()->where('reference', 'like', 'QTE-ASI-%')->where('id', '!=', $quotation->id)->firstOrFail();
        $this->assertSame($allSport->id, $created->brand_id);
        $this->assertSame('1', $created->latestVersion?->proposal_data['motor_risk']['values']['owner']);

        $rivieraQuote = Quotation::query()->create([
            'brand_id' => $riviera->id,
            'legal_entity_id' => $riviera->legal_entity_id,
            'customer_id' => Customer::query()->create([
                'brand_id' => $riviera->id,
                'legal_entity_id' => $riviera->legal_entity_id,
                'type' => 'individual',
                'reference' => 'CUS-RIV-SHARED',
                'status' => 'active',
                'display_name' => 'River Quote',
            ])->id,
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'reference' => 'QTE-RIV-SHARED',
            'status' => 'draft',
            'source' => 'agent',
            'currency' => 'GBP',
        ]);
        $this->assertSame($riviera->id, Quotation::withoutGlobalScopes()->findOrFail($rivieraQuote->id)->brand_id);

        $request = app(HostedQuotesRequestXml::class)->motorQuote('REQ-SHARED', 'REF-SHARED', '99');
        $this->assertStringNotContainsString('<Brand>', $request);
        $this->assertSame(0, app(HostedQuotesExchange::class)->soapCalls);
        $this->assertFalse(config('integrations.providers.hosted_quotes.external_calls_authorised'));
    }

    public function test_open_interchange_uses_the_confirmed_brand_code_and_leaves_all_sport_blank(): void
    {
        $riviera = new Brand(['code' => 'RIV', 'name' => 'Riviera Insurance']);
        $allSport = new Brand(['code' => 'HBR', 'name' => 'All Sport Insurance']);
        $codes = app(OpenInterchangeBrandCode::class);

        $this->assertSame('Riviera', $codes->forBrand($riviera));
        $this->assertSame('', $codes->forBrand($allSport));

        $rivieraPolicy = $this->policy($riviera);
        $allSportPolicy = $this->policy($allSport);
        $fields = app(BroomsPolicyFields::class);

        $this->assertSame('Riviera', $fields->forPolicy($rivieraPolicy)[1]['bpy']['Brand']);
        $this->assertSame('', $fields->forPolicy($allSportPolicy)[1]['bpy']['Brand']);
        $this->assertNotSame('All Sport Insurance', $fields->forPolicy($allSportPolicy)[1]['bpy']['Brand']);
    }

    private function policy(Brand $brand): InsurancePolicy
    {
        $customer = new Customer(['first_name' => 'Casey', 'last_name' => 'Driver']);
        $customer->setRelation('brand', $brand);
        $customer->setRelation('addresses', new Collection);
        $quotation = new Quotation;
        $quotation->setRelation('latestVersion', null);
        $quotation->setRelation('externalReferences', new Collection);
        $policy = new InsurancePolicy;
        $policy->setRelation('customer', $customer);
        $policy->setRelation('product', new Product(['code' => 'gap']));
        $policy->setRelation('insurer', null);
        $policy->setRelation('quotation', $quotation);
        $policy->setRelation('externalReferences', new Collection);

        return $policy;
    }
}

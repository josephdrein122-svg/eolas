<?php

namespace Tests\Feature;

use App\Integrations\OpenGi\OpenGiExportCaller;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\IntegrationAuditEvent;
use App\Models\Quotation;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class CustomerOpenGiLookupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
        ]);
    }

    public function test_a_local_customer_search_does_not_call_open_gi(): void
    {
        $caller = $this->caller();
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        Customer::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-HBR-LOOKUP',
            'status' => 'active',
            'first_name' => 'Harbour',
            'last_name' => 'Example',
            'display_name' => 'Harbour Example',
            'email' => 'harbour.example@example.com',
        ]);

        $this->actingAs($this->user('casey.brooks@eolas.test'))
            ->get(route('customers.index', ['q' => 'Harbour Example']))
            ->assertOk()
            ->assertSee('Harbour Example')
            ->assertDontSee('Search Open GI');

        $this->assertSame(0, $caller->calls);
    }

    public function test_a_reference_search_stays_on_eolas_until_the_open_gi_tab_is_chosen(): void
    {
        $caller = $this->caller();

        $this->actingAs($this->user('casey.brooks@eolas.test'))
            ->get(route('customers.index', ['q' => 'TEAX001']))
            ->assertOk()
            ->assertSee('Open GI')
            ->assertSee('No customers match this search.')
            ->assertDontSee('No matching customer in Eòlas')
            ->assertDontSee('Search Open GI')
            ->assertDontSee('Prospect reference')
            ->assertDontSee('Adrian Testbridge');

        $this->actingAs($this->user('casey.brooks@eolas.test'))
            ->get(route('customers.index', ['source' => 'open-gi']))
            ->assertOk()
            ->assertSee('Prospect reference')
            ->assertDontSee('No customers match this search.');

        $this->actingAs($this->user('sam.patel@eolas.test'))
            ->get(route('customers.index', ['q' => 'TEAX001', 'source' => 'open-gi']))
            ->assertOk()
            ->assertDontSee('Open GI')
            ->assertDontSee('Prospect reference')
            ->assertDontSee('Search Open GI');

        $this->assertSame(0, $caller->calls);
    }

    public function test_an_explicit_lookup_shows_the_prospect_and_does_not_save_it(): void
    {
        config([
            'integrations.providers.open_gi_lookup.enabled' => true,
            'integrations.providers.open_gi_lookup.branch' => '1',
            'integrations.providers.open_gi_interchange.branch' => '1',
        ]);
        $caller = $this->caller($this->prospectXml());
        $customers = Customer::query()->count();
        $policies = InsurancePolicy::query()->count();

        $this->followingRedirects()
            ->actingAs($this->user('casey.brooks@eolas.test'))
            ->post(route('customers.open-gi-lookup'), [
                'reference' => 'TEAX001',
                'q' => 'TEAX001',
            ])
            ->assertOk()
            ->assertSee('Adrian Testbridge')
            ->assertSee('Broker reference')
            ->assertSee('TEAX001')
            ->assertSee('Policy reference')
            ->assertSee('TEAX001PC1')
            ->assertSee('Vehicle registration')
            ->assertSee('TESTREG')
            ->assertSee('adrian.testbridge@example.com')
            ->assertSee('1 Example Street')
            ->assertSee('ZZ99 9ZZ')
            ->assertSee('01234 567890')
            ->assertSee('07123 456789')
            ->assertDontSee('New quote')
            ->assertDontSee('Import into Eòlas')
            ->assertDontSee('other@example.com')
            ->assertDontSee('131072')
            ->assertDontSee('Branch 0')
            ->assertDontSee('<xmlreply');

        $this->assertSame(1, $caller->calls);
        $this->assertSame('0', $caller->branch);
        $this->assertStringContainsString('<Char20.1>export-apm</Char20.1>', $caller->xml);
        $this->assertStringContainsString('<branch>0</branch>', $caller->xml);
        $this->assertStringNotContainsString('<branch>1</branch>', $caller->xml);
        $this->assertStringContainsString('TEAX001PC1', $caller->xml);
        $this->assertStringNotContainsString('create-apm', $caller->xml);
        $this->assertSame($customers, Customer::query()->count());
        $this->assertSame($policies, InsurancePolicy::query()->count());
        $this->assertSame('1', config('integrations.providers.open_gi_interchange.branch'));
        $this->assertSame(0, IntegrationAuditEvent::query()->where('operation', 'export-apm')->count());
    }

    public function test_an_unknown_reference_and_a_connection_failure_leave_the_customer_list_intact(): void
    {
        config(['integrations.providers.open_gi_lookup.enabled' => true]);
        $caller = $this->caller('<xmlreply><messages><result>FAIL</result></messages></xmlreply>');
        $customers = Customer::query()->count();
        $policies = InsurancePolicy::query()->count();

        $this->followingRedirects()
            ->actingAs($this->user('casey.brooks@eolas.test'))
            ->post(route('customers.open-gi-lookup'), ['reference' => 'TEAX999', 'q' => 'TEAX999'])
            ->assertOk()
            ->assertSee('No Open GI prospect was found for TEAX999.');

        $caller->throw = true;

        $this->followingRedirects()
            ->actingAs($this->user('casey.brooks@eolas.test'))
            ->post(route('customers.open-gi-lookup'), ['reference' => 'TEAX001', 'q' => 'TEAX001'])
            ->assertOk()
            ->assertSee('Open GI could not be reached. The customer list is unchanged.')
            ->assertDontSee('secret licence should not leak');

        $this->assertSame($customers, Customer::query()->count());
        $this->assertSame($policies, InsurancePolicy::query()->count());
    }

    public function test_a_name_a_switched_off_lookup_and_another_brand_do_not_call_open_gi(): void
    {
        config(['integrations.providers.open_gi_lookup.enabled' => false]);
        $caller = $this->caller();
        $casey = $this->user('casey.brooks@eolas.test');

        $this->followingRedirects()
            ->actingAs($casey)
            ->post(route('customers.open-gi-lookup'), ['reference' => 'Adrian Testbridge', 'q' => 'Adrian Testbridge'])
            ->assertOk()
            ->assertSee('Open GI lookup accepts an exact prospect reference only.');

        $this->followingRedirects()
            ->actingAs($casey)
            ->post(route('customers.open-gi-lookup'), ['reference' => 'TEAX001', 'q' => 'TEAX001'])
            ->assertOk()
            ->assertSee('Open GI lookup is switched off.');

        $this->actingAs($this->user('sam.patel@eolas.test'))
            ->post(route('customers.open-gi-lookup'), ['reference' => 'TEAX001', 'q' => 'TEAX001'])
            ->assertForbidden();

        auth()->logout();

        $this->post(route('customers.open-gi-lookup'), ['reference' => 'TEAX001'])
            ->assertRedirect(route('login'));

        $this->assertSame(0, $caller->calls);
        $this->assertSame('1', config('integrations.providers.open_gi_interchange.branch'));
    }

    public function test_lookup_stays_on_the_live_branch_when_config_names_the_test_branch(): void
    {
        config([
            'integrations.providers.open_gi_lookup.enabled' => true,
            'integrations.providers.open_gi_lookup.branch' => '1',
            'integrations.providers.open_gi_interchange.branch' => '1',
        ]);
        $caller = $this->caller($this->prospectXml());

        $this->followingRedirects()
            ->actingAs($this->user('casey.brooks@eolas.test'))
            ->post(route('customers.open-gi-lookup'), ['reference' => 'TEAX001', 'q' => 'TEAX001'])
            ->assertOk()
            ->assertSee('Adrian Testbridge')
            ->assertDontSee('Branch 0');

        $this->assertSame('0', $caller->branch);
        $this->assertStringContainsString('<branch>0</branch>', $caller->xml);
        $this->assertStringNotContainsString('<branch>1</branch>', $caller->xml);
        $this->assertStringNotContainsString('create-apm', $caller->xml);
        $this->assertSame('1', config('integrations.providers.open_gi_interchange.branch'));
    }

    public function test_a_new_quote_copies_the_prospect_profile_and_does_not_call_open_gi_again(): void
    {
        $this->seed(InsuranceCatalogueSeeder::class);
        config([
            'integrations.providers.open_gi_lookup.enabled' => true,
            'integrations.providers.open_gi_lookup.branch' => '1',
            'integrations.providers.open_gi_interchange.branch' => '1',
        ]);
        $caller = $this->caller($this->prospectXml());
        $alex = $this->user('alex.morgan@eolas.test');
        $alex->forceFill(['current_brand_id' => Brand::query()->where('code', 'HBR')->value('id')])->save();
        $policies = InsurancePolicy::query()->count();

        $this->actingAs($alex)->post(route('customers.open-gi-lookup'), [
            'reference' => 'TEAX001',
        ])->assertRedirect(route('customers.index', ['source' => 'open-gi', 'q' => 'TEAX001']));

        $this->actingAs($alex)
            ->post(route('customers.open-gi-quote'), ['reference' => 'TEAX001'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Quotation started from the Open GI prospect. No insurer was contacted.');

        $customer = Customer::query()->where('email', 'adrian.testbridge@example.com')->firstOrFail();
        $customer->load('addresses');
        $address = $customer->addresses->first();
        $quotation = Quotation::query()->where('customer_id', $customer->id)->firstOrFail();
        $values = $quotation->latestVersion?->proposal_data['motor_risk']['values'] ?? [];

        $this->assertSame('Adrian', $customer->first_name);
        $this->assertSame('Testbridge', $customer->last_name);
        $this->assertSame('Mr', $customer->title);
        $this->assertSame('01234 567890', $customer->phone);
        $this->assertSame('07123 456789', $customer->mobile);
        $this->assertSame('1980-01-01', $customer->date_of_birth?->toDateString());
        $this->assertSame('1 Example Street', $address?->line_1);
        $this->assertSame('Exampletown', $address?->city);
        $this->assertSame('ZZ99 9ZZ', $address?->postcode);
        $this->assertSame('agent', $quotation->source);
        $this->assertSame('TESTREG', $values['registration'] ?? null);
        $this->assertSame('ZZ99 9ZZ', $values['postcode'] ?? null);
        $this->assertSame('1 Example Street', $values['address_line_1'] ?? null);
        $this->assertSame('Exampletown', $values['city'] ?? null);
        $this->assertSame('1980-01-01', $values['date_of_birth'] ?? null);
        $this->assertSame(5, (int) ($values['ncb_years'] ?? 0));

        $this->actingAs($alex)
            ->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'customer']))
            ->assertOk()
            ->assertSee('Adrian')
            ->assertSee('Testbridge')
            ->assertSee('adrian.testbridge@example.com')
            ->assertSee('01234 567890');

        $this->actingAs($alex)
            ->get(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'address']))
            ->assertOk()
            ->assertSee('1 Example Street')
            ->assertSee('Exampletown')
            ->assertSee('ZZ99 9ZZ');

        $this->assertSame(1, $caller->calls);
        $this->assertSame('0', $caller->branch);
        $this->assertStringNotContainsString('create-apm', $caller->xml);
        $this->assertSame($policies, InsurancePolicy::query()->count());
        $this->assertSame(0, $quotation->latestVersion?->options()->count());
        $this->assertSame('1', config('integrations.providers.open_gi_interchange.branch'));

        $customers = Customer::query()->count();

        $this->actingAs($alex)
            ->post(route('customers.open-gi-quote'), ['reference' => 'TEAX001'])
            ->assertRedirect(route('customers.index', ['source' => 'open-gi', 'q' => 'TEAX001']));

        $this->actingAs($this->user('casey.brooks@eolas.test'))
            ->post(route('customers.open-gi-quote'), ['reference' => 'TEAX001'])
            ->assertForbidden();

        auth()->logout();

        $this->post(route('customers.open-gi-quote'), ['reference' => 'TEAX001'])
            ->assertRedirect(route('login'));

        $this->assertSame($customers, Customer::query()->count());
        $this->assertSame(1, $caller->calls);
    }

    private function caller(?string $response = null): OpenGiExportCaller
    {
        $caller = new class($response) implements OpenGiExportCaller
        {
            public int $calls = 0;

            public string $xml = '';

            public string $branch = '';

            public bool $throw = false;

            public function __construct(public ?string $response) {}

            public function processMessage(string $xml, string $branch): string
            {
                $this->calls++;
                $this->xml = $xml;
                $this->branch = $branch;

                if ($this->throw) {
                    throw new RuntimeException('secret licence should not leak');
                }

                return $this->response ?? '';
            }
        };
        $this->app->instance(OpenGiExportCaller::class, $caller);

        return $caller;
    }

    private function user(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    private function prospectXml(): string
    {
        return <<<'XML'
<xmlreply>
    <messages><result>OK</result><usageremaining>424242</usageremaining></messages>
    <apmdata>
        <apmpolicy>
            <p.py>
                <KEY>999</KEY>
                <broker.ref>131072</broker.ref>
                <polref>TEAX001PC1</polref>
                <prospect.ref>TEAX001</prospect.ref>
                <ptype>PC</ptype>
            </p.py>
            <pc>
                <name>Adrian Testbridge</name>
                <birthdate>01/01/1980</birthdate>
                <private.mileage>5000</private.mileage>
                <ncb.type>Private Car</ncb.type>
                <own.ncb>5</own.ncb>
            </pc>
            <cf>
                <cover.date>01/12/2026</cover.date>
                <reg>TESTREG</reg>
            </cf>
        </apmpolicy>
        <prospect>
            <p.cm>
                <KEY>888</KEY>
                <broker.ref>131072</broker.ref>
                <refno>TEAX001</refno>
                <name>Adrian Testbridge</name>
                <addr1>1 Example Street</addr1>
                <addr3>Exampletown</addr3>
                <pcode>ZZ99 9ZZ</pcode>
                <title>Mr</title>
                <forenames>Adrian</forenames>
                <dob>01/01/1980</dob>
                <email>adrian.testbridge@example.com</email>
                <email1>other@example.com</email1>
                <tel>01234 567890</tel>
                <mobile>07123 456789</mobile>
            </p.cm>
        </prospect>
    </apmdata>
</xmlreply>
XML;
    }
}

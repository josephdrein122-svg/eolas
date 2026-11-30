<?php

namespace Tests\Feature;

use App\Integrations\OpenGi\OpenGiExportCaller;
use App\Integrations\OpenGi\OpenGiHistoryLookup;
use App\Integrations\OpenGi\OpenGiInterchangeTransport;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OpenGiProspectTestTest extends TestCase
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

    public function test_a_guest_is_redirected_to_login(): void
    {
        $this->get(route('open-gi-test.create'))->assertRedirect(route('login'));
    }

    public function test_an_agent_and_a_read_only_user_cannot_open_the_lookup(): void
    {
        $this->actingAs($this->user('sales-agent'))->get(route('open-gi-test.create'))->assertForbidden();
        $this->actingAs($this->user('read-only'))->get(route('open-gi-test.create'))->assertForbidden();
    }

    public function test_the_export_page_does_not_call_open_gi_until_a_confirmed_send(): void
    {
        config([
            'integrations.providers.open_gi_interchange.branch' => '1',
            'integrations.providers.open_gi_lookup.branch' => '0',
            'integrations.providers.open_gi_export_test.enabled' => true,
        ]);
        $caller = $this->caller();
        $transport = new class implements OpenGiInterchangeTransport
        {
            public int $calls = 0;

            public function processMessage(string $envelope): string
            {
                $this->calls++;

                return '';
            }
        };
        $this->app->instance(OpenGiInterchangeTransport::class, $transport);
        $admin = $this->user('super-administrator');
        $customers = Customer::query()->count();
        $quotations = Quotation::query()->count();
        $policies = InsurancePolicy::query()->count();

        $this->actingAs($admin)
            ->get(route('open-gi-test.create'))
            ->assertOk()
            ->assertSee('Open GI — XML Export Tester')
            ->assertSee('export-apm')
            ->assertSee('Preview XML')
            ->assertDontSee('create-apm');

        $this->actingAs($admin)->post(route('open-gi-test.export'), [
            'broker_ref' => 'TEAX001',
            'policy_ref' => 'TEAX001PC1',
            'intent' => 'preview',
        ])->assertOk()->assertSee('export-apm')->assertSee('<branch>0</branch>')->assertDontSee('<branch>1</branch>');

        $this->actingAs($admin)->post(route('open-gi-test.export'), [
            'broker_ref' => 'TEAX001',
            'policy_ref' => 'TEAX001PC1',
            'intent' => 'send',
            'confirm_send' => '1',
        ])->assertOk()->assertSee('export-apm');

        $this->assertSame(1, $caller->calls);
        $this->assertStringContainsString('export-apm', $caller->xml);
        $this->assertStringNotContainsString('create-apm', $caller->xml);
        $this->assertSame('0', $caller->branch);
        $this->assertSame(0, $transport->calls);
        $this->assertSame($customers, Customer::query()->count());
        $this->assertSame($quotations, Quotation::query()->count());
        $this->assertSame($policies, InsurancePolicy::query()->count());
        $this->assertSame('0', config('integrations.providers.open_gi_history.branch'));
        $this->assertSame('0', app(OpenGiHistoryLookup::class)->report()['branch']);
        $this->assertNull(app(OpenGiHistoryLookup::class)->report()['retrieval_operation']);
        $this->assertSame([], app(OpenGiHistoryLookup::class)->report()['searches']);
        $this->assertSame('1', config('integrations.providers.open_gi_interchange.branch'));
    }

    private function caller(): OpenGiExportCaller
    {
        $caller = new class implements OpenGiExportCaller
        {
            public int $calls = 0;

            public string $xml = '';

            public string $branch = '';

            public function processMessage(string $xml, string $branch): string
            {
                $this->calls++;
                $this->xml = $xml;
                $this->branch = $branch;

                return '<xmlreply><messages><result>OK</result></messages></xmlreply>';
            }
        };
        $this->app->instance(OpenGiExportCaller::class, $caller);

        return $caller;
    }

    private function user(string $role): User
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $user = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach(
            Role::query()->where('slug', $role)->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );

        return $user;
    }
}

<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Services\Quotes\InternalQuoteSections;
use App\Services\Quotes\QuoteSectionCompletion;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecordListingTest extends TestCase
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
    }

    public function test_customer_quotation_and_task_lists_page_ten_rows_and_keep_the_query(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $other = Brand::query()->where('code', 'G2I')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $product = Product::query()->where('code', 'taxi')->firstOrFail();

        foreach (range(1, 11) as $number) {
            $label = sprintf('%02d', $number);
            $customer = Customer::query()->create([
                'brand_id' => $brand->id,
                'legal_entity_id' => $brand->legal_entity_id,
                'type' => 'individual',
                'reference' => 'CUS-PAGE-'.$label,
                'status' => 'active',
                'first_name' => 'Zedlisting',
                'last_name' => $label,
                'display_name' => 'Zedlisting '.$label,
                'email' => 'zedlisting-'.$label.'@example.com',
            ]);
            Quotation::query()->create([
                'brand_id' => $brand->id,
                'legal_entity_id' => $brand->legal_entity_id,
                'customer_id' => $customer->id,
                'product_id' => $product->id,
                'reference' => 'QTE-PAGE-'.$label,
                'status' => 'draft',
                'source' => 'agent',
                'inception_date' => '2026-12-01',
                'currency' => 'GBP',
                'created_by' => $agent->id,
            ]);
            Task::query()->create([
                'brand_id' => $brand->id,
                'assigned_user_id' => $agent->id,
                'title' => 'Paged task '.$label,
                'priority' => 'normal',
                'status' => 'open',
                'due_at' => now()->addDays($number),
            ]);
        }

        Customer::query()->create([
            'brand_id' => $other->id,
            'legal_entity_id' => $other->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-PAGE-OTHER',
            'status' => 'active',
            'display_name' => 'Zedlisting Other Brand',
            'email' => 'zedlisting-other@example.com',
        ]);

        $this->actingAs($agent)->get(route('customers.index', ['q' => 'Zedlisting']))
            ->assertOk()
            ->assertSee('11 records')
            ->assertSee('Zedlisting 01')
            ->assertSee('Zedlisting 10')
            ->assertDontSee('Zedlisting 11')
            ->assertDontSee('Zedlisting Other Brand');

        $this->actingAs($agent)->get(route('customers.index', ['q' => 'Zedlisting', 'page' => 2, 'sort' => 'display_name', 'dir' => 'asc']))
            ->assertOk()
            ->assertSee('Zedlisting 11')
            ->assertDontSee('Zedlisting 01');

        $this->actingAs($agent)->get(route('customers.index', ['q' => 'Zedlisting', 'per_page' => 25]))
            ->assertOk()
            ->assertSee('Zedlisting 11');

        $this->actingAs($agent)->get(route('customers.index', ['q' => 'Zedlisting', 'per_page' => 99]))
            ->assertOk()
            ->assertDontSee('Zedlisting 11');

        $this->actingAs($agent)->get(route('quotations.index', ['q' => 'QTE-PAGE']))
            ->assertOk()
            ->assertSee('11 records')
            ->assertSee('page 1 of 2');

        $this->actingAs($agent)->get(route('quotations.index', ['q' => 'QTE-PAGE', 'status' => 'quoted']))
            ->assertOk()
            ->assertSee('0 records')
            ->assertSee('No quotations yet.');

        $this->actingAs($agent)->get(route('tasks.index', ['scope' => 'mine']))
            ->assertOk()
            ->assertSee('11 records')
            ->assertSee('Paged task 01')
            ->assertDontSee('Paged task 11');

        $this->actingAs($agent)->get(route('tasks.index', ['scope' => 'mine', 'page' => 2]))
            ->assertOk()
            ->assertSee('Paged task 11');

        $this->actingAs($agent)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Workspace')
            ->assertSee('My Work')
            ->assertSee('Insurance')
            ->assertSee('Intelligence')
            ->assertSee('Administration')
            ->assertSee('My Tasks')
            ->assertSee('AI Hub')
            ->assertDontSee('Management');
    }

    public function test_an_internal_taxi_quotation_uses_the_shared_catalogue_and_a_compact_header(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
            'first_name' => 'Robin',
            'last_name' => 'Caller',
            'email' => 'robin.ticks@example.com',
            'phone' => '01273000000',
        ])->assertRedirect();

        $quotation = Quotation::query()->where('source', 'agent')->firstOrFail();
        $page = $this->actingAs($agent)->get(route('quotations.show', $quotation));

        $page->assertOk()
            ->assertSee($quotation->reference.' — Robin Caller')
            ->assertSee('required details')
            ->assertSee('Edit risk')
            ->assertSee('Overview')
            ->assertDontSee('Quotation details')
            ->assertDontSee('External quotations — Aggregator')
            ->assertDontSee('Send to Underwriter')
            ->assertDontSee('Sporting profession')
            ->assertDontSee('Selected broker');

        $cover = $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'cover']));
        $cover->assertOk()
            ->assertSee('Driveway')
            ->assertSee('Policyholder')
            ->assertSee('No NVT code is confirmed for daytime location')
            ->assertSee('No NVT code is confirmed for the registered owner')
            ->assertDontSee('broker-bar', false);

        $html = $page->getContent();
        $this->assertDoesNotMatchRegularExpression('/tab-tick[^>]*>✓<\/span>\s*Activity/', $html);
        $this->assertDoesNotMatchRegularExpression('/tab-tick[^>]*>✓<\/span>\s*Insurer Results/', $html);

        $internal = collect(app(InternalQuoteSections::class)->forProduct('taxi')['cover']['fields'])->firstWhere('name', 'kept_day');
        $public = collect(config('quote.products.taxi.steps.cover.fields'))->firstWhere('name', 'kept_day');
        $this->assertSame($public['options'], $internal['options']);

        $completion = app(QuoteSectionCompletion::class);
        $fields = [
            ['name' => 'claims', 'type' => 'select', 'complete_rules' => ['required', 'string']],
            ['name' => 'claim_date', 'type' => 'date', 'complete_rules' => ['required_if:claims,yes', 'date'], 'show_when' => ['field' => 'claims', 'value' => 'yes']],
            ['name' => 'token', 'type' => 'hidden', 'complete_rules' => ['required']],
        ];
        $this->assertFalse($completion->complete($fields, ['claims' => '']));
        $this->assertTrue($completion->complete($fields, ['claims' => 'no']));
        $this->assertFalse($completion->complete($fields, ['claims' => 'yes']));
        $this->assertTrue($completion->complete($fields, ['claims' => 'yes', 'claim_date' => '2020-01-01']));
    }

    private function staff(string $role, Brand $brand): User
    {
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

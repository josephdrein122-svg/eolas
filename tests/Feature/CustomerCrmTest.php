<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Customer;
use App\Models\CustomerRelationship;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerCrmTest extends TestCase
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

    public function test_an_agent_can_create_an_individual_and_an_organisation_and_link_them(): void
    {
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();

        $this->actingAs($sam)->post(route('customers.store'), [
            'type' => 'individual',
            'title' => 'Ms',
            'first_name' => 'Helen',
            'last_name' => 'Cartwright',
            'email' => 'helen.cartwright@example.com',
            'line_1' => '18 Kingsway',
            'city' => 'Brighton',
            'postcode' => 'BN1 4GH',
            'country' => 'GB',
        ])->assertRedirect();

        $this->actingAs($sam)->post(route('customers.store'), [
            'type' => 'organisation',
            'organisation_name' => 'North Quay Taxis Ltd',
            'company_number' => '99999911',
            'email' => 'office@northquay.example',
        ])->assertRedirect();

        $helen = Customer::query()->where('email', 'helen.cartwright@example.com')->firstOrFail();
        $taxis = Customer::query()->where('company_number', '99999911')->firstOrFail();

        $this->actingAs($sam)->post(route('customers.relationships.store', $taxis), [
            'individual_id' => $helen->id,
            'relationship_type' => 'director',
            'job_title' => 'Director',
            'is_primary_contact' => '1',
        ])->assertRedirect();

        $this->assertTrue(CustomerRelationship::query()
            ->where('organisation_id', $taxis->id)
            ->where('individual_id', $helen->id)
            ->where('relationship_type', 'director')
            ->exists());

        $this->actingAs($sam)
            ->get(route('customers.show', ['customer' => $helen, 'tab' => 'people']))
            ->assertOk()
            ->assertSee('Link a record')
            ->assertSee('North Quay Taxis Ltd');
    }

    public function test_matching_records_are_not_merged_unless_the_user_confirms_they_are_separate(): void
    {
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $payload = [
            'type' => 'individual',
            'first_name' => 'Helen',
            'last_name' => 'Cartwright',
            'email' => 'helen.cartwright@example.com',
            'postcode' => 'BN1 4GH',
        ];

        $this->actingAs($sam)->post(route('customers.store'), $payload)->assertRedirect();

        $this->actingAs($sam)->from(route('customers.create'))
            ->post(route('customers.store'), [
                ...$payload,
                'first_name' => 'Helena',
            ])
            ->assertRedirect(route('customers.create'))
            ->assertSessionHas('duplicate_matches');

        $this->assertSame(1, Customer::withoutGlobalScopes()->where('email', 'helen.cartwright@example.com')->count());

        $this->actingAs($sam)->post(route('customers.store'), [
            ...$payload,
            'first_name' => 'Helena',
            'confirm_not_duplicate' => '1',
        ])->assertRedirect();

        $this->assertSame(2, Customer::withoutGlobalScopes()->where('email', 'helen.cartwright@example.com')->count());
    }

    public function test_notes_and_tasks_are_stored_on_the_customer_timeline(): void
    {
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();

        $this->actingAs($sam)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Helen',
            'last_name' => 'Cartwright',
        ]);

        $helen = Customer::query()->where('last_name', 'Cartwright')->firstOrFail();

        $this->actingAs($sam)->post(route('customers.notes.store', $helen), [
            'body' => 'Asked for the renewal pack.',
        ])->assertRedirect();

        $this->actingAs($sam)->post(route('tasks.store'), [
            'title' => 'Prepare the renewal pack',
            'priority' => 'high',
            'customer_id' => $helen->id,
            'due_at' => now()->addDay()->toDateTimeString(),
        ])->assertRedirect();

        $this->assertTrue(Activity::withoutGlobalScopes()->where('customer_id', $helen->id)->where('event', 'customer.note_added')->exists());
        $this->assertTrue(Activity::withoutGlobalScopes()->where('customer_id', $helen->id)->where('event', 'task.created')->exists());

        $this->actingAs($sam)
            ->get(route('customers.show', ['customer' => $helen, 'tab' => 'notes']))
            ->assertOk()
            ->assertSee('Asked for the renewal pack.');
        $this->actingAs($sam)
            ->get(route('customers.show', ['customer' => $helen, 'tab' => 'tasks']))
            ->assertOk()
            ->assertSee('Prepare the renewal pack');

        $this->actingAs($sam)->put(route('customers.update', $helen), [
            'type' => 'individual',
            'status' => 'active',
            'first_name' => 'Helena',
            'last_name' => 'Cartwright',
            'email' => 'helen.cartwright@example.com',
        ])->assertRedirect(route('customers.show', $helen));

        $this->assertSame('Helena Cartwright', $helen->fresh()->display_name);
        $this->assertTrue(Activity::withoutGlobalScopes()->where('customer_id', $helen->id)->where('event', 'customer.updated')->exists());

        $task = Task::query()->where('title', 'Prepare the renewal pack')->firstOrFail();

        $this->actingAs($sam)
            ->patch(route('tasks.status', $task), ['status' => 'completed'])
            ->assertRedirect();

        $task->refresh();
        $this->assertSame('completed', $task->status->value);
        $this->assertNotNull($task->completed_at);
        $this->assertTrue(Activity::withoutGlobalScopes()->where('customer_id', $helen->id)->where('event', 'task.completed')->exists());
    }

    public function test_customer_names_are_escaped(): void
    {
        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();

        $this->actingAs($sam)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => '<script>alert(1)</script>',
            'last_name' => 'Example',
        ])->assertRedirect();

        $customer = Customer::query()->where('last_name', 'Example')->firstOrFail();

        $this->actingAs($sam)
            ->get(route('customers.show', $customer))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }
}

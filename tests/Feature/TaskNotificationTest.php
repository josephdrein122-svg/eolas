<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Customer;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Notifications\StaffNotification;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskNotificationTest extends TestCase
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

    public function test_an_assigned_follow_up_appears_in_tasks_and_opens_from_the_top_bar(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $author = $this->staff('sales-agent', $brand);
        $assignee = $this->staff('sales-agent', $brand);
        $customer = Customer::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-TASK-0001',
            'status' => 'active',
            'display_name' => 'Task Customer',
            'email' => 'task.customer@example.com',
        ]);

        $this->actingAs($author)->post(route('customers.notes.store', $customer), [
            'body' => 'Spoke to the customer. No further action.',
        ])->assertRedirect();

        $this->assertSame(0, Task::query()->count());

        $this->actingAs($author)->post(route('tasks.store'), [
            'title' => 'Call customer tomorrow regarding renewal',
            'description' => 'Confirm the renewal documents.',
            'priority' => 'high',
            'due_at' => now()->addDay()->format('Y-m-d H:i:s'),
            'customer_id' => $customer->id,
            'assigned_user_id' => $assignee->id,
        ])->assertRedirect();

        $task = Task::query()->firstOrFail();
        $this->assertSame($assignee->id, $task->assigned_user_id);
        $this->assertSame($customer->id, $task->customer_id);
        $this->assertSame($brand->id, $task->brand_id);
        $this->assertNotNull($task->due_at);

        $this->actingAs($author)->get(route('tasks.index', ['scope' => 'mine']))
            ->assertOk()
            ->assertDontSee('Call customer tomorrow regarding renewal');

        $notification = $assignee->notifications()->firstOrFail();
        $this->assertNull($notification->read_at);

        $this->actingAs($assignee)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Task assigned')
            ->assertSee('Call customer tomorrow regarding renewal')
            ->assertSee('1', false);

        $this->actingAs($assignee)->get(route('tasks.index'))
            ->assertOk()
            ->assertSee('Call customer tomorrow regarding renewal');

        $this->actingAs($assignee)->get(route('notifications.open', $notification->id))
            ->assertRedirect(route('tasks.show', $task));

        $this->assertNotNull($notification->fresh()->read_at);

        $this->actingAs($author)->post(route('customers.notes.store', $customer), [
            'body' => 'Call about the renewal documents.',
            'follow_up' => '1',
            'follow_up_title' => 'Renewal document call',
            'follow_up_due' => now()->addDays(2)->format('Y-m-d H:i:s'),
        ])->assertRedirect();

        $this->assertSame(1, $author->notifications()->count());
        $this->assertSame('Renewal document call', Task::query()->where('assigned_user_id', $author->id)->value('title'));

        $this->actingAs($assignee)->post(route('notifications.read-all'))->assertRedirect();
        $this->assertSame(0, $assignee->fresh()->unreadNotifications()->count());

        $outsider = $this->staff('sales-agent', Brand::query()->where('code', 'G2I')->firstOrFail());
        $this->actingAs($outsider)->get(route('tasks.show', $task))->assertNotFound();
    }

    public function test_opening_a_notification_follows_the_task_when_the_saved_address_uses_another_port(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $author = $this->staff('sales-agent', $riviera);
        $assignee = $this->staff('sales-agent', $riviera);
        $assignee->brands()->attach($allSport->id);
        $assignee->forceFill(['current_brand_id' => $allSport->id])->save();
        $customer = Customer::query()->create([
            'brand_id' => $riviera->id,
            'legal_entity_id' => $riviera->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-TASK-0002',
            'status' => 'active',
            'display_name' => 'Port Customer',
            'email' => 'port.customer@example.com',
        ]);

        $this->actingAs($author)->withSession(['brand_id' => $riviera->id])->post(route('tasks.store'), [
            'title' => 'Call about the saved notification',
            'priority' => 'normal',
            'customer_id' => $customer->id,
            'assigned_user_id' => $assignee->id,
        ])->assertRedirect();

        $task = Task::query()->where('title', 'Call about the saved notification')->firstOrFail();
        $notification = $assignee->notifications()->firstOrFail();
        $notification->forceFill([
            'data' => [...$notification->data, 'url' => 'http://localhost:8000/tasks/'.$task->id],
        ])->save();

        $this->actingAs($assignee)->withSession(['brand_id' => $allSport->id])
            ->get(route('notifications.open', $notification->id))
            ->assertRedirect(route('tasks.show', $task))
            ->assertSessionHas('brand_id', $riviera->id);

        $assignee->notify(new StaffNotification('Outside link', 'This address is not in Eolas.', 'https://example.test/steal'));

        $this->actingAs($assignee)->get(route('notifications.open', $assignee->unreadNotifications()->firstOrFail()->id))
            ->assertRedirect(route('notifications.index'));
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

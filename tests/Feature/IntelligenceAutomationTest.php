<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\PolicyStatus;
use App\Enums\QuoteStatus;
use App\Jobs\ExecuteAutomation;
use App\Models\Automation;
use App\Models\Brand;
use App\Models\BrandSetting;
use App\Models\CoverStatement;
use App\Models\InsurancePolicy;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\PolicyTransaction;
use App\Models\Product;
use App\Models\ProviderScheme;
use App\Models\Quotation;
use App\Models\QuoteRecovery;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Services\Automation\AutomationEngine;
use App\Services\Tasks\TaskService;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class IntelligenceAutomationTest extends TestCase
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
        Storage::fake('local');
    }

    public function test_revenue_uses_stored_amounts_and_hides_another_brand_and_commercial_figures_from_an_agent(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $sport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->staff('sales-manager', $riviera);
        $agent = $this->staff('sales-agent', $riviera);
        $reader = $this->staff('read-only', $riviera);
        $trainee = $this->staff('trainee', $riviera);
        $sold = $this->quotation($manager, 'taxi');
        $sold->update(['status' => QuoteStatus::Converted]);
        InsurerQuoteSelection::query()->create([
            'brand_id' => $riviera->id,
            'quotation_id' => $sold->id,
            'quote_version_id' => $sold->latestVersion->id,
            'insurer_name' => 'Eridge',
            'annual_premium' => '1000.00',
            'excess' => '400.00',
            'snapshot' => [
                'scheme' => 'EFCN',
                'customer_total' => '1100.00',
                'adjustment' => ['broker_charge' => '25.00', 'commission_discount' => '10.00'],
            ],
            'selected_by' => $manager->id,
            'selected_at' => now(),
        ]);
        $policy = InsurancePolicy::query()->create([
            'brand_id' => $riviera->id,
            'customer_id' => $sold->customer_id,
            'quotation_id' => $sold->id,
            'legal_entity_id' => $sold->legal_entity_id,
            'product_id' => $sold->product_id,
            'policy_number' => 'POL-REV-1',
            'status' => PolicyStatus::Live,
            'inception_date' => now()->toDateString(),
            'expiry_date' => now()->addYear()->toDateString(),
            'currency' => 'GBP',
        ]);
        PolicyTransaction::query()->create([
            'policy_id' => $policy->id,
            'type' => 'new_business',
            'effective_date' => now()->toDateString(),
            'gross_premium' => '1000.00',
            'ipt' => '0.00',
            'commission' => '80.00',
            'fees' => '25.00',
            'net_amount' => '920.00',
        ]);
        $foreign = $sold->replicate();
        $foreign->forceFill([
            'brand_id' => $sport->id,
            'reference' => 'QTE-HBR-FOREIGN',
        ])->save();

        $this->actingAs($trainee)->get(route('intelligence.revenue'))->assertForbidden();

        $this->actingAs($agent)->get(route('intelligence.revenue'))
            ->assertOk()
            ->assertSee('Hidden')
            ->assertDontSee($foreign->reference)
            ->assertDontSee('£80.00');
        $this->actingAs($agent)->get(route('automations.index'))->assertForbidden();

        $this->actingAs($reader)->get(route('intelligence.revenue'))
            ->assertOk()
            ->assertSee('Hidden')
            ->assertDontSee('£80.00');
        $this->actingAs($reader)->get(route('automations.index'))->assertForbidden();

        $this->actingAs($manager)->get(route('intelligence.revenue'))
            ->assertOk()
            ->assertSee($sold->reference)
            ->assertDontSee($foreign->reference)
            ->assertSee('£1,000.00')
            ->assertSee('£25.00')
            ->assertSee('£80.00')
            ->assertSee('£105.00');

        $this->actingAs($manager)->get(route('intelligence.revenue', [
            'from' => '1990-01-01',
            'to' => '1990-01-02',
        ]))->assertOk()->assertDontSee($sold->reference);
    }

    public function test_a_lost_reason_becomes_a_recovery_that_can_be_assigned_but_not_marked_recovered_without_a_sale(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $brand);
        $agent = $this->staff('sales-agent', $brand);
        $quotation = $this->quotation($agent, 'taxi');

        $this->actingAs($agent)->post(route('quotations.lost-reason', $quotation), [
            'reason' => 'price',
            'notes' => 'Customer said the price was too high.',
        ])->assertRedirect();

        $this->assertDatabaseHas('quotation_lost_reasons', [
            'quotation_id' => $quotation->id,
            'reason' => 'price',
        ]);
        $recovery = QuoteRecovery::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame('new', $recovery->status->value);

        $this->actingAs($manager)->post(route('recovery.assign', $recovery), [
            'assigned_user_id' => $agent->id,
        ])->assertRedirect();
        $this->assertSame($agent->id, $recovery->fresh()->assigned_user_id);

        $this->actingAs($agent)->post(route('recovery.status', $recovery), [
            'status' => 'recovered',
        ])->assertSessionHasErrors('status');
        $this->assertSame('assigned', $recovery->fresh()->status->value);

        $this->actingAs($agent)->get(route('recovery.index'))
            ->assertOk()
            ->assertSee($quotation->reference)
            ->assertSee('Estimate');
    }

    public function test_copilot_answers_from_the_quotation_and_creates_a_task_only_after_confirmation(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $other = $this->staff('sales-agent', Brand::query()->where('code', 'HBR')->firstOrFail());
        $quotation = $this->quotation($agent, 'taxi');

        $this->actingAs($agent)->postJson(route('ai.store'), [
            'prompt' => 'Why has this quotation not proceeded to payment? Summarise it.',
            'quotation_id' => $quotation->id,
            'assistant' => 'eolas',
        ])->assertOk()
            ->assertJsonPath('reply', fn (string $reply): bool => str_contains($reply, 'no selected insurer') || str_contains($reply, 'unsold') || str_contains($reply, 'No insurer is selected'));

        $draft = $this->actingAs($agent)->postJson(route('ai.store'), [
            'prompt' => 'Create a follow-up task and draft a follow-up email.',
            'quotation_id' => $quotation->id,
        ])->assertOk()->json();
        $this->assertStringContainsString('not sent', strtolower($draft['reply']));
        $this->assertNotEmpty($draft['actions']);
        $this->assertSame(0, Task::query()->where('quotation_id', $quotation->id)->count());

        $this->actingAs($agent)->post($draft['actions'][0]['confirm_url'])->assertRedirect();
        $this->assertSame(1, Task::query()->where('quotation_id', $quotation->id)->count());

        $this->actingAs($other)->postJson(route('ai.store'), [
            'prompt' => 'Summarise this quotation',
            'quotation_id' => $quotation->id,
        ])->assertForbidden();

        $failure = $this->actingAs($agent)->postJson(route('ai.store'), [
            'prompt' => 'Explain the difference in your own words.',
            'quotation_id' => $quotation->id,
        ])->assertOk();
        $this->assertTrue(
            str_contains((string) $failure->json('reply'), 'not connected')
            || str_contains((string) $failure->json('reply'), 'did not answer')
            || str_contains((string) $failure->json('reply'), 'not_approved')
            || str_contains((string) $failure->json('reply'), 'not approved'),
        );
    }

    public function test_approved_quotation_assistance_sends_only_the_minimised_record(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $quotation = $this->quotation($agent, 'taxi');
        $quotation->customer->forceFill([
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'display_name' => 'Joe Drein',
            'email' => 'joe.drein.secret@example.com',
        ])->save();
        $this->option($quotation, 'Eridge', 'EFCN', '111.11');
        $selection = $quotation->latestVersion->options()->firstOrFail();
        InsurerQuoteSelection::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion->id,
            'insurer_quote_option_id' => $selection->id,
            'insurer_name' => 'Eridge',
            'annual_premium' => '9999.99',
            'excess' => '100.00',
            'snapshot' => ['customer_total' => '111.11'],
            'selected_by' => $agent->id,
            'selected_at' => now(),
        ]);

        BrandSetting::query()->create([
            'brand_id' => $brand->id,
            'key' => 'ai_category_approvals',
            'value' => ['copilot_quotation_assistance' => true],
        ]);
        config([
            'eolas_ai.enabled' => true,
            'eolas_ai.api_key' => 'test-key-not-a-provider-secret',
            'eolas_ai.provider_approved' => true,
            'eolas_ai.transmit' => 'synthetic',
            'eolas_ai.approved_categories' => [],
            'eolas_ai.permitted_brands' => ['RIV'],
            'eolas_ai.base_url' => 'https://api.openai.com/v1',
        ]);
        Http::fake([
            '*' => Http::response([
                'choices' => [['message' => ['content' => 'The stored status is draft and the recorded customer price is £111.11.']]],
                'usage' => ['prompt_tokens' => 8, 'completion_tokens' => 8],
            ], 200),
        ]);

        $reply = $this->actingAs($agent)->postJson(route('ai.store'), [
            'prompt' => 'Summarise why Joe Drein at joe.drein.secret@example.com on '.$quotation->reference.' has not progressed.',
            'quotation_id' => $quotation->id,
        ])->assertOk()->json('reply');

        $this->assertStringContainsString('From the record:', $reply);
        $this->assertStringContainsString('Interpretation, which is not an insurer decision:', $reply);
        $this->assertStringContainsString('£111.11', $reply);
        Http::assertSent(function ($request) use ($quotation): bool {
            $body = $request->body();

            return str_contains($body, 'copilot_quotation_assistance') === false
                && str_contains($body, '111.11')
                && ! str_contains($body, '9999.99')
                && ! str_contains($body, 'joe.drein.secret@example.com')
                && ! str_contains($body, 'Joe Drein')
                && ! str_contains($body, $quotation->reference);
        });
    }

    public function test_cover_statements_come_only_from_the_wording_and_need_approval_before_comparison(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $brand);
        $agent = $this->staff('sales-agent', $brand);
        $quotation = $this->quotation($agent, 'taxi');
        $first = $this->option($quotation, 'Eridge', 'EFCN', '500.00');
        $second = $this->option($quotation, 'Markerstudy', 'MHRN', '530.00');
        $scheme = ProviderScheme::query()->create([
            'brand_id' => $brand->id,
            'provider' => 'nvt',
            'product_code' => 'taxi',
            'insurer_name' => 'Eridge',
            'scheme_code' => 'EFCN',
            'scheme_name' => 'Eridge',
            'provider_key' => 'nvt:taxi:eridge:efcn-cover',
            'discovery_status' => 'discovered',
            'source_label' => 'Test wording',
        ]);

        $this->actingAs($manager)->post(route('documents.insurers.store', $scheme), [
            'name' => 'Eridge wording',
            'category' => 'wording',
            'effective_on' => now()->subDay()->toDateString(),
            'file' => UploadedFile::fake()->createWithContent('wording.txt', 'Windscreen cover is included. Courtesy car is not included. The vehicle is red.'),
        ])->assertRedirect();

        $statement = CoverStatement::query()->where('feature', 'windscreen')->firstOrFail();
        $this->assertSame('verified', $statement->verdict);
        $this->assertSame('pending', $statement->review_status);
        $this->assertNull(CoverStatement::query()->where('statement', 'like', '%vehicle is red%')->first());

        $this->actingAs($manager)->get(route('quotations.cover', [
            'quotation' => $quotation,
            'options' => [$first->id, $second->id],
        ]))->assertOk()->assertSee('Not verified from the available documentation.');

        $this->actingAs($manager)->post(route('documents.cover.review', $statement), [
            'review_status' => 'approved',
            'verdict' => 'verified',
            'statement' => 'Not verified from the available documentation.',
        ])->assertSessionHasErrors('statement');

        $this->actingAs($manager)->post(route('documents.cover.review', $statement), [
            'review_status' => 'approved',
            'verdict' => 'verified',
            'statement' => $statement->statement,
        ])->assertRedirect();

        $courtesy = CoverStatement::query()->where('feature', 'courtesy_car')->firstOrFail();
        $this->actingAs($manager)->post(route('documents.cover.review', $courtesy), [
            'review_status' => 'approved',
            'verdict' => 'not_included',
            'statement' => $courtesy->statement,
        ]);

        $this->actingAs($agent)->get(route('quotations.cover', [
            'quotation' => $quotation,
            'options' => [$first->id, $second->id],
        ]))->assertOk()
            ->assertSee('Windscreen cover is included.')
            ->assertSee('Courtesy car is not included.')
            ->assertSee('Eridge wording')
            ->assertDontSee('The vehicle is red');
    }

    public function test_an_automation_runs_once_can_be_previewed_and_a_scheduled_check_creates_one_task(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $brand);
        $agent = $this->staff('sales-agent', $brand);
        $quotation = $this->quotation($agent, 'taxi');
        $quotation->forceFill(['created_at' => now()->subDays(2)])->save();

        $this->actingAs($agent)->get(route('automations.index'))->assertForbidden();
        $this->actingAs($manager)->get(route('automations.index'))
            ->assertOk()
            ->assertSee('Unsold quotation follow-up after 24 hours')
            ->assertSee('Missing documents follow-up')
            ->assertSee('Manager approval overdue')
            ->assertSee('Renewal review preparation')
            ->assertSee('Lost quotation review');

        $starter = Automation::query()->where('name', 'Unsold quotation follow-up after 24 hours')->firstOrFail();
        $this->assertSame('draft', $starter->status->value);

        $this->actingAs($manager)->post(route('automations.test', $starter), [
            'quotation_id' => $quotation->id,
        ])->assertRedirect();
        $this->actingAs($manager)->get(route('automations.edit', $starter))
            ->assertOk()
            ->assertSee('Would create_task')
            ->assertSee('Nothing is created in a preview');
        $this->assertSame(0, Task::query()->where('title', 'like', '%unsold%')->count());

        $young = $this->quotation($agent, 'taxi');
        $young->forceFill(['created_at' => now()->subHours(2)])->save();
        $foreign = $quotation->replicate();
        $foreign->forceFill([
            'brand_id' => Brand::query()->where('code', 'HBR')->firstOrFail()->id,
            'reference' => 'QTE-HBR-SCAN',
            'created_at' => now()->subDays(3),
        ])->save();

        $starter->update(['status' => 'active']);
        Artisan::call('automations:scan');
        $task = Task::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame($agent->id, $task->assigned_user_id);
        $this->assertSame('succeeded', $starter->runs()->firstOrFail()->status);
        $this->assertSame(0, Task::query()->where('quotation_id', $young->id)->count());
        $this->assertSame(0, Task::query()->where('quotation_id', $foreign->id)->count());
        Artisan::call('automations:scan');
        $this->assertSame(1, Task::query()->where('quotation_id', $quotation->id)->count());

        $starter->update(['status' => 'paused']);
        $paused = $this->quotation($agent, 'taxi');
        $paused->forceFill(['created_at' => now()->subDays(3)])->save();
        Artisan::call('automations:scan');
        $this->assertSame(0, Task::query()->where('quotation_id', $paused->id)->count());

        $created = Automation::query()->create([
            'brand_id' => $brand->id,
            'name' => 'On create',
            'status' => 'active',
            'trigger_key' => 'quotation_created',
            'trigger_config' => ['hours' => 24, 'days' => 7],
            'conditions' => ['operator' => 'and', 'rules' => [
                ['field' => 'product', 'operator' => 'eq', 'value' => 'taxi'],
            ]],
            'actions' => [['type' => 'create_task', 'title' => 'Created {{reference}}']],
            'delay_minutes' => 0,
        ]);
        $another = $this->quotation($agent, 'taxi');
        $this->assertSame(1, Task::query()->where('quotation_id', $another->id)->where('title', 'like', 'Created %')->count());
        app(AutomationEngine::class)->execute($created, $another);
        $this->assertSame(1, Task::query()->where('quotation_id', $another->id)->where('title', 'like', 'Created %')->count());

        Queue::fake();
        $delayed = Automation::query()->create([
            'brand_id' => $brand->id,
            'name' => 'Delayed update',
            'status' => 'active',
            'trigger_key' => 'quotation_updated',
            'trigger_config' => ['hours' => 24, 'days' => 7],
            'conditions' => ['operator' => 'and', 'rules' => []],
            'actions' => [['type' => 'create_task', 'title' => 'Delayed {{reference}}']],
            'delay_minutes' => 30,
        ]);
        app(AutomationEngine::class)->dispatchFor('quotation_updated', $another);
        Queue::assertPushed(ExecuteAutomation::class, function (ExecuteAutomation $job) use ($delayed): bool {
            return $job->automationId === $delayed->id && $job->delay !== null;
        });
        $this->quotation($agent, 'taxi');
        Queue::assertPushed(ExecuteAutomation::class);
    }

    public function test_a_failed_automation_is_recorded_without_creating_the_task(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $quotation = $this->quotation($agent, 'taxi');
        $this->mock(TaskService::class, function ($mock): void {
            $mock->shouldReceive('create')->andThrow(new \RuntimeException('task store failed'));
        });
        $automation = Automation::query()->create([
            'brand_id' => $brand->id,
            'name' => 'Failing follow-up',
            'status' => 'active',
            'trigger_key' => 'quotation_created',
            'trigger_config' => ['hours' => 24, 'days' => 7],
            'conditions' => ['operator' => 'and', 'rules' => []],
            'actions' => [['type' => 'create_task', 'title' => 'This should fail']],
            'delay_minutes' => 0,
        ]);

        $result = app(AutomationEngine::class)->execute($automation, $quotation);

        $this->assertSame('failed', $result['status']);
        $this->assertSame('failed', $automation->runs()->firstOrFail()->status);
        $this->assertSame(0, Task::query()->where('quotation_id', $quotation->id)->count());
    }

    private function quotation(User $agent, string $product): Quotation
    {
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', $product)->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => 'joe.drein.'.uniqid().'@example.com',
        ])->assertRedirect();

        return Quotation::query()->where('created_by', $agent->id)->latest('created_at')->firstOrFail();
    }

    private function option(Quotation $quotation, string $insurer, string $scheme, string $total): InsurerQuoteOption
    {
        return $quotation->latestVersion->options()->create([
            'status' => QuoteStatus::Draft,
            'outcome' => InsurerOutcome::Quoted,
            'total' => $total,
            'excess' => '100.00',
            'compulsory_excess' => '100.00',
            'voluntary_excess' => '0.00',
            'currency' => 'GBP',
            'response_data' => ['insurer_name' => $insurer, 'scheme' => $scheme],
            'quoted_at' => now(),
        ]);
    }

    private function staff(string $role, Brand $brand): User
    {
        $user = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach(Role::query()->where('slug', $role)->firstOrFail()->id, ['brand_scope' => $brand->id]);

        return $user;
    }
}

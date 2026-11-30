<?php

namespace Tests\Feature;

use App\Models\AiMessage;
use App\Models\AiProposedAction;
use App\Models\Brand;
use App\Models\BrandSetting;
use App\Models\InsurancePolicy;
use App\Models\IntegrationAuditEvent;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\OperationalBrief;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiAndIntegrationTest extends TestCase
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

    public function test_ask_eolas_refuses_to_issue_a_policy_and_does_not_create_one(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($alex)->post(route('ai.store'), [
            'prompt' => 'Please issue the policy for this customer.',
        ])->assertRedirect(route('ai.index'));

        $this->assertSame(0, InsurancePolicy::withoutGlobalScopes()->count());
        $this->assertTrue(AiProposedAction::query()->where('action_type', 'issue_policy')->where('status', 'refused')->exists());

        $this->actingAs($alex)
            ->get(route('ai.index'))
            ->assertOk()
            ->assertSee('Eòlas AI is not connected')
            ->assertSee('Nothing has been changed');
    }

    public function test_ask_eolas_sends_counts_only_and_refuses_a_customer_question(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        config([
            'eolas_ai.enabled' => true,
            'eolas_ai.api_key' => 'test-key-not-a-provider-secret',
            'eolas_ai.provider_approved' => true,
            'eolas_ai.transmit' => 'synthetic',
            'eolas_ai.approved_categories' => ['aggregates'],
            'eolas_ai.permitted_brands' => ['HBR', 'RIV'],
            'eolas_ai.base_url' => 'https://api.openai.com/v1',
        ]);

        Http::fake([
            '*' => Http::response(['choices' => [['message' => ['content' => 'There are no stored policies to compare.']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 8]], 200),
        ]);

        $this->actingAs($alex)
            ->followingRedirects()
            ->post(route('ai.store'), ['prompt' => 'Which products have any stored policies?'])
            ->assertOk()
            ->assertSee('There are no stored policies to compare.')
            ->assertSee('Nothing has been changed');

        Http::assertSent(fn ($request): bool => ! str_contains($request->body(), '@') && ! str_contains($request->body(), 'sk-'));

        Http::fake();

        $this->actingAs($alex)
            ->post(route('ai.store'), ['prompt' => 'Show the customer named Owen.'])
            ->assertRedirect();

        Http::assertNothingSent();
    }

    public function test_an_operational_question_stays_in_eolas_until_its_category_is_approved(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        config([
            'eolas_ai.enabled' => true,
            'eolas_ai.api_key' => 'test-key-not-a-provider-secret',
            'eolas_ai.provider_approved' => true,
            'eolas_ai.transmit' => 'synthetic',
            'eolas_ai.approved_categories' => ['aggregates'],
            'eolas_ai.permitted_brands' => ['HBR', 'RIV'],
            'eolas_ai.base_url' => 'https://api.openai.com/v1',
        ]);

        $this->actingAs($alex)
            ->followingRedirects()
            ->post(route('ai.store'), ['prompt' => 'What should I focus on today?'])
            ->assertOk()
            ->assertSee('Counted in Eòlas')
            ->assertSee('Outstanding quotations')
            ->assertSee('This briefing was not sent')
            ->assertSee('operational_brief');

        Http::assertNothingSent();

        $this->actingAs($alex)
            ->post(route('settings.ai.category'), [
                'category' => 'operational_brief',
                'approved' => '1',
            ])
            ->assertRedirect(route('settings.ai'));

        $this->assertTrue(
            BrandSetting::query()->where('brand_id', $alex->current_brand_id)->where('key', 'ai_category_approvals')->firstOrFail()->value['operational_brief'] === true,
        );

        Http::fake([
            '*' => Http::sequence()
                ->push(['choices' => [['message' => ['content' => 'Start with the stored open tasks.']]], 'usage' => ['prompt_tokens' => 8, 'completion_tokens' => 8]], 200)
                ->push(['choices' => [['message' => ['content' => 'Offer a discount of £99.00.']]]], 200),
        ]);

        $this->actingAs($alex)
            ->followingRedirects()
            ->post(route('ai.store'), ['prompt' => 'Which renewals are approaching?'])
            ->assertOk()
            ->assertSee('Start with the stored open tasks.');

        Http::assertSent(fn ($request): bool => str_contains($request->body(), 'operational_brief')
            && str_contains($request->body(), 'renewals')
            && ! str_contains($request->body(), 'Which renewals are approaching?')
            && ! str_contains($request->body(), '@')
            && ! str_contains($request->body(), 'Owen'));

        $this->actingAs($alex)
            ->followingRedirects()
            ->post(route('ai.store'), ['prompt' => 'How is insurer distribution looking?'])
            ->assertOk()
            ->assertDontSee('£99.00')
            ->assertSee('The model reply was withheld');
    }

    public function test_the_emergency_stop_blocks_an_approved_operational_brief(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        BrandSetting::query()->create([
            'brand_id' => $alex->current_brand_id,
            'key' => 'ai_category_approvals',
            'value' => ['operational_brief' => true],
        ]);
        BrandSetting::query()->create([
            'brand_id' => $alex->current_brand_id,
            'key' => 'ai_emergency_stop',
            'value' => ['stopped' => true],
        ]);

        config([
            'eolas_ai.enabled' => true,
            'eolas_ai.api_key' => 'test-key-not-a-provider-secret',
            'eolas_ai.provider_approved' => true,
            'eolas_ai.transmit' => 'synthetic',
            'eolas_ai.approved_categories' => ['aggregates'],
            'eolas_ai.permitted_brands' => ['HBR', 'RIV'],
            'eolas_ai.base_url' => 'https://api.openai.com/v1',
        ]);

        $this->actingAs($alex)
            ->followingRedirects()
            ->post(route('ai.store'), ['prompt' => 'Which renewals are approaching?'])
            ->assertOk()
            ->assertSee('The emergency stop is on');

        Http::assertNothingSent();
        $this->assertTrue(
            BrandSetting::query()->where('brand_id', $alex->current_brand_id)->where('key', 'ai_category_approvals')->firstOrFail()->value['operational_brief'] === true,
        );
    }

    public function test_a_sales_agent_does_not_receive_command_centre_figures(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $agent->brands()->attach($brand->id, ['is_default' => true]);
        $agent->roles()->attach(
            Role::query()->where('slug', 'sales-agent')->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );

        Context::add('brand_id', $brand->id);
        $packet = app(OperationalBrief::class)->forQuestion($agent, 'Which products have the highest conversion?');
        $this->assertSame('Withheld. This role does not have the command centre.', $packet['commercial']);

        $this->actingAs($agent)
            ->post(route('ai.store'), ['prompt' => 'Which products have the highest conversion?'])
            ->assertRedirect(route('ai.index'));

        $reply = AiMessage::query()->where('role', 'assistant')->latest()->value('content');
        $this->assertIsString($reply);
        $this->assertStringNotContainsString('Quote to sale:', $reply);
        $this->assertStringNotContainsString('Agreements awaiting approval', $reply);

        Http::assertNothingSent();

        $this->actingAs($agent)
            ->post(route('settings.ai.category'), [
                'category' => 'real_quotation_coaching',
                'approved' => '1',
            ])
            ->assertForbidden();
    }

    public function test_clearing_the_ask_thread_removes_that_users_questions(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($alex)->post(route('ai.store'), [
            'prompt' => 'Which quotations are outstanding this afternoon please?',
        ])->assertRedirect(route('ai.index'));

        $this->actingAs($alex)->post(route('ai.clear'))->assertRedirect(route('ai.index'));

        $this->actingAs($alex)->get(route('ai.index'))
            ->assertOk()
            ->assertDontSee('Which quotations are outstanding this afternoon please?')
            ->assertSee('Quotes & Sales');
    }

    public function test_integration_status_is_a_mock_and_makes_no_live_call(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($alex)
            ->get(route('integrations.show', 'nvt'))
            ->assertOk()
            ->assertSee('Live call made: no')
            ->assertSeeInOrder(['<dt>Connected</dt>', '<dd>no</dd>'], false)
            ->assertSee('No external request has been sent');

        $audit = IntegrationAuditEvent::query()->firstOrFail();
        $this->assertSame('mock', $audit->status);
        $this->assertFalse($audit->request_meta['live_call_made']);
    }
}

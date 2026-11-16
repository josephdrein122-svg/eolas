<?php

namespace Tests\Feature;

use App\Models\AiMessage;
use App\Models\AssistantKnowledge;
use App\Models\Brand;
use App\Models\BrandAssistant;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiHubTest extends TestCase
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

    public function test_a_manager_can_enable_an_assistant_and_approve_guidance_for_one_broker(): void
    {
        Http::preventStrayRequests();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->staff('sales-manager', $riviera);
        $agent = $this->staff('sales-agent', $riviera);
        $other = $this->staff('sales-manager', $allSport);
        $compliance = $this->staff('compliance', $riviera);

        $this->actingAs($agent)->get(route('ai.hub'))
            ->assertOk()
            ->assertSee('Eòlas Assistant')
            ->assertSee('Unavailable')
            ->assertDontSee('Save assistant');

        $this->actingAs($agent)->put(route('ai.hub.update', 'eolas'), [
            'name' => 'Changed',
            'description' => 'Changed',
            'instructions' => 'Changed',
            'status' => 'published',
            'roles' => ['ai.use'],
            'sources' => ['approved_guidance'],
        ])->assertForbidden();

        $this->actingAs($manager)->get(route('ai.hub'))
            ->assertOk()
            ->assertSee('Workspace')
            ->assertSee('Management')
            ->assertSee('Renewals Assistant');

        $this->actingAs($manager)->put(route('ai.hub.update', 'eolas'), [
            'name' => 'Riviera assistant',
            'description' => 'Answers from approved Riviera guidance.',
            'instructions' => 'Use only approved Riviera guidance.',
            'status' => 'withdrawn',
            'roles' => ['ai.use'],
            'sources' => ['approved_guidance'],
        ])->assertRedirect();

        $this->assertFalse((bool) BrandAssistant::withoutGlobalScopes()->where('key', 'eolas')->value('enabled'));
        Http::assertNothingSent();

        $this->actingAs($compliance)->followingRedirects()->post(route('ai.store'), [
            'prompt' => 'How does driveway parking work?',
            'assistant' => 'eolas',
        ])->assertOk()->assertSee('not enabled');

        $this->actingAs($manager)->put(route('ai.hub.update', 'eolas'), [
            'name' => 'Riviera assistant',
            'description' => 'Answers from approved Riviera guidance.',
            'instructions' => 'Use only approved Riviera guidance.',
            'enabled' => '1',
            'status' => 'published',
            'roles' => ['ai.use'],
            'sources' => ['approved_guidance'],
        ])->assertRedirect();

        $this->actingAs($manager)->post(route('ai.hub.knowledge.store'), [
            'title' => 'Driveway procedure',
            'body' => 'A driveway is an approved daytime location description.',
            'assistant_key' => 'eolas',
            'product_code' => 'taxi',
            'source' => 'Broker operating guide',
        ])->assertRedirect();

        $knowledge = AssistantKnowledge::query()->firstOrFail();
        $this->assertSame('draft', $knowledge->status);

        $this->actingAs($compliance)->followingRedirects()->post(route('ai.store'), [
            'prompt' => 'How does driveway parking work before approval?',
            'assistant' => 'eolas',
        ])->assertOk()->assertDontSee('Driveway procedure');

        $this->actingAs($manager)->post(route('ai.hub.knowledge.approve', $knowledge))->assertRedirect();
        $this->assertSame('published', $knowledge->fresh()->status);
        $this->assertSame($manager->id, $knowledge->fresh()->approved_by);

        $this->actingAs($compliance)->followingRedirects()->post(route('ai.store'), [
            'prompt' => 'How does driveway parking work?',
            'assistant' => 'eolas',
        ])->assertOk()
            ->assertSee('Driveway procedure')
            ->assertSee('Broker operating guide');
        Http::assertNothingSent();

        $this->actingAs($other)->get(route('ai.hub'))
            ->assertOk()
            ->assertDontSee('Driveway procedure');

        $this->actingAs($manager)->post(route('ai.hub.knowledge.withdraw', $knowledge))->assertRedirect();
        $this->actingAs($compliance)->post(route('ai.store'), [
            'prompt' => 'How does driveway parking work after withdrawal?',
            'assistant' => 'eolas',
        ])->assertRedirect();
        $latest = AiMessage::query()->where('role', 'assistant')->orderByDesc('id')->firstOrFail();
        $this->assertStringNotContainsString('Driveway procedure', $latest->content);

        $this->actingAs($compliance)->followingRedirects()->post(route('ai.store'), [
            'prompt' => 'How does a renewal get handled?',
            'assistant' => 'renewals',
        ])->assertOk()->assertSee('not enabled');

        $this->actingAs($manager)->post(route('ai.hub.test', 'renewals'), [
            'prompt' => 'What should I do about a renewal?',
        ])->assertRedirect();
        $this->assertStringContainsString('not available', (string) session('status'));
    }

    public function test_published_sales_guidance_is_used_by_the_coach_and_stays_inside_the_broker(): void
    {
        Http::preventStrayRequests();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $got2 = Brand::query()->where('code', 'G2I')->firstOrFail();
        $manager = $this->staff('sales-manager', $riviera);
        $agent = $this->staff('sales-agent', $riviera);
        $allSportAgent = $this->staff('sales-agent', $allSport);
        $got2Agent = $this->staff('sales-agent', $got2);

        $this->actingAs($manager)->put(route('ai.hub.update', 'sales'), [
            'name' => 'Sales Coach',
            'description' => 'Objection handling from approved Riviera guidance.',
            'instructions' => 'Use only approved Riviera sales guidance. Do not invent a discount or a premium.',
            'enabled' => '1',
            'status' => 'published',
            'roles' => ['intelligence.view'],
            'sources' => ['quotation', 'approved_guidance'],
        ])->assertRedirect();

        $this->actingAs($manager)->post(route('ai.hub.knowledge.store'), [
            'title' => 'Taxi premium objection',
            'body' => 'When a taxi customer says the premium is too high, explain the stored total and do not offer a discount. The fictional driveway note is a description only.',
            'assistant_key' => 'sales',
            'product_code' => 'taxi',
            'source' => 'Riviera taxi sales guide',
        ])->assertRedirect();

        $knowledge = AssistantKnowledge::query()->where('title', 'Taxi premium objection')->firstOrFail();
        $question = 'The taxi premium is too high.';

        $this->actingAs($agent)->from(route('dashboard'))->followingRedirects()->post(route('sales-coach.store'), [
            'objection' => $question,
        ])->assertOk()->assertDontSee('Taxi premium objection');

        $this->actingAs($manager)->post(route('ai.hub.knowledge.approve', $knowledge))->assertRedirect();
        $this->assertSame(2, $knowledge->fresh()->version);

        $this->actingAs($agent)->from(route('dashboard'))->followingRedirects()->post(route('sales-coach.store'), [
            'objection' => $question,
        ])->assertOk()
            ->assertSee('Taxi premium objection')
            ->assertSee('explain the stored total and do not offer a discount')
            ->assertSee('Source: Riviera taxi sales guide. Version 2.')
            ->assertSee('Approved guidance used');

        $this->actingAs($allSportAgent)->from(route('dashboard'))->followingRedirects()->post(route('sales-coach.store'), [
            'objection' => $question,
        ])->assertOk()->assertDontSee('Taxi premium objection')->assertDontSee('Riviera taxi sales guide');

        $this->actingAs($got2Agent)->from(route('dashboard'))->followingRedirects()->post(route('sales-coach.store'), [
            'objection' => $question,
        ])->assertOk()->assertDontSee('Taxi premium objection')->assertDontSee('Riviera taxi sales guide');

        $this->actingAs($manager)->post(route('ai.hub.knowledge.withdraw', $knowledge))->assertRedirect();

        $this->actingAs($agent)->from(route('dashboard'))->followingRedirects()->post(route('sales-coach.store'), [
            'objection' => $question,
        ])->assertOk()->assertDontSee('Taxi premium objection')->assertDontSee('Riviera taxi sales guide');

        Http::assertNothingSent();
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

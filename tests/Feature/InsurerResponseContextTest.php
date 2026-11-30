<?php

namespace Tests\Feature;

use App\Enums\UnderwriterSubmissionStatus;
use App\Models\AssistantKnowledge;
use App\Models\Brand;
use App\Models\InsurerResponseExtraction;
use App\Models\MailboxMessage;
use App\Models\MicrosoftMailboxConnection;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterResponse;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Underwriting\InsurerResponseExtractor;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InsurerResponseContextTest extends TestCase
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
        Http::preventStrayRequests();
    }

    public function test_agreed_accepts_the_proposed_premium_without_writing_a_quotation(): void
    {
        [$manager, $message] = $this->message(
            "Agreed.\nFrom: Broker\nSent: Monday\nWould you be happy with £640 inc IPT and a £250 excess?",
            [
                'response_type' => 'quoted',
                'firmness' => 'firm',
                'basis' => 'accepted_proposal',
                'figure_source' => 'Would you be happy with £640 inc IPT and a £250 excess?',
                'acceptance_source' => 'Agreed.',
                'options' => [[
                    'insurer_premium' => '640.00',
                    'ipt_amount' => '40.00',
                    'compulsory_excess' => '250.00',
                    'cover_type' => 'comprehensive',
                ]],
            ],
        );

        $extraction = app(InsurerResponseExtractor::class)->prepare($message, $manager)['extraction'];

        $this->assertSame('quoted', $extraction->response_type);
        $this->assertSame('accepted_proposal', $extraction->basis);
        $this->assertFalse($extraction->historical);
        $this->assertSame('firm', $extraction->firmness);
        $this->assertSame('640.00', $extraction->options[0]['insurer_premium']);
        $this->assertSame('included', $extraction->options[0]['ipt_treatment']);
        $this->assertNull($extraction->options[0]['ipt_amount']);
        $this->assertSame('250.00', $extraction->options[0]['total_excess']);
        $this->assertNull($extraction->options[0]['compulsory_excess']);
        $this->assertNull($extraction->options[0]['cover_type']);
        $this->assertSame(0, UnderwriterResponse::query()->count());
    }

    public function test_an_explicit_premium_in_the_latest_reply_is_kept(): void
    {
        [$manager, $message] = $this->message(
            'We can offer comprehensive cover for £500 including IPT, with a £350 total excess.',
            [
                'response_type' => 'quoted',
                'firmness' => 'firm',
                'basis' => 'explicit_premium',
                'figure_source' => 'We can offer comprehensive cover for £500 including IPT, with a £350 total excess.',
                'acceptance_source' => 'We can offer comprehensive cover for £500 including IPT, with a £350 total excess.',
                'options' => [[
                    'insurer_premium' => '500.00',
                    'total_excess' => '350.00',
                    'compulsory_excess' => '350.00',
                    'voluntary_excess' => '350.00',
                    'cover_type' => 'comprehensive',
                ]],
            ],
        );

        $extraction = app(InsurerResponseExtractor::class)->prepare($message, $manager)['extraction'];

        $this->assertSame('explicit_premium', $extraction->basis);
        $this->assertSame('firm', $extraction->firmness);
        $this->assertFalse($extraction->historical);
        $this->assertSame('500.00', $extraction->options[0]['insurer_premium']);
        $this->assertSame('350.00', $extraction->options[0]['total_excess']);
        $this->assertNull($extraction->options[0]['compulsory_excess']);
        $this->assertNull($extraction->options[0]['voluntary_excess']);
        $this->assertSame('comprehensive', $extraction->options[0]['cover_type']);
        $this->assertSame('included', $extraction->options[0]['ipt_treatment']);
        $this->assertNull($extraction->options[0]['ipt_amount']);
        $this->assertSame(0, UnderwriterResponse::query()->count());
    }

    public function test_a_counteroffer_keeps_the_premium_in_the_latest_reply(): void
    {
        [$manager, $message] = $this->message(
            "We can do this for £510.\nFrom: Broker\nSent: Monday\nWould you be happy with £500?",
            [
                'response_type' => 'quoted',
                'firmness' => 'firm',
                'basis' => 'explicit_premium',
                'figure_source' => 'We can do this for £510.',
                'acceptance_source' => 'We can do this for £510.',
                'options' => [[
                    'insurer_premium' => '510.00',
                    'cover_type' => 'comprehensive',
                ]],
            ],
        );

        $extraction = app(InsurerResponseExtractor::class)->prepare($message, $manager)['extraction'];

        $this->assertSame('510.00', $extraction->options[0]['insurer_premium']);
        $this->assertStringNotContainsString('500.00', (string) json_encode($extraction->options));
        $this->assertSame(0, UnderwriterResponse::query()->count());
    }

    public function test_an_earlier_premium_is_not_kept_when_the_latest_reply_changes_it(): void
    {
        [$manager, $message] = $this->message(
            "We can do this for £510.\nFrom: Broker\nSent: Monday\nWould you be happy with £500?",
            [
                'response_type' => 'quoted',
                'firmness' => 'firm',
                'basis' => 'accepted_proposal',
                'figure_source' => 'Would you be happy with £500?',
                'acceptance_source' => 'We can do this for £510.',
                'options' => [[
                    'insurer_premium' => '500.00',
                ]],
            ],
        );

        $extraction = app(InsurerResponseExtractor::class)->prepare($message, $manager)['extraction'];

        $this->assertNull($extraction->response_type);
        $this->assertStringNotContainsString('500.00', (string) json_encode($extraction->options));
        $this->assertContains('The latest reply changes the premium, so the earlier figure was not kept.', $extraction->warnings);
    }

    public function test_several_proposed_prices_are_not_chosen_automatically(): void
    {
        [$manager, $message] = $this->message(
            "Yep, go for it.\nFrom: Broker\nSent: Monday\nWould you be happy with £1889 or £2000?",
            [
                'response_type' => 'quoted',
                'firmness' => 'firm',
                'basis' => 'accepted_proposal',
                'figure_source' => 'Would you be happy with £1889 or £2000?',
                'acceptance_source' => 'Yep, go for it.',
                'options' => [[
                    'insurer_premium' => '1889.00',
                ]],
            ],
        );

        $extraction = app(InsurerResponseExtractor::class)->prepare($message, $manager)['extraction'];

        $this->assertNull($extraction->response_type);
        $this->assertStringNotContainsString('1889', (string) json_encode($extraction->options));
        $this->assertContains('More than one earlier premium is printed. The accepted proposal was not identified.', $extraction->warnings);
        $this->assertSame(0, UnderwriterResponse::query()->count());
    }

    public function test_a_conditional_reply_is_not_a_firm_quotation(): void
    {
        [$manager, $message] = $this->message(
            'Should be fine, subject to approval. The premium is £500.',
            [
                'response_type' => 'quoted',
                'firmness' => 'firm',
                'basis' => 'explicit_premium',
                'figure_source' => 'The premium is £500.',
                'acceptance_source' => 'Should be fine, subject to approval.',
                'options' => [[
                    'insurer_premium' => '500.00',
                    'cover_type' => 'comprehensive',
                ]],
            ],
        );

        $extraction = app(InsurerResponseExtractor::class)->prepare($message, $manager)['extraction'];

        $this->assertSame('conditional', $extraction->firmness);
        $this->assertSame(0, UnderwriterResponse::query()->count());
    }

    public function test_a_decline_and_an_information_request_do_not_save_a_premium(): void
    {
        [$manager, $declined] = $this->message('Not at that price.', [
            'response_type' => 'declined',
            'firmness' => 'firm',
            'options' => [[
                'insurer_premium' => '500.00',
            ]],
        ]);

        $decline = app(InsurerResponseExtractor::class)->prepare($declined, $manager)['extraction'];

        $this->assertSame('declined', $decline->response_type);
        $this->assertNull($decline->options[0]['insurer_premium'] ?? null);
        [$manager, $information] = $this->message('Can you provide more information about the licence?', [
            'response_type' => 'information_requested',
            'options' => [[
                'insurer_premium' => '500.00',
            ]],
        ], 'graph-information');

        $request = app(InsurerResponseExtractor::class)->prepare($information, $manager)['extraction'];

        $this->assertSame('information_requested', $request->response_type);
        $this->assertSame(0, UnderwriterResponse::query()->count());
    }

    public function test_an_unrelated_historical_rate_is_not_used(): void
    {
        [$manager, $message] = $this->message(
            "Yep, go for it.\nFrom: Broker\nSent: Thursday, 16 November 2017 17:32\nThe Aviva direct rate is £1406.\nWould you be happy with £1889 inc IPT with a £1,000 excess?",
            [
                'response_type' => 'quoted',
                'firmness' => 'firm',
                'basis' => 'accepted_proposal',
                'figure_source' => 'The Aviva direct rate is £1406.',
                'acceptance_source' => 'Yep, go for it.',
                'options' => [[
                    'insurer_premium' => '1406.00',
                ]],
            ],
        );

        $extraction = app(InsurerResponseExtractor::class)->prepare($message, $manager)['extraction'];

        $this->assertStringNotContainsString('1406', (string) json_encode($extraction->options));
        $this->assertContains('An unrelated historical rate was not used as this insurer\'s quotation.', $extraction->warnings);
        $this->assertSame(0, UnderwriterResponse::query()->count());
    }

    public function test_a_historical_reading_cannot_be_saved_without_a_current_check(): void
    {
        [$brand, $manager, $message] = $this->message(
            "Morning Joe, yep, go for it.\nFrom: Broker\nSent: Thursday, 16 November 2017 17:32\nWould you be happy with £1889 inc IPT with a £1,000 excess?",
            [
                'response_type' => 'quoted',
                'firmness' => 'firm',
                'basis' => 'accepted_proposal',
                'figure_source' => 'Would you be happy with £1889 inc IPT with a £1,000 excess?',
                'acceptance_source' => 'yep, go for it',
                'options' => [[
                    'insurer_premium' => '1889.00',
                    'total_excess' => '1000.00',
                    'cover_type' => 'comprehensive',
                ]],
            ],
            'graph-historical',
            true,
        );
        $extraction = app(InsurerResponseExtractor::class)->prepare($message, $manager)['extraction'];

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.approve', $message), [
                'decision' => 'quoted',
                'firmness' => 'firm',
                'terms_checked' => '1',
                'options' => $extraction->options,
            ])
            ->assertSessionHasErrors('verification_evidence');
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.manual', $message), [
                'status' => 'quoted',
                'premium' => '1889.00',
                'total_excess' => '1000.00',
                'cover_type' => 'comprehensive',
                'terms_checked' => '1',
            ])
            ->assertSessionHasErrors('verification_evidence');

        $this->assertSame(0, UnderwriterResponse::query()->count());
    }

    public function test_reading_again_replaces_a_pending_extraction(): void
    {
        [$manager, $message] = $this->message('We can offer £500, revised to £640.', [
            'response_type' => 'quoted',
            'firmness' => 'firm',
            'basis' => 'explicit_premium',
            'figure_source' => 'We can offer £500, revised to £640.',
            'acceptance_source' => 'We can offer £500, revised to £640.',
            'options' => [[
                'insurer_premium' => '500.00',
            ]],
        ]);
        app(InsurerResponseExtractor::class)->prepare($message, $manager);
        $this->fakeModel([
            'response_type' => 'quoted',
            'firmness' => 'firm',
            'basis' => 'explicit_premium',
            'figure_source' => 'revised to £640.',
            'acceptance_source' => 'revised to £640.',
            'options' => [[
                'insurer_premium' => '640.00',
            ]],
        ]);

        $again = app(InsurerResponseExtractor::class)->reread($message, $manager)['extraction'];

        $this->assertSame(1, InsurerResponseExtraction::query()->count());
        $this->assertSame('640.00', $again->options[0]['insurer_premium']);
        $this->assertSame(0, UnderwriterResponse::query()->count());
    }

    public function test_an_approved_reply_example_is_sent_with_the_reading_and_personal_data_is_refused(): void
    {
        [$brand, $manager] = $this->scene();

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('ai.hub.replies.store'), [
                'title' => 'Agreed premium',
                'body' => 'Reply to joe@example.com and use QTE-ASI-000046.',
            ])
            ->assertSessionHasErrors('body');
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('ai.hub.replies.store'), [
                'title' => 'Agreed premium',
                'body' => 'When the latest reply agrees, keep the premium and excess from that earlier proposal.',
            ])
            ->assertRedirect();
        $example = AssistantKnowledge::query()->where('assistant_key', 'insurer_response')->firstOrFail();
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('ai.hub.knowledge.approve', $example))
            ->assertRedirect();
        [$manager, $message] = $this->message('We can offer £500.', [
            'response_type' => 'quoted',
            'firmness' => 'firm',
            'basis' => 'explicit_premium',
            'figure_source' => 'We can offer £500.',
            'acceptance_source' => 'We can offer £500.',
            'options' => [[
                'insurer_premium' => '500.00',
            ]],
        ], 'graph-guidance');

        app(InsurerResponseExtractor::class)->prepare($message, $manager);

        Http::assertSent(function ($request): bool {
            $system = $request->data()['messages'][0]['content'] ?? '';
            $user = $request->data()['messages'][1]['content'] ?? '';

            return str_contains($system, 'When the latest reply agrees, keep the premium and excess from that earlier proposal.')
                && str_contains($user, 'Latest reply:');
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: User, 1: MailboxMessage}|array{0: Brand, 1: User, 2: MailboxMessage}
     */
    private function message(string $body, array $payload, string $graphId = 'graph-context', bool $withBrand = false): array
    {
        [$brand, $manager, $quotation, $submission] = $this->scene();
        $this->approveAi();
        $this->fakeModel($payload);
        $message = MailboxMessage::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'microsoft_mailbox_connection_id' => MicrosoftMailboxConnection::withoutGlobalScopes()->where('brand_id', $brand->id)->firstOrFail()->id,
            'graph_message_id' => $graphId,
            'from_address' => 'david.gay@sbgl.co.uk',
            'subject' => 'RE: Private Car Quotation Request - SMB — '.$quotation->reference,
            'body_text' => $body,
            'received_at' => now(),
            'match_status' => 'linked',
            'sender_verified' => true,
            'quotation_id' => $quotation->id,
            'underwriter_submission_id' => $submission->id,
        ]);

        return $withBrand ? [$brand, $manager, $message] : [$manager, $message];
    }

    /**
     * @return array{Brand, User, Quotation, UnderwriterSubmission}
     */
    private function scene(): array
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = User::factory()->create([
            'name' => 'Alex Morgan',
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $manager->brands()->attach($brand->id, ['is_default' => true]);
        $manager->roles()->attach(Role::query()->where('slug', 'super-administrator')->firstOrFail()->id, ['brand_scope' => $brand->id]);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => 'joe.context.'.uniqid().'@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->latest('created_at')->firstOrFail();
        $organisation = UnderwriterOrganisation::query()->create([
            'brand_id' => $brand->id,
            'name' => 'Somerset Bridge',
            'kind' => 'insurer',
            'information_source' => 'test',
            'status' => 'active',
        ]);
        $submission = UnderwriterSubmission::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'underwriter_organisation_id' => $organisation->id,
            'assigned_user_id' => $manager->id,
            'created_by' => $manager->id,
            'recipient_email' => 'david.gay@sbgl.co.uk',
            'status' => UnderwriterSubmissionStatus::AwaitingResponse,
            'subject' => 'Private Car Quotation Request',
            'body' => 'Draft',
            'presentation' => [],
            'missing' => [],
        ]);
        MicrosoftMailboxConnection::withoutGlobalScopes()->firstOrCreate([
            'brand_id' => $brand->id,
            'mailbox' => 'joe.drein@allsportinsurance.co.uk',
        ], [
            'tenant_id' => 'contoso-tenant',
            'microsoft_user_id' => 'mailbox-context',
            'access_token' => 'stored-access',
            'refresh_token' => 'stored-refresh',
            'access_token_expires_at' => now()->addHour(),
            'status' => 'connected',
            'connected_by' => $manager->id,
        ]);
        Context::add('brand_id', $brand->id);

        return [$brand, $manager, $quotation, $submission];
    }

    private function approveAi(): void
    {
        config([
            'eolas_ai.enabled' => true,
            'eolas_ai.provider_approved' => true,
            'eolas_ai.api_key' => 'test-key',
            'eolas_ai.base_url' => 'https://api.openai.com/v1',
            'eolas_ai.transmit' => 'aggregates',
            'eolas_ai.approved_categories' => ['insurer_response_extraction'],
            'eolas_ai.permitted_brands' => ['HBR'],
            'eolas_ai.emergency_stop' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fakeModel(array $payload): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => json_encode($payload)]]],
                'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 20],
            ]),
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\InsurerExtractionStatus;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Brand;
use App\Models\Document;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerResponseExtraction;
use App\Models\MailboxAttachment;
use App\Models\MailboxMessage;
use App\Models\MicrosoftMailboxConnection;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Ai\AiTransmissionPolicy;
use App\Services\Microsoft\MailboxReplyFiler;
use App\Services\Microsoft\Microsoft365MailboxService;
use App\Services\Underwriting\InsurerResponseExtractor;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InsurerResponseExtractionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-18 11:20:00');
        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
            InsuranceCatalogueSeeder::class,
        ]);
        Http::preventStrayRequests();
    }

    public function test_a_firm_offer_is_saved_for_review_without_changing_the_quotation(): void
    {
        [$brand, $manager, $quotation, $submission] = $this->quote();
        $body = "Please see the attached quotation for comprehensive cover.\nJoe Drein joe.drein@bespokehub.co.uk";
        $attachment = "Insurer premium: £600.00\nIPT of £64.80 is included.\nInsurer fee £25.00\nAnnual total £689.80\nCompulsory excess £250.00\nVoluntary excess £100.00\nTotal excess £350.00\nInsurer reference SMB-4481\nValid until 18 December 2026\nProtected no claims bonus applies.\nExcludes business use.";
        $message = $this->message($brand, $quotation, $submission, 'linked', $body);
        $this->attachText($message, $attachment);
        $this->approveAi();
        $this->fakeModel([
            'response_type' => 'quoted',
            'firmness' => 'firm',
            'options' => [[
                'label' => 'Comprehensive',
                'insurer_premium' => '600.00',
                'ipt_treatment' => 'included',
                'ipt_amount' => '64.80',
                'ipt_basis' => 'stated',
                'insurer_fee' => '25.00',
                'annual_total' => '689.80',
                'compulsory_excess' => '250.00',
                'voluntary_excess' => '100.00',
                'total_excess' => '350.00',
                'cover_type' => 'comprehensive',
                'insurer_reference' => 'SMB-4481',
                'conditions' => 'Protected no claims bonus applies.',
                'exclusions' => 'Excludes business use.',
                'valid_until' => '2026-12-18',
                'requirements' => null,
            ]],
        ]);

        $result = app(InsurerResponseExtractor::class)->prepare($message, $manager);

        $extraction = $result['extraction'];
        $this->assertInstanceOf(InsurerResponseExtraction::class, $extraction);
        $this->assertSame(InsurerExtractionStatus::PendingReview, $extraction->status);
        $this->assertSame('quoted', $extraction->response_type);
        $this->assertSame('firm', $extraction->firmness);
        $this->assertFalse($extraction->unverified_sender);
        $this->assertSame('600.00', $extraction->options[0]['insurer_premium']);
        $this->assertSame('included', $extraction->options[0]['ipt_treatment']);
        $this->assertSame('64.80', $extraction->options[0]['ipt_amount']);
        $this->assertSame('stated', $extraction->options[0]['ipt_basis']);
        $this->assertSame('SMB-4481', $extraction->options[0]['insurer_reference']);
        $this->assertSame('2026-12-18', $extraction->options[0]['valid_until']);
        $this->assertSame(UnderwriterSubmissionStatus::Draft, $submission->fresh()->status);
        $this->assertSame(0, DB::table('underwriter_responses')->count());
        $this->assertSame(0, $quotation->fresh()->latestVersion->options()->count());
        $this->assertStringNotContainsString('joe.drein@bespokehub.co.uk', (string) Http::recorded()[0][0]->body());
        $this->assertStringContainsString('[email]', (string) Http::recorded()[0][0]->body());
        $this->assertStringContainsString('[quotation]', (string) Http::recorded()[0][0]->body());
    }

    public function test_decline_referral_indication_and_separate_prices_are_preserved(): void
    {
        [$brand, $manager, $quotation, $submission] = $this->quote();
        $this->approveAi();
        Context::add('brand_id', $brand->id);

        $this->fakeModel(['response_type' => 'declined', 'firmness' => 'firm', 'options' => [[
            'insurer_premium' => '500.00',
        ]]]);
        $declined = app(InsurerResponseExtractor::class)->prepare(
            $this->message($brand, $quotation, $submission, 'linked', 'We are unable to quote for this risk.'),
            $manager,
        );
        $this->assertSame('declined', $declined['extraction']?->response_type);
        $this->assertSame([], $declined['extraction']?->options);

        $this->fakeModel(['response_type' => 'referred', 'firmness' => 'firm', 'options' => [[
            'insurer_premium' => '700.00',
        ]]]);
        $referred = app(InsurerResponseExtractor::class)->prepare(
            $this->message($brand, $quotation, $submission, 'linked', 'This risk is referred, subject to underwriting. A premium of £700.00 would apply if accepted.'),
            $manager,
        );
        $this->assertSame('referred', $referred['extraction']?->response_type);
        $this->assertSame('conditional', $referred['extraction']?->firmness);
        $this->assertSame('700.00', $referred['extraction']?->options[0]['insurer_premium']);
        $this->assertContains('The reply is conditional, so it was not kept as a firm offer.', $referred['extraction']?->warnings);

        $this->fakeModel(['response_type' => 'quoted', 'firmness' => 'firm', 'options' => [[
            'insurer_premium' => '450.00',
        ]]]);
        $indication = app(InsurerResponseExtractor::class)->prepare(
            $this->message($brand, $quotation, $submission, 'linked', 'This is an indication only. Premium £450.00.'),
            $manager,
        );
        $this->assertSame('indicative', $indication['extraction']?->firmness);
        $this->assertSame('450.00', $indication['extraction']?->options[0]['insurer_premium']);

        $this->fakeModel(['response_type' => 'quoted', 'firmness' => 'firm', 'options' => [
            ['label' => 'Comprehensive', 'insurer_premium' => '500.00'],
            ['label' => 'Third party', 'insurer_premium' => '800.00'],
        ]]);
        $choices = app(InsurerResponseExtractor::class)->prepare(
            $this->message($brand, $quotation, $submission, 'linked', "Comprehensive premium £500.00\nThird party premium £800.00"),
            $manager,
        );
        $this->assertSame('500.00', $choices['extraction']?->options[0]['insurer_premium']);
        $this->assertSame('800.00', $choices['extraction']?->options[1]['insurer_premium']);
        $this->assertSame(0, DB::table('underwriter_responses')->count());
    }

    public function test_missing_and_invented_values_are_not_stored(): void
    {
        [$brand, $manager, $quotation, $submission] = $this->quote();
        $this->approveAi();
        Context::add('brand_id', $brand->id);
        $this->fakeModel(['response_type' => 'quoted', 'firmness' => 'firm', 'options' => [[
            'insurer_premium' => '9999.00',
            'compulsory_excess' => '250.00',
            'ipt_amount' => '150.00',
            'ipt_basis' => 'calculated',
        ]]]);

        $result = app(InsurerResponseExtractor::class)->prepare(
            $this->message($brand, $quotation, $submission, 'linked', 'Premium £600.00 plus IPT at 12%.'),
            $manager,
        );

        $this->assertSame([], $result['extraction']?->options);
        $this->assertContains('An insurer premium was not kept because it is not printed in the email.', $result['extraction']?->warnings);
        $this->assertContains('No stated premium was found, so this was not saved as a quotation.', $result['extraction']?->warnings);
        $this->assertContains('A compulsory excess was not kept because it is not printed in the email.', $result['extraction']?->warnings);

        $this->fakeModel(['response_type' => 'quoted', 'firmness' => 'firm', 'options' => [[
            'insurer_premium' => '1000.00',
            'ipt_treatment' => 'excluded',
            'ipt_basis' => 'calculated',
        ]]]);
        $calculated = app(InsurerResponseExtractor::class)->prepare(
            $this->message($brand, $quotation, $submission, 'linked', 'Insurer premium £1,000.00 plus IPT at 12%.'),
            $manager,
        );
        $this->assertSame('1000.00', $calculated['extraction']?->options[0]['insurer_premium']);
        $this->assertSame('120.00', $calculated['extraction']?->options[0]['ipt_amount']);
        $this->assertSame('calculated', $calculated['extraction']?->options[0]['ipt_basis']);
        $this->assertSame(0, DB::table('underwriter_responses')->count());
    }

    public function test_an_unverified_sender_can_be_read_without_confirming_terms(): void
    {
        [$brand, $manager, $quotation, $submission] = $this->quote();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $viewer = $this->viewer($brand);
        $message = $this->message($brand, $quotation, $submission, 'manual', 'We are pleased to offer comprehensive cover. Premium £600.00.');
        $this->approveAi();
        $this->fakeModel(['response_type' => 'quoted', 'firmness' => 'firm', 'options' => [[
            'insurer_premium' => '600.00',
            'cover_type' => 'comprehensive',
        ]]]);

        $this->actingAs($viewer)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.extract', $message))
            ->assertForbidden();
        $this->actingAs($manager)->withSession(['brand_id' => $riviera->id])
            ->post(route('integrations.microsoft.extract', $message))
            ->assertNotFound();

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.extract', $message))
            ->assertRedirect(route('integrations.microsoft.message', $message));

        $extraction = InsurerResponseExtraction::query()->firstOrFail();
        $this->assertTrue($extraction->unverified_sender);
        $this->assertSame(InsurerExtractionStatus::PendingReview, $extraction->status);
        $this->assertSame('600.00', $extraction->options[0]['insurer_premium']);
        $this->assertSame(UnderwriterSubmissionStatus::Draft, $submission->fresh()->status);
        $this->assertSame(0, DB::table('underwriter_responses')->count());

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('Sender not recognised — check the original email before accepting.')
            ->assertSee('Pending review')
            ->assertSee('600.00');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.extraction', $message), [
                'response_type' => 'quoted',
                'firmness' => 'firm',
                'options' => [[
                    'insurer_premium' => '610.00',
                    'cover_type' => 'comprehensive',
                ]],
            ])->assertRedirect();

        $this->assertSame('610.00', $extraction->fresh()->options[0]['insurer_premium']);
        $this->assertSame(InsurerExtractionStatus::PendingReview, $extraction->fresh()->status);
        $this->assertSame(0, DB::table('underwriter_responses')->count());
        $this->assertSame(1, InsurerResponseExtraction::query()->count());
    }

    public function test_extraction_requires_an_approved_provider(): void
    {
        [$brand, $manager, $quotation, $submission] = $this->quote();
        $message = $this->message($brand, $quotation, $submission, 'linked', 'Premium £600.00.');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->get(route('integrations.microsoft.message', $message))
            ->assertOk()
            ->assertSee('Insurer response extraction is not set up')
            ->assertSee('Settings → AI');

        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])
            ->post(route('integrations.microsoft.extract', $message))
            ->assertRedirect()
            ->assertSessionHas('status', app(AiTransmissionPolicy::class)->extractionRequirement());

        $this->assertSame(0, InsurerResponseExtraction::query()->count());
        $this->assertSame(0, DB::table('underwriter_responses')->count());
    }

    public function test_a_verified_reply_is_read_once_when_it_is_filed(): void
    {
        [$brand, $manager, $quotation, $submission] = $this->quote();
        $entry = InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => 'Somerset Bridge',
            'insurer_label' => 'Somerset Bridge',
            'email_code' => 'SMB',
            'contact_emails' => 'david.gay@sbgl.co.uk',
            'source_key' => 'hbr:private_car:smb-extract',
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
        $connection = MicrosoftMailboxConnection::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'mailbox' => 'joe.drein@allsportinsurance.co.uk',
            'tenant_id' => 'contoso-tenant',
            'microsoft_user_id' => 'mailbox-user',
            'access_token' => 'stored-access',
            'refresh_token' => 'stored-refresh',
            'access_token_expires_at' => now()->addHour(),
            'status' => 'connected',
            'connected_by' => $manager->id,
        ]);
        $message = MailboxMessage::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'microsoft_mailbox_connection_id' => $connection->id,
            'graph_message_id' => 'graph-offer',
            'from_address' => 'david.gay@sbgl.co.uk',
            'subject' => 'RE: Private Car Quotation Request - SMB — '.$quotation->reference,
            'body_text' => 'We are pleased to offer comprehensive cover. Premium £600.00.',
            'received_at' => now(),
            'match_status' => 'suggested',
            'match_basis' => 'subject_and_sender',
            'sender_verified' => true,
            'suggested_quotation_id' => $quotation->id,
            'suggested_insurer_matrix_entry_id' => $entry->id,
        ]);
        $this->approveAi();
        $this->fakeModel(['response_type' => 'quoted', 'firmness' => 'firm', 'options' => [[
            'insurer_premium' => '600.00',
            'cover_type' => 'comprehensive',
        ]]]);

        app(MailboxReplyFiler::class)->fileAutomatic($connection, $message, app(Microsoft365MailboxService::class));
        app(MailboxReplyFiler::class)->fileAutomatic($connection->fresh(), $message->fresh(), app(Microsoft365MailboxService::class));

        $this->assertSame(1, InsurerResponseExtraction::query()->count());
        $this->assertSame('pending_review', InsurerResponseExtraction::query()->firstOrFail()->status->value);
        $this->assertSame('600.00', InsurerResponseExtraction::query()->firstOrFail()->options[0]['insurer_premium']);
        $this->assertSame(UnderwriterSubmissionStatus::ResponseReceived, $submission->fresh()->status);
        $this->assertSame(0, DB::table('underwriter_responses')->count());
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

    private function message(Brand $brand, Quotation $quotation, UnderwriterSubmission $submission, string $status, string $body): MailboxMessage
    {
        $connection = MicrosoftMailboxConnection::withoutGlobalScopes()->where('brand_id', $brand->id)->first();

        if (! $connection instanceof MicrosoftMailboxConnection) {
            $connection = MicrosoftMailboxConnection::withoutGlobalScopes()->create([
                'brand_id' => $brand->id,
                'mailbox' => 'joe.drein@allsportinsurance.co.uk',
                'tenant_id' => 'contoso-tenant',
                'microsoft_user_id' => 'mailbox-user',
                'access_token' => 'stored-access',
                'refresh_token' => 'stored-refresh',
                'access_token_expires_at' => now()->addHour(),
                'status' => 'connected',
                'connected_by' => $quotation->created_by,
            ]);
        }

        return MailboxMessage::withoutGlobalScopes()->create([
            'brand_id' => $brand->id,
            'microsoft_mailbox_connection_id' => $connection->id,
            'graph_message_id' => 'graph-'.md5($body.$status.uniqid('', true)),
            'from_address' => 'joe.drein@bespokehub.co.uk',
            'subject' => 'RE: Private Car Quotation Request - SMB — '.$quotation->reference,
            'body_text' => $body,
            'received_at' => now(),
            'match_status' => $status,
            'quotation_id' => $quotation->id,
            'underwriter_submission_id' => $submission->id,
        ]);
    }

    private function attachText(MailboxMessage $message, string $text): void
    {
        $path = 'documents/'.$message->brand_id.'/mailbox/'.$message->id.'/terms.txt';
        Storage::disk('local')->put($path, $text);
        $document = Document::query()->create([
            'brand_id' => $message->brand_id,
            'quotation_id' => $message->quotation_id,
            'name' => 'terms.txt',
            'disk' => 'local',
            'path' => $path,
            'mime' => 'text/plain',
            'size' => strlen($text),
        ]);
        MailboxAttachment::query()->create([
            'mailbox_message_id' => $message->id,
            'graph_attachment_id' => 'att-terms',
            'name' => 'terms.txt',
            'content_type' => 'text/plain',
            'size' => strlen($text),
            'is_inline' => false,
            'document_id' => $document->id,
        ]);
    }

    /**
     * @return array{Brand, User, Quotation, UnderwriterSubmission}
     */
    private function quote(): array
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->manager($brand);
        $this->actingAs($manager)->withSession(['brand_id' => $brand->id])->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => 'joe.extract@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'joe.extract@example.com'))->firstOrFail();
        $quotation->forceFill(['reference' => 'QTE-ASI-000046'])->save();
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
            'status' => UnderwriterSubmissionStatus::Draft,
            'subject' => 'Private Car Quotation Request',
            'body' => 'Draft',
            'presentation' => [],
            'missing' => [],
        ]);
        Context::add('brand_id', $brand->id);

        return [$brand, $manager, $quotation, $submission];
    }

    private function manager(Brand $brand): User
    {
        $role = Role::query()->where('slug', 'super-administrator')->firstOrFail();
        $user = User::factory()->create([
            'name' => 'Alex Morgan',
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach($role->id, ['brand_scope' => $brand->id]);

        return $user;
    }

    private function viewer(Brand $brand): User
    {
        $role = Role::query()->create([
            'name' => 'Integration viewer',
            'slug' => 'integration-viewer',
            'is_system' => false,
        ]);
        $role->permissions()->attach(Permission::query()->where('slug', 'integrations.view')->firstOrFail());
        $user = User::factory()->create([
            'name' => 'View Only',
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach($role->id, ['brand_scope' => $brand->id]);

        return $user;
    }
}

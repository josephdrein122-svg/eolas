<?php

namespace Tests\Feature;

use App\Enums\ESignPackStatus;
use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Enums\RecordStatus;
use App\Enums\UnderwriterSubmissionStatus;
use App\Models\Brand;
use App\Models\Document;
use App\Models\ESignPack;
use App\Models\Insurer;
use App\Models\InsurerQuoteConfirmation;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\MailboxMessage;
use App\Models\MicrosoftMailboxConnection;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Task;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterResponse;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Underwriting\ESignPackBuilder;
use App\Services\Underwriting\ESignSigning;
use App\Services\Underwriting\ESignStaffAlerts;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomerQuotationAcceptanceTest extends TestCase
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
        Mail::fake();
        $this->travelTo('2026-11-18 12:00:00');
    }

    public function test_a_selected_direct_quotation_can_be_offered_before_insurer_confirmation(): void
    {
        [$agent, $quotation] = $this->quotation('Alex', 'Sport', 'alex.acceptance@example.com');
        $status = $quotation->status;
        $this->direct($quotation, 'ERS', '600.00', '250.00', 'abcERS123');

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Send Quotation for Acceptance')
            ->assertSee('Insurer</span><strong>ERS</strong>', false)
            ->assertSee('Selected annual premium</span><strong>£600.00</strong>', false)
            ->assertSee('Quoted premium offered to the customer</span><strong>Not recorded</strong>', false)
            ->assertSee('Excess</span><strong>£250.00</strong>', false)
            ->assertSee('Insurer quotation reference</span><strong>abcERS123</strong>', false)
            ->assertSee('Proposed cover start date</span><strong>Not recorded</strong>', false)
            ->assertSee('Premium offered to the customer')
            ->assertSee('The quotation acceptance declaration has not been approved.')
            ->assertSee('A genuine IPID is not on the prepared pack.')
            ->assertDontSee('Live identity verification is not configured.')
            ->assertSee('Live customer delivery is not configured.')
            ->assertDontSee('The insurer quotation has not been confirmed.')
            ->assertDontSee('Insurer</span><strong>not confirmed</strong>', false);

        $this->actingAs($agent)->post(route('quotations.esign.request', $quotation), $this->request())
            ->assertSessionHasErrors([
                'offered_customer_premium' => 'Record the premium offered to the customer.',
            ]);
        $this->assertSame(0, ESignPack::query()->count());

        $this->actingAs($agent)->post(route('quotations.esign.request', $quotation), $this->request([
            'offered_customer_premium' => '720.50',
        ]))->assertRedirect(route('quotations.show', $quotation));

        $pack = ESignPack::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $facts = $pack->snapshot['facts'];
        $this->assertFalse($facts['confirmed']);
        $this->assertSame('customer_quotation_acceptance', $facts['journey']);
        $this->assertTrue($facts['genuine_offer']);
        $this->assertSame('ERS', $facts['insurer']);
        $this->assertSame('600.00', $facts['insurer_premium']);
        $this->assertSame('720.50', $facts['customer_premium']);
        $this->assertTrue($facts['customer_premium_recorded']);
        $this->assertSame('250.00', $facts['excess']);
        $this->assertSame('abcERS123', $facts['insurer_reference']);
        $this->assertSame('', $facts['cover_start']);
        $this->assertSame('2026-11-18-quotation-acceptance', $pack->snapshot['declaration_version']);
        $this->assertStringContainsString('signing does not put cover in force', strtolower($pack->snapshot['declaration']));
        $this->assertSame(0, InsurerQuoteConfirmation::query()->count());
        $this->assertSame(0, DB::table('policies')->count());
        $this->assertSame($status, $quotation->fresh()->status);

        $response = UnderwriterResponse::query()->firstOrFail();
        $response->premium = '610.00';
        $response->total_excess = '300.00';
        $response->save();
        $selection = InsurerQuoteSelection::query()->firstOrFail();
        $selection->annual_premium = '610.00';
        $selection->excess = '300.00';
        $selection->save();

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('The selected quotation changed. Prepare a new acceptance pack.');
        $this->assertSame('600.00', $pack->fresh()->snapshot['facts']['insurer_premium']);
        $this->assertSame('720.50', $pack->fresh()->snapshot['facts']['customer_premium']);

        $this->actingAs($agent)->post(route('quotations.esign.request', $quotation), $this->request([
            'offered_customer_premium' => '730.00',
            'proposed_cover_start' => '2026-12-15',
        ]))->assertRedirect();

        $this->assertSame(2, ESignPack::query()->count());
        $this->assertSame('600.00', $pack->fresh()->snapshot['facts']['insurer_premium']);
        $replacement = ESignPack::query()->where('version_number', 2)->firstOrFail();
        $this->assertSame('610.00', $replacement->snapshot['facts']['insurer_premium']);
        $this->assertSame('730.00', $replacement->snapshot['facts']['customer_premium']);
        $this->assertSame('300.00', $replacement->snapshot['facts']['excess']);
        $this->assertSame('15 December 2026', $replacement->snapshot['facts']['cover_start']);
        $this->assertFalse($replacement->snapshot['facts']['confirmed']);
    }

    public function test_unverified_and_indicative_quotations_are_blocked_from_customer_acceptance(): void
    {
        [$agent, $quotation] = $this->quotation('Robin', 'Lane', 'robin.acceptance@example.com');
        $this->direct($quotation, 'ERS', '600.00', '250.00', 'abcERS123', 'agent_verified');

        $this->actingAs($agent)->post(route('quotations.esign.request', $quotation), $this->request([
            'offered_customer_premium' => '720.00',
        ]))->assertSessionHasErrors([
            'recipient_email' => 'This quotation comes from an unverified insurer email and cannot be sent for customer acceptance.',
        ]);
        $this->assertSame(0, ESignPack::query()->count());

        [$agent, $quotation] = $this->quotation('Morgan', 'Lane', 'morgan.acceptance@example.com');
        $message = $this->mailbox($quotation, false);
        $this->direct($quotation, 'Mailbox Insurer', '450.00', '100.00', 'MB-1', null, $message);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Insurer</span><strong>Mailbox Insurer</strong>', false)
            ->assertSee('This quotation comes from an unverified insurer email and cannot be sent for customer acceptance.')
            ->assertDontSee('Insurer</span><strong>not confirmed</strong>', false);
        $this->actingAs($agent)->post(route('quotations.esign.request', $quotation), $this->request([
            'recipient_email' => 'morgan.acceptance@example.com',
            'offered_customer_premium' => '450.00',
        ]))->assertSessionHasErrors('recipient_email');
        $this->assertSame(0, ESignPack::query()->count());

        [$agent, $quotation] = $this->quotation('Casey', 'Lane', 'casey.acceptance@example.com');
        $this->option($quotation, 'fixture', '9876.54', '9876.54', 'Fixture Insurer');

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('This quotation is indicative or historical and cannot be sent for customer acceptance.');
        $this->actingAs($agent)->post(route('quotations.esign.request', $quotation), $this->request([
            'recipient_email' => 'casey.acceptance@example.com',
            'offered_customer_premium' => '9876.54',
        ]))->assertSessionHasErrors([
            'recipient_email' => 'This quotation is indicative or historical and cannot be sent for customer acceptance.',
        ]);

        [$agent, $quotation] = $this->quotation('Sam', 'Lane', 'sam.acceptance@example.com');
        $this->direct($quotation, 'Unsupported Insurer', '300.00', '100.00', 'UN-1');
        $selection = $quotation->fresh()->currentSelection;
        $selection->snapshot = ['needs_review' => true];
        $selection->save();

        $this->actingAs($agent)->post(route('quotations.esign.request', $quotation), $this->request([
            'recipient_email' => 'sam.acceptance@example.com',
            'offered_customer_premium' => '300.00',
        ]))->assertSessionHasErrors([
            'recipient_email' => 'This premium is not a genuine insurer offer and cannot be sent for customer acceptance.',
        ]);
        $this->assertSame(0, ESignPack::query()->count());
        $this->assertSame(0, InsurerQuoteConfirmation::query()->count());
        $this->assertSame(0, DB::table('policies')->count());
    }

    public function test_a_rated_quotation_keeps_the_insurer_premium_separate_from_the_customer_total(): void
    {
        [$agent, $quotation] = $this->quotation('Riley', 'Lane', 'riley.acceptance@example.com');
        $this->option($quotation, 'uat', '500.00', '682.00', 'Rated Insurer');

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Selected annual premium</span><strong>£500.00</strong>', false)
            ->assertSee('Quoted premium offered to the customer</span><strong>GBP 682.00</strong>', false)
            ->assertDontSee('name="offered_customer_premium"', false);

        $this->actingAs($agent)->post(route('quotations.esign.request', $quotation), $this->request([
            'recipient_email' => 'riley.acceptance@example.com',
        ]))->assertRedirect();

        $facts = ESignPack::query()->firstOrFail()->snapshot['facts'];
        $this->assertSame('500.00', $facts['insurer_premium']);
        $this->assertSame('682.00', $facts['customer_premium']);
        $this->assertTrue($facts['customer_premium_recorded']);
        $this->assertFalse($facts['confirmed']);
        $this->assertSame(0, InsurerQuoteConfirmation::query()->count());
    }

    public function test_signing_accepts_the_quotation_without_binding_cover_or_creating_a_policy(): void
    {
        [$agent, $quotation] = $this->quotation('Alex', 'Sport', 'alex.signoff@example.com');
        $status = $quotation->status;
        $workflow = $quotation->workflow_state;
        $this->direct($quotation, 'ERS', '600.00', '250.00', 'abcERS123');
        $this->actingAs($agent)->post(route('quotations.esign.request', $quotation), $this->request([
            'recipient_email' => 'alex.signoff@example.com',
            'offered_customer_premium' => '720.50',
        ]))->assertRedirect();
        $pack = ESignPack::query()->firstOrFail();

        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]));
        $issued->assertRedirect();
        $url = (string) $issued->getSession()->get('signing_url');
        $plain = basename(parse_url($url, PHP_URL_PATH) ?: '');

        $this->get($url)
            ->assertOk()
            ->assertSee('Insurer</span><strong>ERS</strong>', false)
            ->assertSee('Premium offered to you</span><strong>GBP 720.50</strong>', false)
            ->assertSee('Signing accepts this quotation and asks All Sport Insurance to proceed. It does not put cover in force.')
            ->assertSee('I understand that signing does not put cover in force.')
            ->assertDontSee('Insurer and premium are not confirmed.');

        $this->post(route('esign.sign', ['token' => $plain]), [
            'reviewed_proposal' => '1',
            'reviewed_statement' => '1',
            'reviewed_ipid' => '1',
            'declaration_accepted' => '1',
            'signatory_name' => 'Alex Sport',
            'signature' => base64_encode($this->png()),
        ])->assertOk();

        $pack->refresh();
        $signed = Storage::disk('local')->get(Document::query()->findOrFail($pack->signed_document_id)->path);
        $this->assertSame(ESignPackStatus::Signed, $pack->status);
        $this->assertSame('Customer accepted quotation — Awaiting policy arrangement', $pack->statusLabel());
        $this->assertStringContainsString('It does not put cover in force.', $signed);
        $this->assertSame(0, Task::query()->count());
        $this->assertSame(0, DB::table('policies')->count());
        $this->assertSame(0, InsurerQuoteConfirmation::query()->count());
        $this->assertSame($status, $quotation->fresh()->status);
        $this->assertSame($workflow, $quotation->fresh()->workflow_state);
        $this->assertFalse(app(ESignSigning::class)->productionAcceptanceReady($pack));

        $production = app(ESignPackBuilder::class)->prepareRequest(
            $quotation->fresh(),
            $agent,
            'alex.signoff@example.com',
            'Please review your quotation',
            'The secure link is added when this request is sent.',
            '720.50',
        );
        $this->assertFalse(app(ESignSigning::class)->productionAcceptanceReady($production));
        $snapshot = $production->snapshot;
        $snapshot['complete'] = true;
        $snapshot['sample'] = false;
        $snapshot['declaration_approved'] = true;
        $snapshot['ipids'] = [[
            'name' => 'ERS IPID',
            'version' => '1',
            'document_id' => $production->document_ids[0],
            'sample' => false,
        ]];
        $production->snapshot = $snapshot;
        $production->status = ESignPackStatus::Signed;
        $production->save();
        config(['underwriters.esign_quotation_acceptance.approved' => false]);
        $this->assertFalse(app(ESignSigning::class)->productionAcceptanceReady($production->fresh()));

        config(['underwriters.esign_quotation_acceptance.approved' => true]);
        $this->assertTrue(app(ESignSigning::class)->productionAcceptanceReady($production->fresh()));
        app(ESignStaffAlerts::class)->completed($production->fresh());

        $task = Task::query()->firstOrFail();
        $this->assertSame('Policy Setup Required — Customer Proposal Accepted', $task->title);
        $this->assertSame($quotation->id, $task->quotation_id);
        $this->assertSame($production->id, $task->esign_pack_id);
        $this->assertSame(1, Task::query()->count());
        $this->assertSame(0, DB::table('policies')->count());
        $this->assertSame(0, InsurerQuoteConfirmation::query()->count());
        $this->assertSame($status, $quotation->fresh()->status);
    }

    public function test_a_historic_pack_keeps_its_previous_meaning(): void
    {
        [$agent, $quotation] = $this->quotation('Historic', 'Client', 'historic.acceptance@example.com');
        $pack = app(ESignPackBuilder::class)->prepareRequest(
            $quotation,
            $agent,
            'historic.acceptance@example.com',
            'Please review your proposal',
            'The secure link is added when this request is sent.',
        );
        $proposal = Document::query()->whereIn('id', $pack->document_ids)->get()->first(
            fn (Document $document): bool => str_starts_with($document->name, 'Quotation Proposal'),
        );
        $original = Storage::disk('local')->get($proposal->path);
        $this->assertStringContainsString('not confirmed', $original);
        $this->assertSame('2026-11-18', $pack->snapshot['declaration_version']);
        $this->assertStringContainsString('Quotation Proposal, Statement of Fact', $pack->snapshot['declaration']);

        $confirmation = InsurerQuoteConfirmation::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'insurer_name' => 'Historic Insurer',
            'insurer_premium' => '700.00',
            'customer_premium' => '700.00',
            'cover_start_date' => '2026-12-01',
            'terms' => 'Historic confirmation.',
            'confirmed_by' => $agent->id,
            'confirmed_at' => now(),
        ]);
        $snapshot = $pack->snapshot;
        $snapshot['facts'] = [
            'confirmed' => true,
            'confirmation_id' => $confirmation->id,
            'premium' => 'GBP 700.00',
            'insurer' => 'Historic Insurer',
        ];
        $snapshot['complete'] = true;
        $snapshot['sample'] = false;
        $snapshot['declaration_approved'] = true;
        $snapshot['ipids'] = [[
            'name' => 'Historic IPID',
            'version' => '1',
            'document_id' => $proposal->id,
            'sample' => false,
        ]];
        $pack->snapshot = $snapshot;
        $pack->status = ESignPackStatus::Signed;
        $pack->save();
        config(['underwriters.esign_declaration.approved' => true]);

        $pack->refresh();
        $this->assertSame('Signed', $pack->statusLabel());
        $this->assertTrue(app(ESignSigning::class)->productionAcceptanceReady($pack));
        $this->assertSame($original, Storage::disk('local')->get($proposal->path));
        $this->assertSame(0, DB::table('policies')->count());
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function request(array $overrides = []): array
    {
        return [
            'recipient_email' => 'alex.acceptance@example.com',
            'email_subject' => 'Please review your quotation',
            'email_body' => 'The secure link is added when this request is sent.',
            ...$overrides,
        ];
    }

    /**
     * @return array{0: User, 1: Quotation}
     */
    private function quotation(string $first, string $last, string $email): array
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
        ])->assertRedirect();

        return [$agent, Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', $email))->firstOrFail()];
    }

    private function direct(
        Quotation $quotation,
        string $insurer,
        string $premium,
        string $excess,
        string $reference,
        ?string $verification = null,
        ?MailboxMessage $message = null,
    ): void {
        $organisation = UnderwriterOrganisation::query()->create([
            'brand_id' => $quotation->brand_id,
            'name' => $insurer.' '.$reference,
            'kind' => 'insurer',
            'information_source' => 'Direct response',
            'status' => RecordStatus::Active,
        ]);
        $submission = UnderwriterSubmission::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'underwriter_organisation_id' => $organisation->id,
            'status' => UnderwriterSubmissionStatus::Quoted,
            'subject' => 'Quotation request',
            'body' => 'Please quote.',
            'presentation' => [],
            'missing' => [],
        ]);
        $response = UnderwriterResponse::query()->create([
            'brand_id' => $quotation->brand_id,
            'underwriter_submission_id' => $submission->id,
            'mailbox_message_id' => $message?->id,
            'sequence' => 1,
            'status' => UnderwriterSubmissionStatus::Quoted,
            'verification' => $verification,
            'insurer_name' => $insurer,
            'premium' => $premium,
            'total_excess' => $excess,
            'underwriter_reference' => $reference,
            'conditions' => 'Subject to the proposal.',
        ]);
        $version = $quotation->fresh()->latestVersion;
        InsurerQuoteSelection::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $version->id,
            'insurer_name' => $insurer,
            'annual_premium' => $premium,
            'excess' => $excess,
            'snapshot' => [
                'source' => 'direct',
                'response_id' => $response->id,
                'quote_reference' => $reference,
            ],
            'selected_at' => now(),
        ]);
    }

    private function option(Quotation $quotation, string $source, string $gross, string $total, string $insurer): void
    {
        $version = $quotation->fresh()->latestVersion;
        $option = InsurerQuoteOption::query()->create([
            'quote_version_id' => $version->id,
            'insurer_id' => Insurer::query()->firstOrFail()->id,
            'status' => QuoteStatus::Quoted,
            'outcome' => InsurerOutcome::Quoted,
            'result_source' => $source,
            'gross_premium' => $gross,
            'total' => $total,
            'quoted_at' => now(),
        ]);
        InsurerQuoteSelection::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $version->id,
            'insurer_quote_option_id' => $option->id,
            'insurer_name' => $insurer,
            'annual_premium' => $total,
            'snapshot' => [],
            'selected_at' => now(),
        ]);
    }

    private function mailbox(Quotation $quotation, bool $verified): MailboxMessage
    {
        $connection = MicrosoftMailboxConnection::query()->create([
            'brand_id' => $quotation->brand_id,
            'mailbox' => 'quotes@example.com',
            'tenant_id' => 'tenant-test',
            'status' => 'connected',
        ]);

        return MailboxMessage::query()->create([
            'brand_id' => $quotation->brand_id,
            'microsoft_mailbox_connection_id' => $connection->id,
            'graph_message_id' => 'graph-'.$quotation->id,
            'from_address' => 'insurer@example.com',
            'subject' => 'Quote '.$quotation->reference,
            'match_status' => 'linked',
            'sender_verified' => $verified,
            'quotation_id' => $quotation->id,
        ]);
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(40, 20);
        $white = imagecolorallocate($image, 255, 255, 255);
        imagefilledrectangle($image, 0, 0, 39, 19, $white);
        $ink = imagecolorallocate($image, 10, 10, 10);
        imageline($image, 1, 10, 38, 10, $ink);
        imageline($image, 1, 11, 38, 11, $ink);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function staff(string $role, Brand $brand): User
    {
        $user = User::factory()->create([
            'name' => 'Test Agent',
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

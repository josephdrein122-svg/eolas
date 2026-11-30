<?php

namespace Tests\Feature;

use App\Enums\ESignPackStatus;
use App\Enums\RecordStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\CustomerAddress;
use App\Models\Document;
use App\Models\ESignAccessToken;
use App\Models\ESignPack;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteConfirmation;
use App\Models\InsurerSchemeDocument;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Underwriting\ESignPackBuilder;
use App\Services\Underwriting\ESignSigning;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ESignSigningTest extends TestCase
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
        $this->travelTo('2026-11-17 12:00:00');
    }

    public function test_a_verified_customer_signs_the_saved_pack_with_a_drawn_signature(): void
    {
        [$agent, $quotation, $pack] = $this->pack();
        $status = $quotation->status;
        $workflow = $quotation->workflow_state;
        $policies = DB::table('policies')->count();
        $notifications = Schema::hasTable('notifications') ? DB::table('notifications')->count() : 0;
        $statement = Document::query()->findOrFail($pack->document_ids[1]);
        $original = Storage::disk('local')->get($statement->path);
        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]));
        $issued->assertRedirect();
        $url = (string) $issued->getSession()->get('signing_url');
        $plain = basename(parse_url($url, PHP_URL_PATH) ?: '');
        $stored = ESignAccessToken::query()->firstOrFail();

        $this->assertSame(hash('sha256', $plain), $stored->token_hash);
        $this->assertSame('email_link', $stored->verification_channel);
        $this->assertSame(64, strlen((string) $stored->code_hash));
        $this->assertNull($issued->getSession()->get('signing_code'));
        $this->assertStringNotContainsString($plain, json_encode($stored->getAttributes()));
        $this->assertStringNotContainsString($quotation->id, $url);
        $this->assertStringNotContainsString((string) $quotation->customer_id, $url);
        $this->assertSame(ESignPackStatus::AwaitingSignature, $pack->fresh()->status);

        $this->get(route('esign.document', ['token' => $plain, 'document' => $statement->id]))->assertNotFound();
        $this->get(route('esign.document', ['token' => str_repeat('b', 48), 'document' => $statement->id]))->assertNotFound();

        $review = $this->get($url);
        $review->assertOk()
            ->assertSee('Review and Accept Your Insurance Proposal')
            ->assertSee('Welcome Alex')
            ->assertSee($quotation->reference)
            ->assertSee('Your insurance cover has not started')
            ->assertSee('Quotation Proposal')
            ->assertSee('Statement of Fact')
            ->assertSee('Sports IPID')
            ->assertSee('version 3')
            ->assertSee('View PDF')
            ->assertSee('Download PDF')
            ->assertSee('Your Signature')
            ->assertSee('Please sign in the box below.')
            ->assertSee('id="signature-pad"', false)
            ->assertSee('touch-action: none', false)
            ->assertSee("addEventListener('pointerdown'", false)
            ->assertSee('Clear Signature')
            ->assertSee('Sign & Accept Proposal')
            ->assertDontSee('Enter the test code')
            ->assertDontSee('verification code')
            ->assertSee('disabled', false)
            ->assertSee('I have reviewed the documents, confirm my details are correct and authorise All Sport Insurance to proceed.')
            ->assertSee('My Details Are Incorrect')
            ->assertSee('I cannot draw a signature')
            ->assertDontSee('My Tasks')
            ->assertDontSee('15,000.00');
        $this->get(route('esign.document', ['token' => $plain, 'document' => $statement->id]))
            ->assertOk();
        $foreign = Document::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'uploaded_by' => $agent->id,
            'name' => 'Unrelated file',
            'disk' => 'local',
            'path' => 'documents/'.$quotation->brand_id.'/unrelated.pdf',
            'mime' => 'application/pdf',
            'size' => 8,
        ]);
        Storage::disk('local')->put($foreign->path, '%PDF foreign');
        $this->get(route('esign.document', ['token' => $plain, 'document' => $foreign->id]))->assertNotFound();

        $this->risk($quotation, ['vehicle_value' => '15000']);
        $savedStatement = $this->get(route('esign.document', ['token' => $plain, 'document' => $statement->id, 'view' => 1]));
        $savedStatement->assertOk();
        $this->assertStringContainsString('inline', (string) $savedStatement->headers->get('content-disposition'));
        $this->assertStringContainsString('12,000.00', $savedStatement->streamedContent());
        $this->assertStringContainsString('Footballer', $savedStatement->streamedContent());
        $this->assertStringNotContainsString('15,000.00', $savedStatement->streamedContent());
        $attachment = $this->get(route('esign.document', ['token' => $plain, 'document' => $statement->id]));
        $this->assertStringContainsString('attachment', (string) $attachment->headers->get('content-disposition'));
        $this->get($url)->assertDontSee('15,000.00')->assertDontSee('My Tasks');

        $payload = [
            'reviewed_proposal' => '1',
            'reviewed_statement' => '1',
            'reviewed_ipid' => '1',
            'declaration_accepted' => '1',
            'signatory_name' => 'Alex Sport',
        ];
        $this->from($url)->post(route('esign.sign', ['token' => $plain]), [...$payload, 'signatory_name' => 'A'])
            ->assertSessionHasErrors('signatory_name');
        unset($payload['reviewed_proposal']);
        $this->from($url)->post(route('esign.sign', ['token' => $plain]), [...$payload, 'signature' => base64_encode($this->png(true))])
            ->assertSessionHasErrors('reviewed_proposal');
        $payload['reviewed_proposal'] = '1';
        $this->from($url)->post(route('esign.sign', ['token' => $plain]), $payload)
            ->assertSessionHasErrors('signature');
        $this->from($url)->post(route('esign.sign', ['token' => $plain]), [...$payload, 'signature' => base64_encode($this->png(false))])
            ->assertSessionHasErrors('signature');
        $this->from($url)->post(route('esign.sign', ['token' => $plain]), [...$payload, 'signature' => 'not-an-image'])
            ->assertSessionHasErrors('signature');
        $this->from($url)->post(route('esign.sign', ['token' => $plain]), [...$payload, 'signature' => base64_encode(str_repeat('A', 400000))])
            ->assertSessionHasErrors('signature');
        unset($payload['declaration_accepted']);
        $this->from($url)->post(route('esign.sign', ['token' => $plain]), [...$payload, 'signature' => base64_encode($this->png(true))])
            ->assertSessionHasErrors('declaration_accepted');
        $payload['declaration_accepted'] = '1';
        $this->assertSame(0, DB::table('tasks')->count());

        $this->post(route('esign.sign', ['token' => $plain]), [...$payload, 'signature' => base64_encode($this->png(true))])
            ->assertOk()
            ->assertSee('Thank You — Your Proposal Has Been Accepted')
            ->assertSee('Your insurance cover is not active until we have confirmed that your policy has been arranged.')
            ->assertDontSee('This was a local test');

        $pack->refresh();
        $signed = Document::query()->findOrFail($pack->signed_document_id);
        $signature = Document::query()->findOrFail($pack->signature_document_id);
        $signedFile = Storage::disk('local')->get($signed->path);
        $this->assertSame(ESignPackStatus::Signed, $pack->status);
        $this->assertSame('Alex Sport', $pack->signatory_name);
        $this->assertSame($quotation->id, $signature->quotation_id);
        $this->assertSame('local', $signature->disk);
        $this->assertStringStartsWith("\x89PNG", Storage::disk('local')->get($signature->path));
        $this->assertStringStartsWith('%PDF', $signedFile);
        $this->assertStringContainsString('Signed Insurance Proposal Acceptance', $signedFile);
        $this->assertStringContainsString('Alex Sport', $signedFile);
        $this->assertStringContainsString($pack->reference, $signedFile);
        $this->assertStringContainsString('Declaration checkbox: ticked.', $signedFile);
        $this->assertStringContainsString('Policy cover is not automatically activated.', $signedFile);
        $this->assertStringContainsString('/Subtype /Image', $signedFile);
        $this->assertTrue($pack->evidence['declaration_checkbox']);
        $this->assertSame('secure_email_link', $pack->evidence['verification_method']);
        $this->assertSame('Secure email link', $pack->evidence['acceptance_method']);
        $this->assertStringContainsString('not independent proof', strtolower((string) $pack->evidence['verification_note']));
        $this->assertSame('2026-11-18', $pack->evidence['declaration_version']);
        $this->get(route('esign.acceptance'))->assertOk();
        $this->withSession([
            'esign.acceptance' => [
                'pack_id' => $pack->id,
                'document_id' => $statement->id,
                'expires' => now()->addMinutes(10)->getTimestamp(),
            ],
        ])->get(route('esign.acceptance'))->assertNotFound();
        $this->assertSame($original, Storage::disk('local')->get($statement->path));
        $this->assertSame($pack->snapshot['declaration_hash'], $pack->evidence['declaration_hash']);
        $this->assertNotNull($stored->fresh()->used_at);
        $this->assertSame($status, $quotation->fresh()->status);
        $this->assertSame($workflow, $quotation->fresh()->workflow_state);
        $this->assertSame($policies, DB::table('policies')->count());
        $this->assertSame('Insurance Proposal Accepted', $agent->notifications()->first()?->data['title'] ?? null);
        $this->assertSame(0, DB::table('tasks')->count());
        $this->assertSame(0, User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail()->notifications()->count());
        $this->assertGreaterThan($notifications, DB::table('notifications')->count());
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('email_messages')->count());
        $this->assertStringNotContainsString($plain, Activity::query()->pluck('description')->implode(' '));
        $this->assertStringContainsString('not independent proof', strtolower(Activity::query()->pluck('description')->implode(' ')));

        $this->post(route('esign.sign', ['token' => $plain]), [...$payload, 'signature' => base64_encode($this->png(true))])
            ->assertSessionHasErrors('code');
        $this->assertSame(1, Document::query()->where('mime', 'image/png')->count());
        $this->get($url)->assertSee('This signing link is not available')->assertDontSee('Footballer');

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertSee('E-signature: Signed');
        $this->actingAs($agent)->post(route('quotations.esign.revoke', [$quotation, $pack]))
            ->assertSessionHasErrors('link');
        $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]))
            ->assertSessionHasErrors('link');
        $this->assertSame(ESignPackStatus::Signed, $pack->fresh()->status);
        $this->actingAs($agent)->get(route('quotations.esign.show', $quotation))
            ->assertSee('Signed by Alex Sport')
            ->assertSee('Handwritten signature');
        $this->actingAs($this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail()))
            ->get(route('documents.download', $signature))
            ->assertNotFound();
    }

    public function test_links_can_expire_or_be_revoked_and_signing_stays_with_the_brand(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.sign-two@example.com');
        $reviewer = $this->staff('renewals-agent', Brand::query()->where('code', 'HBR')->firstOrFail(), 'Review Manager');
        $this->actingAs($reviewer)->get(route('quotations.esign.show', $quotation))->assertOk()->assertDontSee('Issue signing link');
        $this->actingAs($reviewer)->post(route('quotations.esign.link', [$quotation, $pack]))->assertForbidden();
        $this->actingAs($this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail()))
            ->post(route('quotations.esign.link', [$quotation, $pack]))
            ->assertNotFound();

        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]));
        $url = (string) $issued->getSession()->get('signing_url');
        $plain = basename(parse_url($url, PHP_URL_PATH) ?: '');

        $this->actingAs($agent)->post(route('quotations.esign.revoke', [$quotation, $pack]))->assertRedirect();
        $this->assertSame(ESignPackStatus::Revoked, $pack->fresh()->status);
        $this->get($url)->assertSee('This signing link is not available');

        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]));
        $url = (string) $issued->getSession()->get('signing_url');
        $plain = basename(parse_url($url, PHP_URL_PATH) ?: '');
        $this->get($url)->assertOk();
        $this->post(route('esign.correction', ['token' => $plain]), ['reason' => 'details_incorrect'])
            ->assertOk()
            ->assertSee('Nothing was signed');
        $this->assertSame(ESignPackStatus::NeedsCorrection, $pack->fresh()->status);
        $this->assertNull($pack->fresh()->signed_at);
        $this->assertSame(0, DB::table('tasks')->count());
        $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]))->assertSessionHasErrors('link');

        [$agent, $quotation, $pack] = $this->pack('alex.sign-three@example.com');
        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]));
        $plain = basename(parse_url((string) $issued->getSession()->get('signing_url'), PHP_URL_PATH) ?: '');
        $this->get(route('esign.review', ['token' => str_repeat('c', 48)]))
            ->assertOk()
            ->assertSee('This signing link is not available')
            ->assertDontSee('Your Signature');
        $this->assertSame(ESignPackStatus::AwaitingSignature, $pack->fresh()->status);
        $this->get(route('esign.review', ['token' => $plain]))->assertSee('Your Signature');

        [$agent, $quotation, $pack] = $this->pack('alex.sign-four@example.com');
        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]));
        $plain = basename(parse_url((string) $issued->getSession()->get('signing_url'), PHP_URL_PATH) ?: '');
        $this->travel(8)->days();
        $this->get(route('esign.review', ['token' => $plain]))->assertSee('This signing link is not available');
        $this->assertSame(ESignPackStatus::Expired, $pack->fresh()->status);

        $this->app->instance('env', 'production');
        $signing = app(ESignSigning::class);
        $this->assertFalse($signing->testVerificationAvailable());
        $this->get(route('esign.review', ['token' => $plain]))->assertStatus(400);
        URL::forceScheme('https');
        $this->get(route('esign.review', ['token' => $plain]))
            ->assertOk()
            ->assertSee('This signing link is not available')
            ->assertDontSee('Your Signature');
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('email_messages')->count());
    }

    public function test_a_local_test_ipid_can_be_signed_without_becoming_a_production_acceptance(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.test-ipid@example.com');
        $wording = (string) $pack->snapshot['declaration'];
        $policies = DB::table('policies')->count();
        config(['underwriters.esign_declaration.wording' => 'REPLACEMENT DECLARATION THAT MUST NOT APPEAR']);
        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]));
        $url = (string) $issued->getSession()->get('signing_url');
        $plain = basename(parse_url($url, PHP_URL_PATH) ?: '');
        $this->get($url)
            ->assertSee('I confirm that I have reviewed the Quotation Proposal, Statement of Fact and Insurance Product Information Document provided to me.')
            ->assertDontSee('REPLACEMENT DECLARATION THAT MUST NOT APPEAR');

        $prepared = app(ESignPackBuilder::class)->prepareRequest(
            $quotation->fresh(),
            $agent,
            'broker.desk@example.com',
            'Please review your All Sport documents',
            'Hi Alex',
        );
        $this->assertTrue($prepared->snapshot['sample']);
        $this->assertSame($wording, $pack->fresh()->snapshot['declaration']);
        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $prepared]));
        $issued->assertRedirect();
        $url = (string) $issued->getSession()->get('signing_url');
        $plain = basename(parse_url($url, PHP_URL_PATH) ?: '');
        $page = $this->get($url);
        $page->assertOk()
            ->assertSee('Test IPID. This is a placeholder for development and is not used for a production customer.')
            ->assertSee('Insurer and premium are not confirmed.')
            ->assertDontSee('My Tasks');
        $documents = Document::query()->whereIn('id', $prepared->document_ids)->get()->keyBy('name');
        foreach (['Quotation Proposal '.$quotation->reference, 'Statement of Fact '.$quotation->reference, 'Test IPID'] as $name) {
            $document = $documents->first(fn (Document $file): bool => $file->name === $name);
            $this->assertInstanceOf(Document::class, $document);
            $view = $this->get(route('esign.document', ['token' => $plain, 'document' => $document->id, 'view' => 1]));
            $download = $this->get(route('esign.document', ['token' => $plain, 'document' => $document->id]));
            $view->assertOk();
            $download->assertOk();
            $this->assertStringContainsString('inline', (string) $view->headers->get('content-disposition'));
            $this->assertStringContainsString('attachment', (string) $download->headers->get('content-disposition'));
        }

        $originals = [];
        foreach ($prepared->document_ids as $id) {
            $document = Document::query()->findOrFail($id);
            $originals[$id] = Storage::disk('local')->get($document->path);
        }
        $this->post(route('esign.sign', ['token' => $plain]), [
            'reviewed_proposal' => '1',
            'reviewed_statement' => '1',
            'reviewed_ipid' => '1',
            'declaration_accepted' => '1',
            'signatory_name' => 'Alex Sport',
            'signature' => base64_encode($this->png(true)),
        ])->assertOk()->assertSee('Download signed acceptance');
        $prepared->refresh();
        $signed = Document::query()->findOrFail($prepared->signed_document_id);
        $signedFile = Storage::disk('local')->get($signed->path);
        $this->assertSame('Signed Insurance Proposal Acceptance', $signed->name);
        $this->assertSame($quotation->id, $signed->quotation_id);
        $this->assertSame($quotation->customer_id, $signed->customer_id);
        $this->assertStringContainsString('Declaration checkbox: ticked.', $signedFile);
        $this->assertStringContainsString('This record is a local test. It is not an authorisation to arrange a policy.', $signedFile);
        $this->assertStringContainsString('Test IPID', $signedFile);
        $this->assertStringContainsString('/Subtype /Image', $signedFile);
        foreach ($originals as $id => $bytes) {
            $document = Document::query()->findOrFail($id);
            $this->assertSame($bytes, Storage::disk('local')->get($document->path));
        }
        $this->assertSame($policies, DB::table('policies')->count());
        $this->assertSame(0, DB::table('tasks')->count());
        $this->assertSame('secure_email_link', $prepared->evidence['verification_method']);
        $this->post(route('esign.sign', ['token' => $plain]), [
            'reviewed_proposal' => '1',
            'reviewed_statement' => '1',
            'reviewed_ipid' => '1',
            'declaration_accepted' => '1',
            'signatory_name' => 'Alex Sport',
            'signature' => base64_encode($this->png(true)),
        ])->assertSessionHasErrors('code');
        $this->assertSame(1, Document::query()->where('quotation_id', $quotation->id)->where('name', 'Signed Insurance Proposal Acceptance')->count());
        $this->actingAs($agent)->get(route('quotations.show', $quotation))->assertSee('Signed Insurance Proposal Acceptance');
        $this->actingAs($agent)->get(route('customers.show', ['customer' => $quotation->customer_id, 'tab' => 'documents']))
            ->assertOk()
            ->assertSee('Signed Insurance Proposal Acceptance');

        $signing = app(ESignSigning::class);
        $this->assertFalse($signing->productionAcceptanceReady($prepared->fresh()));
        $ready = $pack->fresh();
        $snapshot = $ready->snapshot;
        $snapshot['declaration_approved'] = true;
        $snapshot['facts']['confirmed'] = true;
        $snapshot['facts']['insurer'] = 'ERS';
        $snapshot['facts']['premium'] = 'GBP 600.00';
        $ready->snapshot = $snapshot;
        $ready->save();
        config(['underwriters.esign_declaration.approved' => true]);
        $this->assertFalse($signing->productionAcceptanceReady($ready->fresh()));
        $entry = InsurerMatrixEntry::query()->create([
            'brand_id' => $ready->brand_id,
            'product_code' => 'private_car',
            'name' => 'ERS',
            'insurer_label' => 'ERS',
            'source_key' => 'ready-'.$ready->id,
            'review_status' => 'pending_review',
            'status' => RecordStatus::Active,
        ]);
        $confirmation = InsurerQuoteConfirmation::query()->create([
            'brand_id' => $ready->brand_id,
            'quotation_id' => $ready->quotation_id,
            'insurer_matrix_entry_id' => $entry->id,
            'insurer_name' => 'ERS',
            'insurer_premium' => '600.00',
            'ipt' => '0.00',
            'insurer_fees' => '0.00',
            'customer_premium' => '600.00',
            'cover_start_date' => '2026-12-01',
            'terms' => 'Comprehensive terms recorded for the test.',
            'confirmed_by' => $agent->id,
            'confirmed_at' => now(),
        ]);
        $snapshot['facts']['confirmation_id'] = $confirmation->id;
        $ready->snapshot = $snapshot;
        $ready->save();
        $this->assertTrue($signing->productionAcceptanceReady($ready->fresh()));
        $snapshot['facts']['confirmed'] = false;
        $ready->snapshot = $snapshot;
        $ready->save();
        $this->assertFalse($signing->productionAcceptanceReady($ready->fresh()));
        $this->app->instance('env', 'production');
        try {
            $signing->issue($prepared->fresh(), $agent);
            $this->fail('A production signing link was issued for a test IPID.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('link', $exception->errors());
        }
    }

    /**
     * @return array{0: User, 1: Quotation, 2: ESignPack}
     */
    public function test_a_superseded_pack_cannot_be_signed_from_its_old_link(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.superseded@example.com');
        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]));
        $url = (string) $issued->getSession()->get('signing_url');
        $plain = basename(parse_url($url, PHP_URL_PATH) ?: '');
        $this->get($url)->assertOk()->assertSee('Your Signature');

        $this->actingAs($agent)->post(route('quotations.esign.store', $quotation), [
            'ipid_ids' => [InsurerSchemeDocument::query()->where('name', 'Sports IPID')->value('id')],
        ])->assertRedirect();
        $this->assertSame(2, ESignPack::query()->where('quotation_id', $quotation->id)->count());

        $this->get($url)
            ->assertOk()
            ->assertSee('This document pack has been replaced')
            ->assertDontSee('Your Signature');
        $this->post(route('esign.sign', ['token' => $plain]), [
            'reviewed_proposal' => '1',
            'reviewed_statement' => '1',
            'reviewed_ipid' => '1',
            'declaration_accepted' => '1',
            'signatory_name' => 'Alex Sport',
            'signature' => base64_encode($this->png(true)),
        ])->assertSessionHasErrors('code');
        $this->assertNotSame(ESignPackStatus::Signed, $pack->fresh()->status);
        $this->assertSame(0, DB::table('policies')->count());
    }

    public function test_a_local_test_delivery_opens_without_a_code_and_stays_non_operational(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.delivery-sign@example.com');
        $snapshot = $pack->snapshot;
        $snapshot['test_delivery'] = true;
        $pack->snapshot = $snapshot;
        $pack->save();
        $policies = DB::table('policies')->count();
        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]));
        $url = (string) $issued->getSession()->get('signing_url');
        $plain = basename(parse_url($url, PHP_URL_PATH) ?: '');

        $this->get($url)
            ->assertOk()
            ->assertDontSee('TEST ONLY')
            ->assertSee('Quotation Proposal')
            ->assertSee('Your Signature')
            ->assertDontSee('Enter the test code')
            ->assertDontSee('verification code');
        $this->post(route('esign.sign', ['token' => $plain]), [
            'reviewed_proposal' => '1',
            'reviewed_statement' => '1',
            'reviewed_ipid' => '1',
            'declaration_accepted' => '1',
            'signatory_name' => 'Alex Sport',
            'signature' => base64_encode($this->png(true)),
        ])->assertOk();

        $pack->refresh();
        $this->assertSame(ESignPackStatus::Signed, $pack->status);
        $this->assertSame('secure_email_link', $pack->evidence['verification_method']);
        $this->assertTrue($pack->evidence['test_delivery']);
        $this->assertSame($policies, DB::table('policies')->count());
        $this->assertSame(0, DB::table('tasks')->count());
    }

    public function test_production_signing_requires_approved_documents_and_does_not_bind_cover(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.production-sign@example.com');
        $policies = DB::table('policies')->count();
        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]));
        $plain = basename(parse_url((string) $issued->getSession()->get('signing_url'), PHP_URL_PATH) ?: '');
        $this->app->instance('env', 'production');
        URL::forceScheme('https');

        $this->get(route('esign.review', ['token' => $plain]))
            ->assertOk()
            ->assertSee('Quotation Proposal')
            ->assertSee('Your Signature')
            ->assertDontSee('Enter the test code');
        $this->post(route('esign.sign', ['token' => $plain]), [
            '_token' => session()->token(),
            'reviewed_proposal' => '1',
            'reviewed_statement' => '1',
            'reviewed_ipid' => '1',
            'declaration_accepted' => '1',
            'signatory_name' => 'Alex Sport',
            'signature' => base64_encode($this->png(true)),
        ])->assertSessionHasErrors('signature');

        $this->assertSame($policies, DB::table('policies')->count());
        $this->assertSame(0, DB::table('tasks')->count());
        $this->assertNotSame(ESignPackStatus::Signed, $pack->fresh()->status);
    }

    private function pack(string $email = 'alex.sign@example.com'): array
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $hbr, 'Casey Agent');
        $scheme = InsurerMatrixEntry::query()->create([
            'brand_id' => $hbr->id,
            'product_code' => 'private_car',
            'name' => 'Allianz',
            'insurer_label' => 'Allianz',
            'source_key' => 'hbr:private_car:sign-'.md5($email),
            'contact_emails' => 'workbook@example.com',
            'review_status' => 'pending_review',
            'status' => RecordStatus::Active,
        ]);
        $this->ipid($agent, $scheme, 'Sports IPID', '3', 'IPID-VERSION-3');
        $quotation = $this->quotation($agent, $email);
        $this->risk($quotation, [
            'date_of_birth' => '1992-04-01',
            'sporting_profession' => 'Footballer',
            'team_club' => 'Arsenal',
            'licence_type' => 'full',
            'licence_date' => '2014-04-01',
            'claims' => 'no',
            'convictions' => 'no',
            'make' => 'Ford',
            'model' => 'Focus',
            'registration' => 'AB12CDE',
            'vehicle_value' => '12000',
            'cover_type' => 'comprehensive',
            'inception_date' => '2026-12-01',
            'postcode' => 'SW1A 1AA',
        ]);
        CustomerAddress::query()->create([
            'customer_id' => $quotation->customer_id,
            'type' => 'home',
            'line_1' => '1 Stadium Road',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country' => 'United Kingdom',
            'is_primary' => true,
        ]);
        $this->actingAs($agent)->post(route('quotations.esign.store', $quotation), [
            'ipid_ids' => [InsurerSchemeDocument::query()->where('name', 'Sports IPID')->where('insurer_matrix_entry_id', $scheme->id)->value('id')],
        ])->assertRedirect();

        return [$agent, $quotation->fresh(), ESignPack::query()->where('quotation_id', $quotation->id)->firstOrFail()];
    }

    private function quotation(User $agent, string $email): Quotation
    {
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Alex',
            'last_name' => 'Sport',
            'email' => $email,
        ])->assertRedirect();

        return Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', $email))->firstOrFail();
    }

    /**
     * @param  array<string, string>  $values
     */
    private function risk(Quotation $quotation, array $values): void
    {
        $version = $quotation->fresh()->latestVersion;
        $proposal = $version->proposal_data;
        $proposal['motor_risk']['values'] = array_merge($proposal['motor_risk']['values'] ?? [], $values);
        $version->proposal_data = $proposal;
        $version->save();
    }

    private function ipid(User $agent, InsurerMatrixEntry $entry, string $name, string $version, string $contents): void
    {
        $path = 'insurer-documents/'.$entry->id.'/'.$version.'.pdf';
        Storage::disk('local')->put($path, $contents);
        InsurerSchemeDocument::query()->create([
            'brand_id' => $entry->brand_id,
            'insurer_matrix_entry_id' => $entry->id,
            'product_code' => 'private_car',
            'category' => 'ipid',
            'name' => $name,
            'version' => $version,
            'status' => RecordStatus::Active,
            'uploaded_by' => $agent->id,
            'original_name' => $name.'.pdf',
            'disk' => 'local',
            'path' => $path,
            'mime' => 'application/pdf',
            'size' => strlen($contents),
        ]);
    }

    private function png(bool $marked): string
    {
        $image = imagecreatetruecolor(40, 20);
        $white = imagecolorallocate($image, 255, 255, 255);
        imagefilledrectangle($image, 0, 0, 39, 19, $white);

        if ($marked) {
            $ink = imagecolorallocate($image, 10, 10, 10);
            imageline($image, 1, 10, 38, 10, $ink);
            imageline($image, 1, 11, 38, 11, $ink);
        }

        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function staff(string $role, Brand $brand, string $name = 'Test Agent'): User
    {
        $user = User::factory()->create([
            'name' => $name,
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

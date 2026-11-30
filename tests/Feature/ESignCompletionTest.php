<?php

namespace Tests\Feature;

use App\Enums\ESignPackStatus;
use App\Enums\RecordStatus;
use App\Enums\TaskStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\CustomerAddress;
use App\Models\Document;
use App\Models\ESignPack;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteConfirmation;
use App\Models\InsurerSchemeDocument;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Task;
use App\Models\Team;
use App\Models\User;
use App\Services\Underwriting\ESignStaffAlerts;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ESignCompletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-17 12:00:00');
        $this->seed([
            AccessCatalogueSeeder::class,
            OrganisationSeeder::class,
            InsuranceCatalogueSeeder::class,
        ]);
        Mail::fake();
    }

    public function test_signing_notifies_all_sport_staff_and_keeps_the_signed_documents(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.complete@example.com');
        $quotation->customer->display_name = 'Alex <script>alert(1)</script>';
        $quotation->customer->save();
        $colleague = $this->staff('renewals-agent', Brand::query()->where('code', 'HBR')->firstOrFail(), 'Casey Colleague');
        $inactive = $this->staff('sales-agent', Brand::query()->where('code', 'HBR')->firstOrFail(), 'Inactive Agent');
        $inactive->status = 'inactive';
        $inactive->save();
        $service = $this->staff('customer-service', Brand::query()->where('code', 'HBR')->firstOrFail(), 'Service Agent');
        $riviera = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail(), 'Riviera Agent');
        $statement = Document::query()->findOrFail($pack->document_ids[1]);
        $original = Storage::disk('local')->get($statement->path);
        $policies = DB::table('policies')->count();
        $status = $quotation->status;
        $workflow = $quotation->workflow_state;

        $plain = $this->sign($agent, $quotation, $pack);
        $pack->refresh();
        $signed = Document::query()->findOrFail($pack->signed_document_id);

        $this->assertSame('Insurance Proposal Accepted', $agent->notifications()->firstOrFail()->data['title']);
        $this->assertStringContainsString('Alex <script>alert(1)</script> has signed their insurance proposal for quotation '.$quotation->reference, $agent->notifications()->first()->data['body']);
        $this->assertStringNotContainsString($quotation->customer->email, json_encode($agent->notifications()->first()->data));
        $this->assertStringNotContainsString($plain, json_encode($agent->notifications()->first()->data));
        $this->assertSame(route('quotations.show', $quotation), $agent->notifications()->first()->data['url']);
        $this->assertSame(1, $colleague->notifications()->count());
        $this->assertSame(0, $inactive->notifications()->count());
        $this->assertSame(0, $service->notifications()->count());
        $this->assertSame(0, $riviera->notifications()->count());
        $this->assertSame(0, User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail()->notifications()->count());
        Mail::assertNothingSent();

        $this->actingAs($agent)->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Insurance Proposal Accepted')
            ->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);

        $notification = $agent->notifications()->firstOrFail();
        $this->actingAs($agent)->get(route('notifications.open', $notification))
            ->assertRedirect(route('quotations.show', $quotation));

        $before = $agent->notifications()->count();
        app(ESignStaffAlerts::class)->completed($pack->fresh());
        $this->assertSame($before, $agent->notifications()->count());
        $this->assertSame(1, Activity::query()->where('event', 'esign_pack.signed')->where('subject_id', $quotation->id)->count());

        $activity = Activity::query()->where('event', 'esign_pack.signed')->where('subject_id', $quotation->id)->firstOrFail();
        $this->assertStringContainsString('E-Signature Completed — 17 November 2026, 12:00 PM', $activity->description);
        $this->assertStringContainsString('Customer signed Statement of Fact.', $activity->description);
        $this->assertStringNotContainsString('A policy setup task was created.', $activity->description);
        $this->assertStringContainsString($pack->reference, $activity->description);
        $this->assertSame($pack->id, $activity->properties['esign_pack_id']);
        $this->assertSame($pack->version_number, $activity->properties['version']);
        $this->assertArrayNotHasKey('ip_hash', $activity->properties);
        $this->assertStringNotContainsString($plain, json_encode($activity->properties));

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'activity']))
            ->assertOk()
            ->assertSee('E-Signature Completed — 17 November 2026, 12:00 PM')
            ->assertSee('Open the completed pack')
            ->assertSee(route('quotations.show', $quotation), false);

        $overview = $this->actingAs($agent)->get(route('quotations.show', $quotation));
        $overview->assertOk()
            ->assertSee('E-signature: Signed')
            ->assertSee('Signed pack '.$pack->reference.' · version '.$pack->version_number)
            ->assertSee('Signed by Alex Sport')
            ->assertSee('Signed Insurance Proposal Acceptance')
            ->assertSee($statement->name);
        $this->assertStringNotContainsString($signed->path, $overview->getContent());

        $this->actingAs($agent)->get(route('documents.download', $signed))->assertOk();
        $this->assertSame($original, Storage::disk('local')->get($statement->path));
        $this->assertSame($quotation->customer_id, $signed->customer_id);
        $this->assertSame($quotation->id, $signed->quotation_id);
        $this->actingAs($agent)->get(route('customers.show', ['customer' => $quotation->customer_id, 'tab' => 'documents']))
            ->assertOk()
            ->assertSee($signed->name)
            ->assertSee('Download');
        $this->actingAs($riviera)->get(route('documents.download', $signed))->assertNotFound();
        $this->assertFalse($agent->can('update', $signed));
        $this->assertFalse($agent->can('delete', $signed));
        $manager = $this->staff('branch-manager', Brand::query()->where('code', 'HBR')->firstOrFail(), 'Branch Manager');
        $this->assertFalse($manager->can('update', $signed));
        $this->assertFalse($manager->can('update', $statement));
        $this->assertSame($policies, DB::table('policies')->count());
        $this->assertSame($status, $quotation->fresh()->status);
        $this->assertSame($workflow, $quotation->fresh()->workflow_state);
        $this->assertSame(0, Task::query()->withoutGlobalScopes()->count());
    }

    public function test_a_genuine_acceptance_creates_one_open_all_sport_policy_setup_task(): void
    {
        config(['underwriters.esign_declaration.approved' => true]);
        [$agent, $quotation, $pack] = $this->pack('alex.policy@example.com');
        $pack = $this->confirmFacts($pack);
        $harbour = Brand::query()->where('code', 'HBR')->firstOrFail();
        $colleague = $this->staff('renewals-agent', $harbour, 'Casey Colleague');
        $reader = $this->staff('read-only', $harbour, 'Read Only');
        $riviera = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail(), 'Riviera Agent');
        $got2 = $this->staff('sales-agent', Brand::query()->where('code', 'G2I')->firstOrFail(), 'Got2 Agent');
        $policies = DB::table('policies')->count();
        $plain = $this->sign($agent, $quotation, $pack);
        $pack->refresh();

        $task = Task::query()->withoutGlobalScopes()->where('esign_pack_id', $pack->id)->firstOrFail();
        $this->assertSame(1, Task::query()->withoutGlobalScopes()->count());
        $this->assertSame('Policy Setup Required — Customer Proposal Accepted', $task->title);
        $this->assertSame(TaskStatus::Open, $task->status);
        $this->assertNull($task->completed_at);
        $this->assertSame($harbour->id, $task->brand_id);
        $this->assertSame($quotation->customer_id, $task->customer_id);
        $this->assertSame($quotation->id, $task->quotation_id);
        $this->assertSame($pack->id, $task->esign_pack_id);
        $this->assertSame($pack->version_number, $task->esignPack->version_number);
        $this->assertSame($agent->id, $task->assigned_user_id);
        $this->assertNull($task->team_id);
        $this->assertNull($task->policy_id);
        $this->assertStringContainsString($quotation->customer->display_name, $task->description);
        $this->assertStringContainsString($quotation->reference, $task->description);
        $this->assertStringContainsString('Insurance cover must not be considered active until the policy has been arranged and confirmed.', $task->description);
        $this->assertStringNotContainsString('ip_hash', $task->description);
        $this->assertStringNotContainsString($plain, $task->description);
        $this->assertStringNotContainsString($pack->signedDocument->path, $task->description);

        $this->post(route('esign.sign', ['token' => $plain]), [
            'reviewed_proposal' => '1',
            'reviewed_statement' => '1',
            'reviewed_ipid' => '1',
            'declaration_accepted' => '1',
            'signatory_name' => 'Alex Sport',
            'signature' => base64_encode($this->png(true)),
        ])->assertSessionHasErrors('code');
        $this->get(route('esign.acceptance'))->assertOk();
        app(ESignStaffAlerts::class)->completed($pack->fresh());
        $this->assertSame(1, Task::query()->withoutGlobalScopes()->count());

        $activity = Activity::query()->where('event', 'esign_pack.signed')->where('subject_id', $quotation->id)->firstOrFail();
        $this->assertSame(1, Activity::query()->where('event', 'esign_pack.signed')->where('subject_id', $quotation->id)->count());
        $this->assertStringContainsString('Customer signed Statement of Fact.', $activity->description);
        $this->assertStringContainsString('A policy setup task was created.', $activity->description);
        $this->assertSame($task->id, $activity->properties['task_id']);
        $this->assertArrayNotHasKey('ip_hash', $activity->properties);
        $this->assertStringNotContainsString($plain, $activity->description);

        $proposal = $agent->notifications()->get()->first(fn ($notification): bool => ($notification->data['title'] ?? '') === 'Insurance Proposal Accepted');
        $this->assertNotNull($proposal);
        $this->assertSame(route('tasks.show', $task), $proposal->data['url']);
        $this->assertSame(1, $colleague->notifications()->count());
        $this->assertSame('Insurance Proposal Accepted', $colleague->notifications()->first()->data['title']);
        $this->assertSame(1, $agent->notifications()->where('data->event', 'esign_signed')->count());

        $signed = Document::query()->findOrFail($pack->signed_document_id);
        $this->actingAs($agent)->get(route('tasks.index'))
            ->assertOk()
            ->assertSee('Policy Setup Required — Customer Proposal Accepted')
            ->assertSee('Policy setup');
        $this->actingAs($agent)->get(route('tasks.show', $task))
            ->assertOk()
            ->assertSee($quotation->customer->display_name)
            ->assertSee($quotation->customer->reference)
            ->assertSee($quotation->reference)
            ->assertSee('ERS')
            ->assertSee('GBP 600.00')
            ->assertSee('17/11/2026 12:00')
            ->assertSee($pack->reference.' · version '.$pack->version_number)
            ->assertSee('Signed Insurance Proposal Acceptance')
            ->assertSee('Open')
            ->assertDontSee($signed->path);
        $this->actingAs($agent)->get(route('documents.download', $signed))->assertOk();
        $this->actingAs($colleague)->get(route('tasks.index', ['scope' => 'all']))
            ->assertOk()
            ->assertSee('Policy Setup Required — Customer Proposal Accepted');
        $this->actingAs($colleague)->get(route('tasks.index'))->assertDontSee('Policy Setup Required — Customer Proposal Accepted');
        $this->actingAs($riviera)->get(route('tasks.show', $task))->assertNotFound();
        $this->actingAs($riviera)->get(route('tasks.index', ['scope' => 'all']))->assertDontSee('Policy Setup Required — Customer Proposal Accepted');
        $this->actingAs($riviera)->get(route('documents.download', $signed))->assertNotFound();
        $this->actingAs($got2)->get(route('tasks.show', $task))->assertNotFound();
        $this->actingAs($got2)->get(route('tasks.index', ['scope' => 'all']))->assertDontSee('Policy Setup Required — Customer Proposal Accepted');
        auth()->logout();
        Context::forget('brand_id');
        $this->flushSession();
        $this->get(route('tasks.show', $task))->assertRedirect(route('login'));

        $this->actingAs($reader)->patch(route('tasks.status', $task), ['status' => 'completed'])->assertForbidden();
        $this->assertSame(TaskStatus::Open, $task->fresh()->status);
        $this->actingAs($agent)->patch(route('tasks.status', $task), ['status' => 'completed'])->assertRedirect();
        $completed = $task->fresh();
        $this->assertSame(TaskStatus::Completed, $completed->status);
        $this->assertSame($agent->id, $completed->completed_by);
        $this->assertNotNull($completed->completed_at);
        $this->assertSame($policies, DB::table('policies')->count());
        $this->assertNull($completed->policy_id);

        $this->flushSession();
        $scheme = InsurerSchemeDocument::query()->where('brand_id', $harbour->id)->latest()->firstOrFail();
        $this->actingAs($agent)->withSession(['brand_id' => $harbour->id])->post(route('quotations.esign.store', $quotation), [
            'ipid_ids' => [$scheme->id],
        ])->assertRedirect();
        $second = ESignPack::query()->where('quotation_id', $quotation->id)->orderByDesc('version_number')->firstOrFail();
        $this->assertNotSame($pack->id, $second->id);
        $second = $this->confirmFacts($second);
        $this->sign($agent, $quotation, $second);
        $this->assertSame(2, Task::query()->withoutGlobalScopes()->count());
        $this->assertSame(1, Task::query()->withoutGlobalScopes()->where('esign_pack_id', $second->id)->count());
        $this->assertSame($policies, DB::table('policies')->count());
    }

    public function test_an_all_sport_team_receives_the_policy_setup_task_without_assigning_every_agent(): void
    {
        config(['underwriters.esign_declaration.approved' => true]);
        $harbour = Brand::query()->where('code', 'HBR')->firstOrFail();
        $team = Team::query()->create([
            'brand_id' => $harbour->id,
            'name' => 'All Sport Policy Setup',
            'code' => 'POLICY',
        ]);
        $member = $this->staff('renewals-agent', $harbour, 'Queue Member');
        $member->teams()->attach($team->id);
        [$agent, $quotation, $pack] = $this->pack('alex.team@example.com');
        $pack = $this->confirmFacts($pack);
        $this->sign($agent, $quotation, $pack);

        $task = Task::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame($team->id, $task->team_id);
        $this->assertNull($task->assigned_user_id);
        $this->assertSame($harbour->id, $task->brand_id);
        $this->actingAs($member)->get(route('tasks.index', ['scope' => 'team']))
            ->assertOk()
            ->assertSee('Policy Setup Required — Customer Proposal Accepted')
            ->assertSee('All Sport Policy Setup');
        $this->actingAs($agent)->get(route('tasks.index'))->assertDontSee('Policy Setup Required — Customer Proposal Accepted');
        $this->actingAs($agent)->get(route('tasks.index', ['scope' => 'all']))
            ->assertOk()
            ->assertSee('Policy Setup Required — Customer Proposal Accepted');
        $riviera = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail(), 'Riviera Agent');
        $riviera->teams()->attach(Team::query()->where('brand_id', $riviera->current_brand_id)->firstOrFail()->id);
        $this->actingAs($riviera)->get(route('tasks.index', ['scope' => 'team']))->assertDontSee('Policy Setup Required — Customer Proposal Accepted');
        $this->actingAs($riviera)->get(route('tasks.show', $task))->assertNotFound();
        $this->assertSame(0, DB::table('policies')->count());
    }

    public function test_a_correction_request_notifies_staff_and_keeps_the_pack(): void
    {
        [$agent, $quotation, $pack] = $this->pack('alex.correct@example.com');
        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]));
        $url = (string) $issued->getSession()->get('signing_url');
        $plain = basename(parse_url($url, PHP_URL_PATH) ?: '');
        $this->get($url)->assertOk();
        $this->post(route('esign.correction', ['token' => $plain]), ['reason' => 'details_incorrect'])->assertOk();

        $pack->refresh();
        $this->assertSame(ESignPackStatus::NeedsCorrection, $pack->status);
        $this->assertSame(0, Task::query()->withoutGlobalScopes()->count());
        $this->assertSame('Statement of Fact needs correction', $agent->notifications()->firstOrFail()->data['title']);
        $this->assertStringContainsString('review of the details', $agent->notifications()->first()->data['body']);
        $this->assertStringNotContainsString($plain, json_encode($agent->notifications()->first()->data));

        $before = $agent->notifications()->count();
        app(ESignStaffAlerts::class)->needsCorrection($pack->fresh());
        $this->assertSame($before, $agent->notifications()->count());

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('E-signature: Needs correction')
            ->assertSee('prepare a new pack version')
            ->assertSee('This version cannot be signed');
        $this->post(route('esign.sign', ['token' => $plain]), [
            'reviewed_letter' => '1',
            'reviewed_statement' => '1',
            'reviewed_ipids' => '1',
            'information_accurate' => '1',
            'declaration_accepted' => '1',
            'signatory_name' => 'Alex Sport',
            'signature' => base64_encode($this->png(true)),
        ])->assertSessionHasErrors('code');

        $this->actingAs($agent)->post(route('quotations.esign.store', $quotation), [
            'ipid_ids' => [InsurerSchemeDocument::query()->where('name', 'Sports IPID')->value('id')],
        ])->assertRedirect();
        $this->assertSame(ESignPackStatus::NeedsCorrection, $pack->fresh()->status);
        $this->assertSame(2, ESignPack::query()->where('quotation_id', $quotation->id)->count());
        $this->assertSame(ESignPackStatus::ReadyForSigning, ESignPack::query()->where('quotation_id', $quotation->id)->where('version_number', 2)->firstOrFail()->status);
    }

    public function test_the_awaiting_filter_uses_the_latest_pack(): void
    {
        [$agent, $waitingQuotation] = $this->pack('alex.waiting@example.com');
        $this->actingAs($agent)->post(route('quotations.esign.link', [$waitingQuotation, ESignPack::query()->where('quotation_id', $waitingQuotation->id)->firstOrFail()]))
            ->assertRedirect();
        [$agent, $plainQuotation] = $this->pack('alex.plain@example.com');
        [$sameAgent, $replacedQuotation, $oldPack] = $this->pack('alex.replaced@example.com');
        $this->actingAs($sameAgent)->post(route('quotations.esign.link', [$replacedQuotation, $oldPack]))->assertRedirect();
        $this->actingAs($sameAgent)->post(route('quotations.esign.store', $replacedQuotation), [
            'ipid_ids' => [InsurerSchemeDocument::query()->where('name', 'Sports IPID')->orderByDesc('id')->value('id')],
        ])->assertRedirect();

        $this->actingAs($agent)->get(route('quotations.index', ['esign' => 'awaiting']))
            ->assertOk()
            ->assertSee('Awaiting E-Signatures')
            ->assertSee(route('quotations.show', $waitingQuotation), false)
            ->assertDontSee(route('quotations.show', $plainQuotation), false)
            ->assertDontSee(route('quotations.show', $replacedQuotation), false);

        $this->actingAs($this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail()))
            ->get(route('quotations.index', ['esign' => 'awaiting']))
            ->assertOk()
            ->assertDontSee('Awaiting E-Signatures')
            ->assertDontSee($waitingQuotation->reference);
    }

    /**
     * @return array{0: User, 1: Quotation, 2: ESignPack}
     */
    private function pack(string $email): array
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $hbr, 'Casey Agent');
        $scheme = InsurerMatrixEntry::query()->create([
            'brand_id' => $hbr->id,
            'product_code' => 'private_car',
            'name' => 'Allianz',
            'insurer_label' => 'Allianz',
            'source_key' => 'hbr:private_car:complete-'.md5($email),
            'contact_emails' => 'workbook@example.com',
            'review_status' => 'pending_review',
            'status' => RecordStatus::Active,
        ]);
        $path = 'insurer-documents/'.$scheme->id.'/3.pdf';
        Storage::disk('local')->put($path, 'IPID-VERSION-3');
        $ipid = InsurerSchemeDocument::query()->create([
            'brand_id' => $hbr->id,
            'insurer_matrix_entry_id' => $scheme->id,
            'product_code' => 'private_car',
            'category' => 'ipid',
            'name' => 'Sports IPID',
            'version' => '3',
            'status' => RecordStatus::Active,
            'uploaded_by' => $agent->id,
            'original_name' => 'Sports IPID.pdf',
            'disk' => 'local',
            'path' => $path,
            'mime' => 'application/pdf',
            'size' => 14,
        ]);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Alex',
            'last_name' => 'Sport',
            'email' => $email,
        ])->assertRedirect();
        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', $email))->firstOrFail();
        $version = $quotation->fresh()->latestVersion;
        $proposal = $version->proposal_data;
        $proposal['motor_risk']['values'] = array_merge($proposal['motor_risk']['values'] ?? [], [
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
        $version->proposal_data = $proposal;
        $version->save();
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
            'ipid_ids' => [$ipid->id],
        ])->assertRedirect();

        return [$agent, $quotation->fresh(), ESignPack::query()->where('quotation_id', $quotation->id)->firstOrFail()];
    }

    private function confirmFacts(ESignPack $pack): ESignPack
    {
        $entry = InsurerMatrixEntry::query()->create([
            'brand_id' => $pack->brand_id,
            'product_code' => 'private_car',
            'name' => 'ERS',
            'insurer_label' => 'ERS',
            'source_key' => 'confirm-'.$pack->id,
            'review_status' => 'pending_review',
            'status' => RecordStatus::Active,
        ]);
        $confirmation = InsurerQuoteConfirmation::query()->firstOrCreate(
            ['quotation_id' => $pack->quotation_id],
            [
                'brand_id' => $pack->brand_id,
                'insurer_matrix_entry_id' => $entry->id,
                'insurer_name' => 'ERS',
                'insurer_premium' => '600.00',
                'ipt' => '0.00',
                'insurer_fees' => '0.00',
                'customer_premium' => '600.00',
                'cover_start_date' => '2026-12-01',
                'terms' => 'Comprehensive terms recorded for the test.',
                'confirmed_by' => $pack->created_by,
                'confirmed_at' => now(),
            ],
        );
        $snapshot = $pack->snapshot;
        $snapshot['facts']['confirmed'] = true;
        $snapshot['facts']['confirmation_id'] = $confirmation->id;
        $snapshot['facts']['insurer'] = 'ERS';
        $snapshot['facts']['premium'] = 'GBP 600.00';
        $pack->snapshot = $snapshot;
        $pack->save();

        return $pack->fresh();
    }

    private function sign(User $agent, Quotation $quotation, ESignPack $pack): string
    {
        $issued = $this->actingAs($agent)->post(route('quotations.esign.link', [$quotation, $pack]));
        $url = (string) $issued->getSession()->get('signing_url');
        $plain = basename(parse_url($url, PHP_URL_PATH) ?: '');
        $this->get($url)->assertOk();
        $this->post(route('esign.sign', ['token' => $plain]), [
            'reviewed_proposal' => '1',
            'reviewed_statement' => '1',
            'reviewed_ipid' => '1',
            'declaration_accepted' => '1',
            'signatory_name' => 'Alex Sport',
            'signature' => base64_encode($this->png(true)),
        ])->assertOk();

        return $plain;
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

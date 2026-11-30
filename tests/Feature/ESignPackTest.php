<?php

namespace Tests\Feature;

use App\Enums\ESignPackStatus;
use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Enums\RecordStatus;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\CustomerAddress;
use App\Models\Document;
use App\Models\ESignPack;
use App\Models\Insurer;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\InsurerSchemeDocument;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Motor\MotorRiskXml;
use App\Services\Underwriting\ESignPackBuilder;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ESignPackTest extends TestCase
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

    public function test_an_all_sport_agent_prepares_a_versioned_draft_pack_without_sending_or_signing(): void
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $hbr, 'Casey Agent');
        $allianz = $this->scheme($hbr, 'Allianz', 'hbr:private_car:allianz-pack');
        $sports = $this->schemeDocument($agent, $allianz, 'ipid', 'private_car', 'Sports IPID', '3', 'IPID-VERSION-3');
        $second = $this->schemeDocument($agent, $allianz, 'ipid', 'private_car', 'Second IPID', '4', 'IPID-VERSION-4');
        $wording = $this->schemeDocument($agent, $allianz, 'wording', 'private_car', 'Policy booklet wording', '1', 'WORDING-ONLY');
        $home = $this->schemeDocument($agent, $allianz, 'ipid', 'home', 'Home IPID', '9', 'HOME-IPID');
        $retired = $this->schemeDocument($agent, $allianz, 'ipid', 'private_car', 'Retired IPID', '2', 'RETIRED-IPID', RecordStatus::Inactive);
        $rivieraScheme = $this->scheme($riviera, 'Riviera Insurer', 'riv:private_car:pack');
        $rivieraIpid = $this->schemeDocument($this->staff('sales-agent', $riviera), $rivieraScheme, 'ipid', 'private_car', 'Riviera IPID', '1', 'RIVIERA-IPID');

        $quotation = $this->quotation($agent, 'Alex', 'Sport', 'alex.pack@example.com');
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
        ], [[
            'name' => 'Jordan Sport',
            'date_of_birth' => '1994-06-02',
        ]]);
        CustomerAddress::query()->create([
            'customer_id' => $quotation->customer_id,
            'type' => 'home',
            'line_1' => '1 Stadium Road',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country' => 'United Kingdom',
            'is_primary' => true,
        ]);
        $this->quote($quotation, 'fixture', '9876.54', 'Fixture Insurer');

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Send Quotation for Acceptance');
        $this->actingAs($this->staff('sales-agent', $riviera))
            ->get(route('quotations.show', $this->quotation($this->staff('sales-agent', $riviera), 'River', 'Client', 'river.pack@example.com')))
            ->assertOk()
            ->assertDontSee('Send Quotation for Acceptance');

        $documents = Document::query()->count();
        $preview = $this->actingAs($agent)->get(route('quotations.esign.show', $quotation));
        $preview->assertOk()
            ->assertSee('Prepare E-Sign Pack')
            ->assertSee('Alex Sport')
            ->assertSee('alex.pack@example.com')
            ->assertSee($quotation->customer->reference)
            ->assertSee($quotation->reference)
            ->assertSee('Proposal Information — Not Confirmation of Cover')
            ->assertSee('Premium: not confirmed')
            ->assertSee('Insurer: not confirmed')
            ->assertSee('Footballer')
            ->assertSee('Arsenal')
            ->assertSee('AB12CDE')
            ->assertSee('1 Stadium Road')
            ->assertSee('Any accidents, claims or losses in the past five years?: No')
            ->assertSee('Jordan Sport')
            ->assertSee('Sports IPID')
            ->assertSee('version 3')
            ->assertSee('Second IPID')
            ->assertSee('version 4')
            ->assertSee('I confirm that I have reviewed the Quotation Proposal, Statement of Fact and Insurance Product Information Document provided to me.')
            ->assertSee('This declaration is not approved for production use.')
            ->assertSee('No signature is collected on this draft.')
            ->assertSee('Preview Pack')
            ->assertSee('Save Draft Pack')
            ->assertDontSee('9876.54')
            ->assertDontSee('Fixture Insurer')
            ->assertDontSee('Policy booklet wording')
            ->assertDontSee('Home IPID')
            ->assertDontSee('Retired IPID')
            ->assertDontSee('Riviera IPID')
            ->assertDontSee('Send pack')
            ->assertDontSee('/storage/');
        $this->assertStringContainsString('name="ipid_ids[]" value="'.$sports->id.'"', $preview->getContent());
        $this->assertStringNotContainsString('name="ipid_ids[]" value="'.$sports->id.'" checked', $preview->getContent());
        $this->assertSame(0, ESignPack::query()->count());
        $this->assertSame($documents, Document::query()->count());

        $this->quote($quotation, 'uat', '150.00', 'Quoted Insurer', true);
        $confirmed = $this->actingAs($agent)->get(route('quotations.esign.show', $quotation));
        $confirmed->assertOk()
            ->assertSee('Quotation acceptance')
            ->assertSee('Premium: GBP 150.00')
            ->assertSee('Insurer: Quoted Insurer')
            ->assertSee('does not put cover in force')
            ->assertDontSee('9876.54')
            ->assertDontSee('Fixture Insurer')
            ->assertDontSee('Insurer: not confirmed');

        foreach ([$wording, $home, $retired, $rivieraIpid] as $rejected) {
            $this->actingAs($agent)->post(route('quotations.esign.store', $quotation), [
                'ipid_ids' => [$rejected->id],
            ])->assertSessionHasErrors('ipid_ids');
        }
        $this->assertSame(0, ESignPack::query()->count());

        $sparse = $this->quotation($agent, 'No', 'Team', 'noteam.pack@example.com');
        $this->risk($sparse, [
            'date_of_birth' => '1992-04-01',
            'sporting_profession' => 'Footballer',
            'make' => 'Ford',
            'model' => 'Focus',
            'registration' => 'AB12CDE',
            'vehicle_value' => '12000',
        ]);
        $this->actingAs($agent)->get(route('quotations.esign.show', $sparse))
            ->assertOk()
            ->assertSee('Team / club: Not recorded')
            ->assertSee('Claims')
            ->assertSee('Customer address')
            ->assertSee('The pack is incomplete.')
            ->assertDontSee('playing for');
        $this->actingAs($agent)->post(route('quotations.esign.store', $sparse))->assertRedirect();
        $incomplete = ESignPack::query()->where('quotation_id', $sparse->id)->firstOrFail();
        $this->assertFalse($incomplete->snapshot['complete']);
        $this->assertContains('Claims', $incomplete->snapshot['missing']);
        $this->assertSame('Not recorded', $incomplete->snapshot['answers']['Team / club'] ?? null);

        $proposal = $quotation->fresh()->latestVersion->proposal_data;
        $options = $quotation->fresh()->latestVersion->options()->count();
        $this->actingAs($agent)->post(route('quotations.esign.store', $quotation), [
            'ipid_ids' => [$sports->id, $second->id],
        ])->assertRedirect(route('quotations.esign.show', $quotation))
            ->assertSessionHas('status');

        $pack = ESignPack::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame(ESignPackStatus::ReadyForSigning, $pack->status);
        $this->assertSame(1, $pack->version_number);
        $this->assertSame($quotation->reference.'-ESIGN-1', $pack->reference);
        $this->assertSame($agent->id, $pack->created_by);
        $this->assertSame($quotation->customer_id, $pack->customer_id);
        $this->assertNotNull($pack->created_at);
        $this->assertTrue($pack->snapshot['complete']);
        $this->assertFalse($pack->snapshot['declaration_approved']);
        $this->assertSame(
            hash('sha256', (string) config('underwriters.esign_quotation_acceptance.wording')),
            $pack->snapshot['declaration_hash'],
        );
        $this->assertSame('2026-11-18-quotation-acceptance', $pack->snapshot['declaration_version']);
        $this->assertSame('Footballer', $pack->snapshot['answers']['Sporting profession']);
        $this->assertSame('No', $pack->snapshot['answers']['Any accidents, claims or losses in the past five years?']);
        $this->assertSame(['Sports IPID', 'Second IPID'], collect($pack->snapshot['ipids'])->pluck('name')->all());
        $this->assertSame(['3', '4'], collect($pack->snapshot['ipids'])->pluck('version')->all());
        $this->assertSame($proposal, $quotation->fresh()->latestVersion->proposal_data);
        $this->assertSame($options, $quotation->fresh()->latestVersion->options()->count());

        $letter = Document::query()->findOrFail($pack->document_ids[0]);
        $statement = Document::query()->findOrFail($pack->document_ids[1]);
        $letterFile = Storage::disk('local')->get($letter->path);
        $statementFile = Storage::disk('local')->get($statement->path);
        $this->assertStringStartsWith('%PDF', $letterFile);
        $this->assertStringContainsString('Footballer', $letterFile);
        $this->assertStringContainsString('Insurer: Quoted Insurer', $letterFile);
        $this->assertStringContainsString('does not put cover in force', $letterFile);
        $this->assertStringNotContainsString('Insurer: not confirmed', $letterFile);
        $this->assertStringNotContainsString('9876.54', $letterFile);
        $this->assertStringContainsString('Jordan Sport', $statementFile);
        $this->assertStringContainsString('that signing does not put cover in force', $statementFile);
        $download = $this->actingAs($agent)->get(route('documents.download', $statement));
        $download->assertOk();
        $this->assertStringStartsWith('%PDF', $download->streamedContent());
        $this->assertStringContainsString('1 Stadium Road', $download->streamedContent());

        Storage::disk('local')->put($sports->path, 'IPID-VERSION-CHANGED');
        $copy = Document::query()->findOrFail($pack->snapshot['ipids'][0]['document_id']);
        $this->assertStringContainsString('IPID-VERSION-3', Storage::disk('local')->get($copy->path));
        $this->assertStringNotContainsString('IPID-VERSION-CHANGED', Storage::disk('local')->get($copy->path));

        $this->risk($quotation, ['vehicle_value' => '15000']);
        $this->actingAs($agent)->get(route('quotations.esign.show', $quotation))
            ->assertSee('This document pack may be outdated.')
            ->assertSee('15,000.00');
        $this->travel(1)->seconds();
        $this->actingAs($agent)->post(route('quotations.esign.store', $quotation), [
            'ipid_ids' => [$sports->id, $second->id],
        ])->assertRedirect();
        $packs = ESignPack::query()->where('quotation_id', $quotation->id)->orderBy('version_number')->get();
        $this->assertCount(2, $packs);
        $this->assertSame(2, $packs[1]->version_number);
        $this->assertSame('12000', $packs[0]->snapshot['proposal']['motor_risk']['values']['vehicle_value']);
        $this->assertSame('15000', $packs[1]->snapshot['proposal']['motor_risk']['values']['vehicle_value']);
        $this->assertNotSame($packs[0]->document_ids, $packs[1]->document_ids);
        $this->assertStringContainsString('12,000.00', Storage::disk('local')->get(Document::query()->findOrFail($packs[0]->document_ids[0])->path));

        $rating = app(MotorRiskXml::class)->build($quotation->fresh()->latestVersion->proposal_data['motor_risk']['values']);
        $this->assertStringNotContainsString('ESIGN', $rating['xml']);
        $this->assertStringNotContainsString('Quoted Insurer', $rating['xml']);
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('email_messages')->count());
        $this->assertArrayNotHasKey('signed_at', $pack->fresh()->snapshot);
    }

    public function test_pack_access_stays_with_the_brand_and_samples_stay_in_testing(): void
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $hbr, 'Casey Agent');
        $reviewer = $this->staff('renewals-agent', $hbr, 'Review Manager');
        $quotation = $this->quotation($agent, 'Alex', 'Sport', 'alex.access@example.com');
        $home = Product::query()->where('code', 'home')->firstOrFail();
        $originalProduct = $quotation->product_id;
        $quotation->product_id = $home->id;
        $quotation->save();
        $this->actingAs($agent)->get(route('quotations.esign.show', $quotation))->assertNotFound();
        $quotation->product_id = $originalProduct;
        $quotation->save();

        auth()->logout();
        $this->get(route('quotations.esign.show', $quotation))->assertRedirect(route('login'));
        $this->actingAs($reviewer)->get(route('quotations.esign.show', $quotation))
            ->assertOk()
            ->assertSee('Prepare E-Sign Pack')
            ->assertDontSee('Save Draft Pack');
        $this->actingAs($reviewer)->post(route('quotations.esign.store', $quotation))->assertForbidden();
        $this->actingAs($this->staff('sales-agent', $riviera))
            ->get(route('quotations.esign.show', $quotation))
            ->assertNotFound();

        $this->actingAs($agent)->post(route('quotations.esign.store', $quotation), [
            'include_sample' => '1',
        ])->assertRedirect();
        $sample = ESignPack::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertTrue($sample->snapshot['sample']);
        $this->assertFalse($sample->snapshot['complete']);
        $this->assertSame(ESignPackStatus::Draft, $sample->status);
        $sampleDocument = Document::query()->where('name', 'SAMPLE IPID — not for customers')->firstOrFail();
        $sampleFile = Storage::disk('local')->get($sampleDocument->path);
        $this->assertStringContainsString('SAMPLE', $sampleFile);
        $this->assertStringContainsString('NOT FOR CUSTOMERS', $sampleFile);
        $this->actingAs($this->staff('sales-agent', $riviera))
            ->get(route('documents.download', $sampleDocument))
            ->assertNotFound();

        $this->app->instance('env', 'production');
        $builder = app(ESignPackBuilder::class);
        $this->assertFalse($builder->sampleAllowed());
        $this->assertFalse($builder->present($quotation->fresh())['sample_allowed']);

        try {
            $builder->save($quotation->fresh(), $agent, [], true);
            $this->fail('A sample document was accepted outside local testing.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('include_sample', $exception->errors());
        }

        $this->assertSame(1, ESignPack::query()->withoutGlobalScopes()->where('quotation_id', $quotation->id)->count());
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('email_messages')->count());
    }

    public function test_send_for_esign_prepares_the_proposal_statement_and_local_test_ipid(): void
    {
        Mail::fake();
        $agent = $this->staff('sales-agent', Brand::query()->where('code', 'HBR')->firstOrFail(), 'Alex Agent');
        $quotation = $this->quotation($agent, 'Joe', 'Drein', 'joe.drein@bespokehub.co.uk');
        $this->risk($quotation, [
            'registration' => 'AB12CDE',
            'make' => 'FI',
            'model' => '500',
            'vehicle_lookup_snapshot' => json_encode(['make' => 'Fiat', 'model' => '500']),
            'address_line_1' => '25 St. Andrews Road',
            'city' => 'Paignton',
            'postcode' => 'TQ4 6HA',
            'cover_type' => 'comprehensive',
            'inception_date' => '2026-12-01',
            'date_of_birth' => '1990-01-01',
            'occupation' => 'Athlete',
            'claims' => 'no',
            'convictions' => 'no',
        ]);
        $this->assertSame(0, CustomerAddress::query()->where('customer_id', $quotation->customer_id)->count());

        $page = $this->actingAs($agent)->get(route('quotations.show', $quotation));
        $page->assertOk()
            ->assertSee('data-open="esign-request"', false)
            ->assertSee('value="joe.drein@bespokehub.co.uk"', false)
            ->assertSee('Quotation Proposal')
            ->assertSee('Statement of Fact')
            ->assertSee('Test IPID')
            ->assertSee('Preview Email')
            ->assertSee('Fiat')
            ->assertDontSee('Customer address');

        $this->actingAs($agent)->post(route('quotations.esign.request', $quotation), [
            'recipient_email' => 'broker.desk@example.com',
            'email_subject' => 'Please review your All Sport documents',
            'email_body' => "Hi Joe,\n\n[The secure link is added when this request is sent.]",
        ])->assertRedirect(route('quotations.show', $quotation));

        $pack = ESignPack::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame('broker.desk@example.com', $pack->snapshot['recipient_email']);
        $this->assertFalse($pack->snapshot['complete']);
        $this->assertTrue($pack->snapshot['sample']);
        $this->assertCount(3, $pack->document_ids);
        $this->assertSame('joe.drein@bespokehub.co.uk', $quotation->customer->fresh()->email);

        $files = Document::query()->whereIn('id', $pack->document_ids)->get()->mapWithKeys(
            fn (Document $document): array => [$document->name => Storage::disk('local')->get($document->path)],
        );
        $proposal = $files->first(fn (string $contents, string $name): bool => str_starts_with($name, 'Quotation Proposal'));
        $statement = $files->first(fn (string $contents, string $name): bool => str_starts_with($name, 'Statement of Fact'));
        $ipid = $files['Test IPID'] ?? '';
        $this->assertIsString($proposal);
        $this->assertStringStartsWith('%PDF', $proposal);
        $this->assertStringContainsString('Fiat', $proposal);
        $this->assertStringContainsString('25 St. Andrews Road', $proposal);
        $this->assertStringContainsString('not confirmed', $proposal);
        $this->assertStringContainsString('Fiat', $statement);
        $this->assertStringContainsString('Make: Fiat', $statement);
        $this->assertStringNotContainsString('vehicle_lookup_snapshot', $statement);
        $this->assertStringContainsString('Test IPID', $ipid);
        $this->assertStringContainsString('This is a placeholder for development.', $ipid);
        $this->assertTrue(Activity::query()->where('description', 'E-sign recipient changed from joe.drein@bespokehub.co.uk to broker.desk@example.com.')->exists());
        Mail::assertNothingSent();

        $this->app->instance('env', 'production');
        $second = app(ESignPackBuilder::class)->prepareRequest(
            $quotation->fresh(),
            $agent,
            'joe.drein@bespokehub.co.uk',
            'Please review your All Sport documents',
            'Hi Joe',
        );
        $this->assertSame(1, Document::query()->where('name', 'Test IPID')->count());
        $this->assertCount(2, $second->document_ids);
        $this->assertFalse($second->snapshot['sample']);
    }

    private function quotation(User $agent, string $first, string $last, string $email): Quotation
    {
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
        ])->assertRedirect();

        return Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', $email))->firstOrFail();
    }

    /**
     * @param  array<string, string>  $values
     * @param  list<array<string, string>>  $drivers
     */
    private function risk(Quotation $quotation, array $values, array $drivers = []): void
    {
        $version = $quotation->fresh()->latestVersion;
        $proposal = $version->proposal_data;
        $proposal['motor_risk']['values'] = array_merge($proposal['motor_risk']['values'] ?? [], $values);

        if ($drivers !== []) {
            $proposal['motor_risk']['additional_drivers'] = $drivers;
        }

        $version->proposal_data = $proposal;
        $version->save();
    }

    private function quote(Quotation $quotation, string $source, string $premium, string $insurer, bool $replace = false): void
    {
        if ($replace) {
            InsurerQuoteSelection::query()->where('quotation_id', $quotation->id)->update(['superseded_at' => now()]);
        }

        $version = $quotation->fresh()->latestVersion;
        $option = InsurerQuoteOption::query()->create([
            'quote_version_id' => $version->id,
            'insurer_id' => Insurer::query()->firstOrFail()->id,
            'status' => QuoteStatus::Quoted,
            'outcome' => InsurerOutcome::Quoted,
            'result_source' => $source,
            'gross_premium' => $premium,
            'total' => $premium,
            'quoted_at' => now(),
        ]);
        InsurerQuoteSelection::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $version->id,
            'insurer_quote_option_id' => $option->id,
            'insurer_name' => $insurer,
            'annual_premium' => $premium,
            'snapshot' => [],
            'selected_at' => now(),
        ]);
    }

    private function scheme(Brand $brand, string $name, string $sourceKey): InsurerMatrixEntry
    {
        return InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => $name,
            'insurer_label' => $name,
            'source_key' => $sourceKey,
            'contact_emails' => 'workbook@example.com',
            'review_status' => 'pending_review',
            'status' => RecordStatus::Active,
        ]);
    }

    private function schemeDocument(User $agent, InsurerMatrixEntry $entry, string $category, string $product, string $name, string $version, string $contents, RecordStatus $status = RecordStatus::Active): InsurerSchemeDocument
    {
        $path = 'insurer-documents/'.$entry->brand_id.'/'.$name.'.pdf';
        Storage::disk('local')->put($path, $contents);

        return InsurerSchemeDocument::query()->create([
            'brand_id' => $entry->brand_id,
            'insurer_matrix_entry_id' => $entry->id,
            'product_code' => $product,
            'category' => $category,
            'name' => $name,
            'version' => $version,
            'status' => $status,
            'uploaded_by' => $agent->id,
            'original_name' => $name.'.pdf',
            'disk' => 'local',
            'path' => $path,
            'mime' => 'application/pdf',
            'size' => strlen($contents),
        ]);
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

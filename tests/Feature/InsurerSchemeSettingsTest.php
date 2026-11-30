<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Document;
use App\Models\Insurer;
use App\Models\InsurerMatrixAudit;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteRecipient;
use App\Models\InsurerSchemeDocument;
use App\Models\InsurerShortlistItem;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InsurerSchemeSettingsTest extends TestCase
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

    public function test_a_scheme_can_hold_several_brand_specific_quote_addresses(): void
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $hbr);
        $agent = $this->staff('sales-agent', $hbr);
        $rivieraManager = $this->staff('sales-manager', $riviera);
        $before = Insurer::query()->count();
        $entry = $this->scheme($hbr, 'hbr:private_car:allianz-mail', 'workbook@allianz.example');
        $rivieraScheme = $this->scheme($riviera, 'riv:private_car:allianz-mail', 'riviera-workbook@allianz.example');

        $this->actingAs($manager)->post(route('underwriters.matrix.quote-emails.store', $entry), [
            'name' => 'Sports underwriter',
            'email' => 'sports@allianz.example',
        ])->assertRedirect();
        $this->actingAs($manager)->post(route('underwriters.matrix.quote-emails.store', $entry), [
            'email' => 'desk@allianz.example',
        ])->assertRedirect();
        $this->actingAs($manager)->from(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'contacts']))
            ->post(route('underwriters.matrix.quote-emails.store', $entry), [
                'email' => 'not-an-email',
            ])->assertSessionHasErrors('email');

        $this->actingAs($rivieraManager)->post(route('underwriters.matrix.quote-emails.store', $rivieraScheme), [
            'name' => 'Riviera underwriter',
            'email' => 'riviera@allianz.example',
        ])->assertRedirect();

        $this->assertSame($before, Insurer::query()->count());
        $this->assertSame('workbook@allianz.example', $entry->fresh()->contact_emails);
        $this->assertSame(2, InsurerQuoteRecipient::withoutGlobalScopes()->where('insurer_matrix_entry_id', $entry->id)->count());
        $this->assertSame(0, InsurerQuoteRecipient::withoutGlobalScopes()->where('email', 'not-an-email')->count());

        $this->actingAs($manager)->get(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'contacts']))
            ->assertOk()
            ->assertSee('sports@allianz.example')
            ->assertSee('Sports underwriter')
            ->assertSee('desk@allianz.example')
            ->assertSee('Add quote email')
            ->assertDontSee('riviera@allianz.example');
        $this->actingAs($agent)->get(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'contacts']))
            ->assertOk()
            ->assertSee('sports@allianz.example')
            ->assertSee('desk@allianz.example')
            ->assertDontSee('Add quote email')
            ->assertDontSee('riviera@allianz.example');
        $this->actingAs($agent)->post(route('underwriters.matrix.quote-emails.store', $entry), [
            'email' => 'agent@allianz.example',
        ])->assertForbidden();
        $this->actingAs($manager)->get(route('underwriters.matrix.show', $rivieraScheme))->assertNotFound();

        $sports = InsurerQuoteRecipient::withoutGlobalScopes()->where('email', 'sports@allianz.example')->firstOrFail();
        $this->actingAs($manager)->post(route('underwriters.matrix.quote-emails.status', [$entry, $sports]), [
            'status' => 'inactive',
        ])->assertRedirect();
        $this->actingAs($agent)->get(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'contacts']))
            ->assertOk()
            ->assertDontSee('sports@allianz.example')
            ->assertSee('desk@allianz.example');
        $this->actingAs($manager)->get(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'contacts']))
            ->assertOk()
            ->assertSee('sports@allianz.example')
            ->assertSee('Save quote email')
            ->assertSee('Remove quote email')
            ->assertSee("confirm('Remove this quote email address?')", false);

        $this->actingAs($manager)->put(route('underwriters.matrix.quote-emails.update', [$entry, $sports]), [
            'name' => 'Allianz sports desk',
            'email' => 'sports-desk@allianz.example',
        ])->assertRedirect();
        $this->actingAs($manager)->from(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'contacts']))
            ->put(route('underwriters.matrix.quote-emails.update', [$entry, $sports]), [
                'email' => 'not-an-email',
            ])->assertSessionHasErrors('email');
        $this->assertSame('sports-desk@allianz.example', $sports->fresh()->email);
        $this->assertSame('Allianz sports desk', $sports->fresh()->name);

        $this->actingAs($agent)->put(route('underwriters.matrix.quote-emails.update', [$entry, $sports]), [
            'email' => 'agent@allianz.example',
        ])->assertForbidden();
        $this->actingAs($agent)->delete(route('underwriters.matrix.quote-emails.destroy', [$entry, $sports]))->assertForbidden();
        $this->actingAs($rivieraManager)->put(route('underwriters.matrix.quote-emails.update', [$entry, $sports]), [
            'email' => 'riviera-edit@allianz.example',
        ])->assertNotFound();

        $desk = InsurerQuoteRecipient::withoutGlobalScopes()->where('email', 'desk@allianz.example')->firstOrFail();
        $this->actingAs($manager)->delete(route('underwriters.matrix.quote-emails.destroy', [$entry, $desk]))->assertRedirect();
        $this->assertNull(InsurerQuoteRecipient::withoutGlobalScopes()->where('email', 'desk@allianz.example')->first());
        $this->assertSame(1, InsurerQuoteRecipient::withoutGlobalScopes()->where('insurer_matrix_entry_id', $entry->id)->count());
        $this->actingAs($agent)->get(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'contacts']))
            ->assertOk()
            ->assertDontSee('desk@allianz.example')
            ->assertDontSee('Save quote email')
            ->assertDontSee('Remove quote email');
    }

    public function test_documents_can_be_selected_for_one_product_and_deactivation_keeps_history(): void
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $hbr);
        $agent = $this->staff('sales-agent', $hbr);
        $entry = $this->scheme($hbr, 'hbr:private_car:allianz-docs', 'workbook@allianz.example');
        $other = $this->scheme($riviera, 'riv:private_car:allianz-docs', 'riviera@allianz.example');

        $sports = $this->upload($manager, $entry, 'Sports IPID', 'ipid', 'private_car');
        $standard = $this->upload($manager, $entry, 'Standard IPID', 'ipid', 'private_car');
        $home = $this->upload($manager, $entry, 'Home IPID', 'ipid', 'home');
        $this->upload($manager, $entry, 'Private car wording', 'wording', 'private_car');
        $this->upload($manager, $entry, 'Sports wording', 'wording', 'private_car');
        $this->upload($manager, $entry, 'Scheme terms', 'terms', 'private_car');
        $this->upload($manager, $entry, 'Statement of Fact', 'statement_of_fact', 'private_car');
        $this->upload($manager, $entry, 'Claims guide', 'other', 'private_car');
        $rivieraManager = $this->staff('sales-manager', $riviera);
        $foreign = $this->upload($rivieraManager, $other, 'Riviera IPID', 'ipid', 'private_car');

        $this->assertSame(2, InsurerSchemeDocument::withoutGlobalScopes()->where('insurer_matrix_entry_id', $entry->id)->where('category', 'ipid')->where('product_code', 'private_car')->count());
        $this->assertSame(2, InsurerSchemeDocument::withoutGlobalScopes()->where('insurer_matrix_entry_id', $entry->id)->where('category', 'wording')->count());

        $this->actingAs($agent)->get(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'documents']))
            ->assertOk()
            ->assertSee('Sports IPID')
            ->assertSee('Standard IPID')
            ->assertSee('Home IPID')
            ->assertSee('Sports wording')
            ->assertSee('Scheme terms')
            ->assertSee('Terms and conditions')
            ->assertSee('Statement of Fact')
            ->assertSee('Statement of Fact template')
            ->assertSee('Claims guide')
            ->assertDontSee('Upload document')
            ->assertDontSee('Save document')
            ->assertDontSee('Deactivate document')
            ->assertDontSee('Riviera IPID');
        $this->actingAs($agent)->post(route('underwriters.matrix.documents.store', $entry), [
            'name' => 'Agent upload',
            'category' => 'ipid',
            'file' => UploadedFile::fake()->create('agent.pdf', 10, 'application/pdf'),
        ])->assertForbidden();
        $this->actingAs($agent)->put(route('underwriters.matrix.documents.update', [$entry, $sports]), [
            'name' => 'Agent edit',
            'category' => 'ipid',
            'product_code' => 'private_car',
        ])->assertForbidden();
        $this->actingAs($agent)->post(route('underwriters.matrix.documents.status', [$entry, $sports]), [
            'status' => 'inactive',
        ])->assertForbidden();
        $this->assertSame('Sports IPID', $sports->fresh()->name);
        $this->assertSame('active', $sports->fresh()->status->value);
        $this->actingAs($agent)->get(route('underwriters.matrix.documents.download', [$entry, $sports]))->assertOk();
        $this->actingAs($agent)->get(route('underwriters.matrix.documents.download', [$other, $foreign]))->assertNotFound();

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Alex',
            'last_name' => 'Sport',
            'email' => 'alex.sport.docs@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('brand_id', $hbr->id)->firstOrFail();

        $this->actingAs($agent)->post(route('underwriters.matrix.documents.choose', $entry), [
            'reference' => $quotation->reference,
            'document_ids' => [$sports->id],
        ])->assertRedirect();
        $this->actingAs($agent)->from(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'documents']))
            ->post(route('underwriters.matrix.documents.choose', $entry), [
                'reference' => $quotation->reference,
                'document_ids' => [$home->id],
            ])->assertSessionHasErrors('document_ids');

        $this->assertSame(1, Document::query()->count());
        $issued = Document::query()->firstOrFail();
        $this->assertSame('Sports IPID (version 1)', $issued->name);
        $this->assertSame($quotation->id, $issued->quotation_id);
        $this->assertSame('local', $issued->disk);
        Storage::disk('local')->assertExists($sports->path);
        Storage::disk('local')->assertExists($issued->path);
        $this->assertNotSame($sports->path, $issued->path);

        $storedPath = $sports->path;
        $originalName = $sports->original_name;
        $this->actingAs($manager)->put(route('underwriters.matrix.documents.update', [$entry, $sports]), [
            'name' => 'Sports IPID 2026',
            'category' => 'ipid',
            'product_code' => 'private_car',
            'version' => '2',
            'effective_on' => '2026-12-01',
        ])->assertRedirect();
        $this->actingAs($manager)->from(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'documents']))
            ->put(route('underwriters.matrix.documents.update', [$entry, $sports]), [
                'name' => 'Sports IPID 2026',
                'category' => 'not-a-category',
            ])->assertSessionHasErrors('category');
        $sports->refresh();
        $this->assertSame('Sports IPID 2026', $sports->name);
        $this->assertSame('ipid', $sports->category);
        $this->assertSame('2', $sports->version);
        $this->assertSame('2026-12-01', $sports->effective_on?->toDateString());
        $this->assertSame($storedPath, $sports->path);
        $this->assertSame($originalName, $sports->original_name);
        $this->assertSame('active', $sports->status->value);
        $this->assertSame('Sports IPID (version 1)', $issued->fresh()->name);
        Storage::disk('local')->assertExists($storedPath);
        $this->assertTrue(InsurerMatrixAudit::withoutGlobalScopes()->where('insurer_matrix_entry_id', $entry->id)->where('action', 'document_updated')->exists());

        $this->actingAs($rivieraManager)->put(route('underwriters.matrix.documents.update', [$entry, $sports]), [
            'name' => 'Riviera edit',
            'category' => 'ipid',
        ])->assertNotFound();
        $sibling = $this->scheme($hbr, 'hbr:private_car:allianz-docs-sibling', 'sibling@allianz.example');
        $this->actingAs($manager)->put(route('underwriters.matrix.documents.update', [$sibling, $sports]), [
            'name' => 'Moved IPID',
            'category' => 'ipid',
        ])->assertNotFound();
        $this->assertSame('Sports IPID 2026', $sports->fresh()->name);

        $this->actingAs($manager)->get(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'documents']))
            ->assertOk()
            ->assertSee('Save document')
            ->assertSee('Deactivate document')
            ->assertSee('Sports IPID 2026');

        $this->actingAs($manager)->post(route('underwriters.matrix.documents.status', [$entry, $sports]), [
            'status' => 'inactive',
        ])->assertRedirect();

        $this->assertSame(1, Document::query()->count());
        Storage::disk('local')->assertExists($sports->fresh()->path);
        $this->actingAs($agent)->from(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'documents']))
            ->post(route('underwriters.matrix.documents.choose', $entry), [
                'reference' => $quotation->reference,
                'document_ids' => [$sports->id],
            ])->assertSessionHasErrors('document_ids');
        $this->assertSame(1, Document::query()->count());
        $this->actingAs($agent)->get(route('documents.download', $issued))->assertOk();
        $this->actingAs($agent)->get(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'documents']))
            ->assertOk()
            ->assertDontSee('Sports IPID')
            ->assertSee('Standard IPID');
        $this->actingAs($agent)->get(route('underwriters.matrix.documents.download', [$entry, $sports]))->assertForbidden();
        $this->actingAs($manager)->get(route('underwriters.matrix.documents.download', [$entry, $sports]))->assertOk();
        $this->actingAs($manager)->post(route('underwriters.matrix.documents.status', [$entry, $sports]), [
            'status' => 'active',
        ])->assertRedirect();
        $this->assertSame('active', $sports->fresh()->status->value);
        $this->assertTrue(InsurerSchemeDocument::query()->whereKey($standard->id)->where('status', 'active')->exists());
    }

    public function test_an_all_sport_agent_selects_active_scheme_documents_for_a_quotation(): void
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $hbr);
        $agent = $this->staff('sales-agent', $hbr);
        $rivieraAgent = $this->staff('sales-agent', $riviera);
        $entry = $this->scheme($hbr, 'hbr:private_car:allianz-selection', 'workbook@allianz.example');
        $wordingScheme = $this->scheme($hbr, 'hbr:private_car:allianz-wording', 'wording@allianz.example');
        $dormant = $this->scheme($hbr, 'hbr:private_car:allianz-dormant', 'dormant@allianz.example');
        $foreignScheme = $this->scheme($riviera, 'riv:private_car:allianz-selection', 'riviera@allianz.example');

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Alex',
            'last_name' => 'Sport',
            'email' => 'alex.sport.selection@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('brand_id', $hbr->id)->firstOrFail();

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('No active insurer documents are available for All Sport Private Car.')
            ->assertDontSee('Save selected documents');
        $this->assertSame(0, Document::query()->count());

        $this->actingAs($manager)->post(route('underwriters.matrix.status', $entry), ['status' => 'active'])->assertRedirect();
        $this->actingAs($manager)->post(route('underwriters.matrix.status', $wordingScheme), ['status' => 'active'])->assertRedirect();
        $this->actingAs($this->staff('sales-manager', $riviera))->post(route('underwriters.matrix.status', $foreignScheme), ['status' => 'active'])->assertRedirect();
        $sports = $this->upload($manager, $entry, 'Sports IPID', 'ipid', 'private_car');
        $standard = $this->upload($manager, $entry, 'Standard IPID', 'ipid', 'private_car');
        $home = $this->upload($manager, $entry, 'Home IPID', 'ipid', 'home');
        $retired = $this->upload($manager, $entry, 'Retired IPID', 'ipid', 'private_car');
        $wording = $this->upload($manager, $wordingScheme, 'Sports wording', 'wording', 'private_car');
        $dormantDocument = $this->upload($manager, $dormant, 'Dormant wording', 'wording', 'private_car');
        $foreign = $this->upload($this->staff('sales-manager', $riviera), $foreignScheme, 'Riviera IPID', 'ipid', 'private_car');
        $sports->forceFill(['version' => '3'])->save();
        $standard->forceFill(['version' => '4'])->save();
        $retired->forceFill(['status' => 'inactive'])->save();

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('Send List');
        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Sports IPID')
            ->assertSee('version 3')
            ->assertSee('Standard IPID')
            ->assertSee('version 4')
            ->assertSee('Sports wording')
            ->assertSee('IPID')
            ->assertSee('Policy wording')
            ->assertDontSee('Home IPID')
            ->assertDontSee('Retired IPID')
            ->assertDontSee('Dormant wording')
            ->assertDontSee('Riviera IPID')
            ->assertDontSee('No active insurer documents are available for All Sport Private Car.')
            ->assertSee('Save selected documents');
        $this->assertSame(0, Document::query()->count());

        $this->actingAs($agent)->from(route('quotations.show', $quotation))
            ->post(route('quotations.insurer-documents.store', $quotation), [])
            ->assertSessionHasErrors(['document_ids' => 'Select at least one insurer document.']);
        $this->actingAs($agent)->post(route('quotations.insurer-documents.store', $quotation), [
            'document_ids' => [$sports->id],
        ])->assertRedirect();

        $this->assertSame(1, Document::query()->count());
        $issued = Document::query()->firstOrFail();
        $this->assertSame('Sports IPID (version 3)', $issued->name);
        $this->assertSame($quotation->id, $issued->quotation_id);
        $this->assertNotSame($sports->path, $issued->path);
        Storage::disk('local')->assertExists($issued->path);
        $this->assertFalse(Document::query()->where('name', 'like', 'Standard IPID%')->exists());

        foreach ([$home, $retired, $dormantDocument, $foreign] as $rejected) {
            $this->actingAs($agent)->from(route('quotations.show', $quotation))
                ->post(route('quotations.insurer-documents.store', $quotation), [
                    'document_ids' => [$rejected->id],
                ])->assertSessionHasErrors(['document_ids' => 'Choose an active document for this All Sport Private Car quotation.']);
        }
        $this->assertSame(1, Document::query()->count());

        $this->actingAs($agent)->post(route('quotations.insurer-documents.store', $quotation), [
            'document_ids' => [$wording->id],
        ])->assertRedirect();
        $this->assertSame(2, Document::query()->count());
        $this->assertTrue(Document::query()->where('name', 'Sports wording (version 1)')->exists());

        $issuedPath = $issued->path;
        $this->actingAs($manager)->put(route('underwriters.matrix.documents.update', [$entry, $sports]), [
            'name' => 'Renamed IPID',
            'category' => 'ipid',
            'product_code' => 'private_car',
            'version' => '9',
            'effective_on' => '2026-12-01',
        ])->assertRedirect();
        $this->actingAs($manager)->post(route('underwriters.matrix.documents.status', [$entry, $sports]), [
            'status' => 'inactive',
        ])->assertRedirect();

        $issued->refresh();
        $this->assertSame('Sports IPID (version 3)', $issued->name);
        $this->assertSame($issuedPath, $issued->path);
        Storage::disk('local')->assertExists($issued->path);
        Storage::disk('local')->assertExists($sports->fresh()->path);
        $this->actingAs($agent)->get(route('documents.download', $issued))->assertOk();
        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Sports IPID (version 3)')
            ->assertDontSee('version 9');
        $item = InsurerShortlistItem::query()->where('quotation_id', $quotation->id)->where('insurer_matrix_entry_id', $entry->id)->firstOrFail();
        $this->assertSame('send_list', $item->placement);
        $this->assertSame('active', $entry->fresh()->status->value);
        $this->assertSame(0, $quotation->fresh()->latestVersion->options()->count());

        $this->actingAs($rivieraAgent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Rae',
            'last_name' => 'River',
            'email' => 'rae.river.selection@example.com',
        ])->assertRedirect();
        $rivieraQuotation = Quotation::query()->where('brand_id', $riviera->id)->firstOrFail();
        $this->actingAs($rivieraAgent)->get(route('quotations.show', $rivieraQuotation))
            ->assertOk()
            ->assertDontSee('Save selected documents')
            ->assertDontSee('No active insurer documents are available for All Sport Private Car.');
        $this->actingAs($rivieraAgent)->post(route('quotations.insurer-documents.store', $quotation), [
            'document_ids' => [$standard->id],
        ])->assertNotFound();
    }

    public function test_configuring_quote_emails_does_not_change_the_shortlist_or_appetite(): void
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->staff('sales-manager', $hbr);
        $agent = $this->staff('sales-agent', $hbr);
        $entry = $this->scheme($hbr, 'hbr:private_car:allianz-shortlist', 'personalbrokerbespoke@allianz.co.uk');
        $entry->rules()->create([
            'brand_id' => $hbr->id,
            'product_code' => 'private_car',
            'category' => 'vehicle_value',
            'operator' => 'minimum',
            'value' => '2000',
            'outcome' => 'outside_appetite',
            'explanation' => 'Minimum vehicle value.',
            'source_text' => 'Minimum £2,000',
            'source_key' => 'hbr:private_car:allianz-shortlist:min-value',
            'review_status' => 'pending_review',
            'status' => 'inactive',
        ]);

        $this->actingAs($manager)->post(route('underwriters.matrix.quote-emails.store', $entry), [
            'email' => 'desk@allianz.example',
        ])->assertRedirect();
        $this->actingAs($manager)->post(route('underwriters.matrix.status', $entry), [
            'status' => 'active',
        ])->assertRedirect();

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Alex',
            'last_name' => 'Sport',
            'email' => 'alex.sport.list@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('brand_id', $hbr->id)->firstOrFail();

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('Send List')
            ->assertSee('Quote email: desk@allianz.example')
            ->assertSee('personalbrokerbespoke@allianz.co.uk')
            ->assertSee('Prepare email')
            ->assertSee('data-open="insurer-draft-', false)
            ->assertSee('Appetite not fully checked')
            ->assertDontSee('Outside stated appetite');

        $item = InsurerShortlistItem::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame('send_list', $item->placement);
        $this->actingAs($agent)->post(route('quotations.shortlist.move', [$quotation, $item]), [
            'placement' => 'not_used',
            'removal_reason' => 'Asked for a referral first',
        ])->assertRedirect();
        $this->assertSame('not_used', $item->fresh()->placement);
        $this->assertSame('pending_review', $entry->rules()->firstOrFail()->review_status);
        $this->assertSame('inactive', $entry->rules()->firstOrFail()->status->value);
        $this->assertSame(0, $quotation->fresh()->latestVersion->options()->count());
    }

    private function scheme(Brand $brand, string $sourceKey, string $email): InsurerMatrixEntry
    {
        return InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => 'Allianz',
            'insurer_label' => 'Allianz',
            'source_key' => $sourceKey,
            'contact_emails' => $email,
            'review_status' => 'pending_review',
            'status' => 'inactive',
        ]);
    }

    private function upload(User $manager, InsurerMatrixEntry $entry, string $name, string $category, string $product): InsurerSchemeDocument
    {
        $this->actingAs($manager)->post(route('underwriters.matrix.documents.store', $entry), [
            'name' => $name,
            'category' => $category,
            'product_code' => $product,
            'version' => '1',
            'effective_on' => '2026-11-17',
            'file' => UploadedFile::fake()->create(str_replace(' ', '-', strtolower($name)).'.pdf', 12, 'application/pdf'),
        ])->assertRedirect();

        return InsurerSchemeDocument::withoutGlobalScopes()->where('insurer_matrix_entry_id', $entry->id)->where('name', $name)->firstOrFail();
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

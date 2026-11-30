<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Document;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteRecipient;
use App\Models\InsurerShortlistItem;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Motor\MotorRiskXml;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InsurerEmailDraftTest extends TestCase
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

    public function test_prepare_email_uses_the_selected_scheme_addresses_and_saved_risk(): void
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $hbr, 'Casey Agent');
        $allianz = $this->scheme($hbr, 'Allianz', 'hbr:private_car:allianz-draft', 'personalbrokerbespoke@allianz.co.uk');
        $ers = $this->scheme($hbr, 'ERS', 'hbr:private_car:ers-draft', 'workbook@ers.example');
        $blank = $this->scheme($hbr, 'Markerstudy', 'hbr:private_car:markerstudy-draft', 'workbook@markerstudy.example');
        $this->recipient($allianz, 'quotes@allianz.example');
        $this->recipient($allianz, 'desk@allianz.example');
        $this->recipient($allianz, 'retired@allianz.example', 'inactive');
        $this->recipient($ers, 'quotes@ers.example');
        $rivieraScheme = $this->scheme($riviera, 'Riviera Insurer', 'riv:private_car:draft', 'workbook@riviera.example');
        $this->recipient($rivieraScheme, 'quotes@riviera.example');

        $quotation = $this->quotation($agent, 'Alex', 'Sport', 'alex.draft@example.com');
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
        ]);
        $issued = Document::query()->create([
            'brand_id' => $hbr->id,
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'uploaded_by' => $agent->id,
            'insurer_matrix_entry_id' => $allianz->id,
            'source_version' => '1',
            'name' => 'Sports IPID (version 1)',
            'disk' => 'local',
            'path' => 'documents/sports-ipid.pdf',
            'size' => 12,
        ]);
        $unrelated = Document::query()->create([
            'brand_id' => $hbr->id,
            'uploaded_by' => $agent->id,
            'name' => 'Unselected wording',
            'disk' => 'local',
            'path' => 'documents/unselected.pdf',
            'size' => 8,
        ]);

        $page = $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']));
        $page->assertOk()
            ->assertSee('Prepare email')
            ->assertSee('Allianz')
            ->assertSee('ERS')
            ->assertSee('Quote email: quotes@allianz.example, desk@allianz.example')
            ->assertSee('personalbrokerbespoke@allianz.co.uk')
            ->assertDontSee('quotes@riviera.example')
            ->assertDontSee('retired@allianz.example')
            ->assertSee('1 selected document(s) stay on this quotation')
            ->assertSee('No quote email address is configured for this scheme. You can add a recipient for this draft.');
        $allianzItem = $this->item($agent, $quotation, $allianz);
        $blankItem = $this->item($agent, $quotation, $blank);
        $ersItem = $this->item($agent, $quotation, $ers);
        $allianzBody = $this->textarea($page->getContent(), 'draft-body-'.$allianzItem->id);
        $allianzTo = $this->input($page->getContent(), 'draft-to-'.$allianzItem->id);
        $ersTo = $this->input($page->getContent(), 'draft-to-'.$ersItem->id);
        $this->assertSame('quotes@allianz.example, desk@allianz.example', $allianzTo);
        $this->assertSame('quotes@ers.example', $ersTo);
        $this->assertSame('', $this->input($page->getContent(), 'draft-to-'.$blankItem->id));
        $this->assertStringNotContainsString('workbook@markerstudy.example', $this->input($page->getContent(), 'draft-to-'.$blankItem->id));
        $this->assertStringNotContainsString('personalbrokerbespoke@allianz.co.uk', $allianzTo);
        $this->assertStringNotContainsString('quotes@ers.example', $allianzTo);
        $this->assertSame('Motor Insurance Quotation Request — Alex Sport — AB12CDE', $this->input($page->getContent(), 'draft-subject-'.$allianzItem->id));
        $this->assertStringContainsString('We have a 34-year-old Footballer playing for Arsenal, who has held a Full licence for 12 years.', $allianzBody);
        $this->assertStringContainsString('They have no claims in the past five years and no convictions in the past five years, and are looking for cover on a Ford Focus, valued at £12,000.00.', $allianzBody);
        $this->assertStringContainsString("Full Risk Details:\n\n", $allianzBody);
        $this->assertStringContainsString('Sporting profession: Footballer', $allianzBody);
        $this->assertStringContainsString('Team / club: Arsenal', $allianzBody);
        $this->assertStringContainsString('Registration: AB12CDE', $allianzBody);
        $this->assertStringContainsString('Vehicle value (£): £12,000.00', $allianzBody);
        $this->assertStringContainsString('Date of birth: 01/04/1992', $allianzBody);
        $this->assertStringContainsString("Thanks,\n\nCasey Agent", $allianzBody);
        $this->assertStringContainsString('quotation '.$quotation->reference, $page->getContent());
        $this->assertStringContainsString('scheme '.$allianz->id, $page->getContent());

        $sparse = $this->quotation($agent, 'No', 'Team', 'noteam.draft@example.com');
        $this->risk($sparse, [
            'date_of_birth' => '1992-04-01',
            'sporting_profession' => 'Footballer',
            'make' => 'Ford',
            'model' => 'Focus',
            'vehicle_value' => '12000',
        ]);
        $sparsePage = $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $sparse, 'panel' => 'enquiries']));
        $sparseItem = $this->item($agent, $sparse, $allianz);
        $sparseBody = $this->textarea($sparsePage->getContent(), 'draft-body-'.$sparseItem->id);
        $this->assertStringContainsString('We have a 34-year-old Footballer.', $sparseBody);
        $this->assertStringContainsString('They are looking for cover on a Ford Focus, valued at £12,000.00.', $sparseBody);
        $this->assertStringNotContainsString('playing for', $sparseBody);
        $this->assertStringNotContainsString('no claims', $sparseBody);
        $this->assertStringNotContainsString('held a', $sparseBody);
        $this->assertStringContainsString('Team / club: Not recorded', $sparseBody);

        $quotation->customer->update(['display_name' => "<script>alert('x')</script>"]);
        $unsafe = $this->actingAs($agent)->get(route('quotations.show', $quotation));
        $unsafe->assertDontSee("<script>alert('x')</script>", false);
        $unsafe->assertSee('&lt;script&gt;', false);
        $quotation->customer->update(['display_name' => 'Alex Sport']);

        $this->actingAs($agent)->post(route('quotations.shortlist.draft', [$quotation, $allianzItem]), [
            'to' => 'quotes@allianz.example, desk@allianz.example',
            'cc' => 'casey.agent@example.com',
            'subject' => 'Motor Insurance Quotation Request — Alex Sport — AB12CDE',
            'body' => $allianzBody."\n\nHope the family are well.",
        ])->assertRedirect(route('quotations.show', [
            'quotation' => $quotation,
            'placement' => 'enquiries',
            'shortlist' => 'send',
            'draft' => $allianzItem->id,
        ]));

        $allianzItem->refresh();
        $this->assertSame('draft', $allianzItem->draft_status);
        $this->assertSame($agent->id, $allianzItem->draft_prepared_by);
        $this->assertNotNull($allianzItem->draft_prepared_at);
        $this->assertNotNull($allianzItem->draft_edited_at);
        $this->assertNotNull($allianzItem->draft_risk_hash);
        $this->assertSame([$issued->id], $allianzItem->draft_document_ids);
        $this->assertNotContains($unrelated->id, $allianzItem->draft_document_ids);
        $this->assertSame(2, Document::query()->count());
        $reopened = $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']));
        $reopened->assertSee('Draft prepared')
            ->assertSee('Edit email')
            ->assertSee('Hope the family are well.');
        $this->assertStringContainsString(
            'Hope the family are well.',
            $this->textarea($reopened->getContent(), 'draft-body-'.$allianzItem->id),
        );
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('email_messages')->count());
        $this->assertSame(0, $quotation->fresh()->latestVersion->options()->count());
    }

    public function test_each_insurer_keeps_its_own_draft_when_shortlist_membership_changes(): void
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $hbr, 'Casey Agent');
        $allianz = $this->scheme($hbr, 'Allianz', 'hbr:private_car:allianz-own', 'personalbrokerbespoke@allianz.co.uk');
        $ers = $this->scheme($hbr, 'ERS', 'hbr:private_car:ers-own', 'workbook@ers.example');
        $this->recipient($allianz, 'quotes@allianz.example');
        $this->recipient($ers, 'quotes@ers.example');
        $quotation = $this->quotation($agent, 'Alex', 'Sport', 'alex.own@example.com');
        $other = $this->quotation($agent, 'Other', 'Quote', 'other.own@example.com');
        $allianzItem = $this->item($agent, $quotation, $allianz);
        $ersItem = $this->item($agent, $quotation, $ers);

        $this->actingAs($agent)->post(route('quotations.shortlist.draft', [$quotation, $allianzItem]), [
            'to' => 'quotes@allianz.example',
            'subject' => 'Allianz draft',
            'body' => 'Hope the family are well. How did the kids get on at the weekend?',
        ])->assertRedirect();
        $this->actingAs($agent)->post(route('quotations.shortlist.draft', [$quotation, $ersItem]), [
            'to' => 'quotes@ers.example',
            'subject' => 'ERS draft',
            'body' => 'A separate note for ERS.',
        ])->assertRedirect();

        $page = $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']));
        $this->assertStringContainsString('Hope the family are well.', $this->textarea($page->getContent(), 'draft-body-'.$allianzItem->id));
        $this->assertStringNotContainsString('Hope the family are well.', $this->textarea($page->getContent(), 'draft-body-'.$ersItem->id));
        $this->assertStringContainsString('A separate note for ERS.', $this->textarea($page->getContent(), 'draft-body-'.$ersItem->id));

        $this->actingAs($agent)->post(route('quotations.shortlist.move', [$quotation, $allianzItem]), [
            'placement' => 'not_used',
            'removal_reason' => 'Asked for a referral first',
        ])->assertRedirect();
        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries', 'shortlist' => 'unused']))
            ->assertOk()
            ->assertSee('Draft prepared')
            ->assertSee('Edit email')
            ->assertSee('Email draft retained for this insurer.')
            ->assertSee('Hope the family are well.');
        $this->assertSame('not_used', $allianzItem->fresh()->placement);
        $this->assertSame('Hope the family are well. How did the kids get on at the weekend?', $allianzItem->fresh()->draft_body);

        $this->actingAs($agent)->post(route('quotations.shortlist.move', [$quotation, $allianzItem]), [
            'placement' => 'send_list',
        ])->assertRedirect();
        $this->assertSame('send_list', $allianzItem->fresh()->placement);
        $this->assertSame('Hope the family are well. How did the kids get on at the weekend?', $allianzItem->fresh()->draft_body);
        $this->assertSame('A separate note for ERS.', $ersItem->fresh()->draft_body);

        $this->actingAs($this->staff('sales-agent', $riviera))->post(route('quotations.shortlist.draft', [$quotation, $allianzItem]), [
            'to' => 'quotes@allianz.example',
            'subject' => 'Allianz draft',
            'body' => 'Changed from another brand.',
        ])->assertNotFound();
        $this->actingAs($agent)->post(route('quotations.shortlist.draft', [$other, $allianzItem]), [
            'to' => 'quotes@allianz.example',
            'subject' => 'Allianz draft',
            'body' => 'Changed from another quotation.',
        ])->assertNotFound();
        $this->actingAs($this->staff('renewals-agent', $hbr))->post(route('quotations.shortlist.draft', [$quotation, $allianzItem]), [
            'to' => 'quotes@allianz.example',
            'subject' => 'Allianz draft',
            'body' => 'Changed without permission.',
        ])->assertForbidden();
        $this->assertSame('Hope the family are well. How did the kids get on at the weekend?', $allianzItem->fresh()->draft_body);
        Mail::assertNothingSent();
    }

    public function test_reset_and_refresh_are_explicit_and_no_email_is_sent(): void
    {
        $hbr = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $hbr, 'Casey Agent');
        $allianz = $this->scheme($hbr, 'Allianz', 'hbr:private_car:allianz-refresh', 'personalbrokerbespoke@allianz.co.uk');
        $this->recipient($allianz, 'quotes@allianz.example');
        $quotation = $this->quotation($agent, 'Alex', 'Sport', 'alex.refresh@example.com');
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
        ]);
        $item = $this->item($agent, $quotation, $allianz);
        $original = $this->textarea(
            $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))->getContent(),
            'draft-body-'.$item->id,
        );

        $this->actingAs($agent)->post(route('quotations.shortlist.draft', [$quotation, $item]), [
            'to' => 'manual@allianz.example',
            'cc' => 'not-an-email',
            'subject' => 'Allianz draft',
            'body' => $original,
        ])->assertSessionHasErrors('cc');
        $this->assertFalse($item->fresh()->hasDraft());

        $this->actingAs($agent)->post(route('quotations.shortlist.draft', [$quotation, $item]), [
            'to' => 'manual@allianz.example',
            'cc' => 'casey.agent@example.com',
            'subject' => 'Personal subject',
            'body' => "Hope the family are well.\n\n".$original,
        ])->assertRedirect();
        $this->risk($quotation, ['vehicle_value' => '15000']);

        $stale = $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']));
        $stale->assertSee('The quotation risk details have changed since this draft was saved. The draft has not been overwritten.')
            ->assertSee("confirm('Replace this edited draft with the standard template?')", false)
            ->assertSee("confirm('Refresh this draft from the current quotation? The email body will be replaced.')", false);
        $staleBody = $this->textarea($stale->getContent(), 'draft-body-'.$item->id);
        $this->assertStringContainsString('Hope the family are well.', $staleBody);
        $this->assertStringContainsString('£12,000.00', $staleBody);
        $this->assertStringNotContainsString('£15,000.00', $staleBody);

        $this->actingAs($agent)->post(route('quotations.shortlist.draft.refresh', [$quotation, $item]))->assertRedirect();
        $item->refresh();
        $this->assertSame('manual@allianz.example', $item->draft_to);
        $this->assertSame('casey.agent@example.com', $item->draft_cc);
        $this->assertStringNotContainsString('Hope the family are well.', $item->draft_body);
        $this->assertStringContainsString('£15,000.00', $item->draft_body);
        $this->assertStringContainsString('playing for Arsenal', $item->draft_body);

        $this->actingAs($agent)->post(route('quotations.shortlist.draft.reset', [$quotation, $item]))->assertRedirect();
        $item->refresh();
        $this->assertSame('quotes@allianz.example', $item->draft_to);
        $this->assertNull($item->draft_cc);
        $this->assertSame('Motor Insurance Quotation Request — Alex Sport — AB12CDE', $item->draft_subject);
        $this->assertStringNotContainsString('Hope the family are well.', $item->draft_body);
        $this->assertStringContainsString('Hope you are well.', $item->draft_body);
        $this->assertStringContainsString('£15,000.00', $item->draft_body);
        $this->assertSame('draft', $item->draft_status);

        $stored = $quotation->fresh()->latestVersion->proposal_data['motor_risk']['values'];
        $rating = app(MotorRiskXml::class)->build($stored);
        $this->assertStringNotContainsString('Allianz', $rating['xml']);
        $this->assertStringNotContainsString('Send List', $rating['xml']);
        $this->assertStringNotContainsString('Hope the family are well.', $rating['xml']);
        $this->assertSame(0, $quotation->fresh()->latestVersion->options()->count());
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('email_messages')->count());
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
     */
    private function risk(Quotation $quotation, array $values): void
    {
        $version = $quotation->fresh()->latestVersion;
        $proposal = $version->proposal_data;
        $proposal['motor_risk']['values'] = array_merge($proposal['motor_risk']['values'] ?? [], $values);
        $version->proposal_data = $proposal;
        $version->save();
    }

    private function scheme(Brand $brand, string $name, string $sourceKey, string $email): InsurerMatrixEntry
    {
        return InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => $name,
            'insurer_label' => $name,
            'source_key' => $sourceKey,
            'contact_emails' => $email,
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
    }

    private function recipient(InsurerMatrixEntry $entry, string $email, string $status = 'active'): void
    {
        InsurerQuoteRecipient::query()->create([
            'brand_id' => $entry->brand_id,
            'insurer_matrix_entry_id' => $entry->id,
            'email' => $email,
            'status' => $status,
        ]);
    }

    private function item(User $agent, Quotation $quotation, InsurerMatrixEntry $entry): InsurerShortlistItem
    {
        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))->assertOk();

        return InsurerShortlistItem::query()
            ->where('quotation_id', $quotation->id)
            ->where('insurer_matrix_entry_id', $entry->id)
            ->firstOrFail();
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

    private function textarea(string $html, string $id): string
    {
        $this->assertSame(1, preg_match('/id="'.preg_quote($id, '/').'"[^>]*>(.*?)<\/textarea>/s', $html, $match));

        return html_entity_decode($match[1], ENT_QUOTES);
    }

    private function input(string $html, string $id): string
    {
        $this->assertSame(1, preg_match('/id="'.preg_quote($id, '/').'"[^>]*value="([^"]*)"/', $html, $match));

        return html_entity_decode($match[1], ENT_QUOTES);
    }
}

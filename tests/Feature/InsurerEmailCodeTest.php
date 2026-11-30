<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteRecipient;
use App\Models\InsurerShortlistItem;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InsurerEmailCodeTest extends TestCase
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

    public function test_a_three_letter_insurer_code_is_added_to_the_private_car_subject(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand, 'Casey Agent');
        $entry = InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => 'ERS',
            'insurer_label' => 'ERS',
            'email_code' => 'ERS',
            'source_key' => 'hbr:private_car:ers-code',
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
        InsurerQuoteRecipient::query()->create([
            'brand_id' => $brand->id,
            'insurer_matrix_entry_id' => $entry->id,
            'email' => 'quotes@ers.example',
            'status' => 'active',
        ]);
        $quotation = $this->quotation($agent);

        $this->actingAs($agent)->post(route('quotations.shortlist.draft.reset', [$quotation, $this->item($agent, $quotation, $entry)]))
            ->assertRedirect();

        $item = InsurerShortlistItem::query()->where('quotation_id', $quotation->id)->where('insurer_matrix_entry_id', $entry->id)->firstOrFail();
        $this->assertSame('Private Car Quotation Request - ERS - '.$quotation->reference, $item->draft_subject);
    }

    public function test_the_first_underwriter_email_includes_the_insurer_code(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand, 'Casey Agent');
        InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => 'ERS',
            'insurer_label' => 'ERS',
            'email_code' => 'ERS',
            'source_key' => 'hbr:private_car:ers-enquiry',
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
        $quotation = $this->quotation($agent);

        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'markets' => ['ERS'],
            'recipients' => ['ERS' => 'quotes@ers.example'],
        ])->assertRedirect();

        $submission = UnderwriterSubmission::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame('Private Car Quotation Request - ERS - '.$quotation->reference, $submission->subject);

        $submission->update([
            'subject' => 'Private Car Quotation Request — '.$quotation->reference,
            'body' => "Dear Underwriter,\n\nCustomer\nName: Joe Drein\n",
        ]);

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))->assertOk();

        $this->assertSame('Private Car Quotation Request - ERS - '.$quotation->reference, $submission->fresh()->subject);
    }

    public function test_a_sent_underwriter_email_keeps_its_subject(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand, 'Casey Agent');
        InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => 'ERS',
            'insurer_label' => 'ERS',
            'email_code' => 'ERS',
            'source_key' => 'hbr:private_car:ers-sent',
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
        $quotation = $this->quotation($agent);
        $organisation = UnderwriterOrganisation::query()->create([
            'brand_id' => $brand->id,
            'name' => 'ERS',
            'kind' => 'insurer',
            'status' => 'active',
            'information_source' => 'Named for this enquiry.',
        ]);
        $submission = UnderwriterSubmission::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'underwriter_organisation_id' => $organisation->id,
            'status' => 'awaiting_response',
            'submitted_on' => now()->toDateString(),
            'subject' => 'Private Car Quotation Request — '.$quotation->reference,
            'body' => "Dear Underwriter,\n\nCustomer\nName: Joe Drein\n",
            'presentation' => ['format' => 'headed'],
            'missing' => [],
        ]);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))->assertOk();

        $this->assertSame('Private Car Quotation Request — '.$quotation->reference, $submission->fresh()->subject);
    }

    public function test_an_insurer_email_code_must_be_three_letters_and_unique_for_the_brand(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $admin = $this->staff('super-administrator', $brand, 'Alex Morgan');
        $entry = InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => 'Markerstudy',
            'insurer_label' => 'Markerstudy',
            'source_key' => 'hbr:private_car:mks-code',
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);
        InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'product_code' => 'private_car',
            'name' => 'ERS',
            'insurer_label' => 'ERS',
            'email_code' => 'ERS',
            'source_key' => 'hbr:private_car:ers-taken',
            'review_status' => 'pending_review',
            'status' => 'active',
        ]);

        $this->actingAs($admin)->withSession(['brand_id' => $brand->id])->put(route('underwriters.matrix.update', $entry), [
            'section' => 'overview',
            'name' => 'Markerstudy',
            'review_status' => 'pending_review',
            'email_code' => 'MK',
        ])->assertSessionHasErrors('email_code');

        $this->actingAs($admin)->withSession(['brand_id' => $brand->id])->put(route('underwriters.matrix.update', $entry), [
            'section' => 'overview',
            'name' => 'Markerstudy',
            'review_status' => 'pending_review',
            'email_code' => 'ers',
        ])->assertSessionHasErrors('email_code');

        $this->actingAs($admin)->withSession(['brand_id' => $brand->id])->put(route('underwriters.matrix.update', $entry), [
            'section' => 'overview',
            'name' => 'Markerstudy',
            'review_status' => 'pending_review',
            'email_code' => 'mks',
        ])->assertRedirect();

        $this->assertSame('MKS', $entry->fresh()->email_code);
    }

    private function quotation(User $agent): Quotation
    {
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => 'joe.code@example.com',
        ])->assertRedirect();

        return Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'joe.code@example.com'))->firstOrFail();
    }

    private function item(User $agent, Quotation $quotation, InsurerMatrixEntry $entry): InsurerShortlistItem
    {
        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))->assertOk();

        return InsurerShortlistItem::query()
            ->where('quotation_id', $quotation->id)
            ->where('insurer_matrix_entry_id', $entry->id)
            ->firstOrFail();
    }

    private function staff(string $role, Brand $brand, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach(Role::query()->where('slug', $role)->firstOrFail()->id, ['brand_scope' => '*']);

        return $user;
    }
}

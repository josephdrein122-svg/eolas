<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Enums\RecordStatus;
use App\Models\Brand;
use App\Models\Document;
use App\Models\Insurer;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerQuoteConfirmation;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InsurerQuoteConfirmationTest extends TestCase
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
    }

    public function test_an_agent_records_a_confirmed_insurer_quotation_without_binding_cover(): void
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand, 'Casey Agent');
        $quotation = $this->quotation($agent, 'casey.confirm@example.com');
        $insurer = Insurer::query()->firstOrFail();
        $entry = $this->entry($brand, $insurer, 'ERS', 'Private Car');
        $version = $quotation->fresh()->latestVersion;
        $fixture = InsurerQuoteOption::query()->create([
            'quote_version_id' => $version->id,
            'insurer_id' => $insurer->id,
            'status' => QuoteStatus::Quoted,
            'outcome' => InsurerOutcome::Quoted,
            'result_source' => 'fixture',
            'gross_premium' => '9876.54',
            'total' => '9876.54',
            'quoted_at' => now(),
        ]);
        InsurerQuoteSelection::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $version->id,
            'insurer_quote_option_id' => $fixture->id,
            'insurer_name' => 'Fixture Insurer',
            'annual_premium' => '9876.54',
            'snapshot' => [],
            'selected_at' => now(),
        ]);
        $returned = InsurerQuoteOption::query()->create([
            'quote_version_id' => $version->id,
            'insurer_id' => $insurer->id,
            'status' => QuoteStatus::Quoted,
            'outcome' => InsurerOutcome::Quoted,
            'result_source' => 'uat',
            'gross_premium' => '600.00',
            'ipt' => '72.00',
            'fees' => '10.00',
            'total' => '682.00',
            'quoted_at' => now(),
        ]);
        $policies = DB::table('policies')->count();

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Confirm insurer quotation')
            ->assertSee('Recorded price: £9,876.54 for Fixture Insurer. This is not an insurer confirmation.')
            ->assertSee('Returned quotation: insurer premium 682.00, IPT 72.00, insurer fees 10.00, customer total 682.00.')
            ->assertSee('Not ready for customer acceptance')
            ->assertSee('This quotation is indicative or historical and cannot be sent for customer acceptance.')
            ->assertSee('Send Quotation for Acceptance');

        $this->actingAs($agent)->post(route('quotations.insurer-confirmation.store', $quotation), [
            'insurer_matrix_entry_id' => $entry->id,
            'insurer_quote_option_id' => $fixture->id,
            'insurer_premium' => '9876.54',
            'customer_premium' => '9876.54',
            'cover_start_date' => '2026-12-01',
            'terms' => 'Using the stored fixture price.',
            'agent_confirmation' => '1',
        ])->assertSessionHasErrors('insurer_quote_option_id');
        $this->assertSame(0, InsurerQuoteConfirmation::query()->count());

        $this->from(route('quotations.show', $quotation))
            ->actingAs($agent)
            ->post(route('quotations.insurer-confirmation.store', $quotation), [])
            ->assertSessionHasErrors(['insurer_matrix_entry_id', 'insurer_premium', 'customer_premium', 'cover_start_date', 'terms', 'agent_confirmation']);

        $rivieraEntry = $this->entry(Brand::query()->where('code', 'RIV')->firstOrFail(), $insurer, 'Riviera', 'Motor');
        $this->actingAs($agent)->post(route('quotations.insurer-confirmation.store', $quotation), $this->payload($entry, [
            'insurer_matrix_entry_id' => $rivieraEntry->id,
        ]))->assertSessionHasErrors('insurer_matrix_entry_id');

        $this->actingAs($agent)->post(route('quotations.insurer-confirmation.store', $quotation), $this->payload($entry, [
            'insurer_quote_option_id' => $returned->id,
            'confirmed_by' => 'someone-else',
            'terms' => 'Comprehensive. <script>alert(1)</script>',
            'confirmation_file' => UploadedFile::fake()->create('insurer-quote.pdf', 12, 'application/pdf'),
        ]))->assertRedirect(route('quotations.show', $quotation));

        $confirmation = InsurerQuoteConfirmation::query()->firstOrFail();
        $document = Document::query()->findOrFail($confirmation->document_id);
        $this->assertSame($agent->id, $confirmation->confirmed_by);
        $this->assertSame($quotation->id, $confirmation->quotation_id);
        $this->assertSame($brand->id, $confirmation->brand_id);
        $this->assertSame($entry->id, $confirmation->insurer_matrix_entry_id);
        $this->assertSame($returned->id, $confirmation->insurer_quote_option_id);
        $this->assertSame('ERS — Private Car', $confirmation->insurer_name);
        $this->assertSame('IQ-100', $confirmation->insurer_reference);
        $this->assertSame('600.00', $confirmation->insurer_premium);
        $this->assertSame('72.00', $confirmation->ipt);
        $this->assertSame('10.00', $confirmation->insurer_fees);
        $this->assertSame('700.00', $confirmation->customer_premium);
        $this->assertSame('250.00', $confirmation->excess);
        $this->assertSame('Insurer quotation confirmation', $document->name);
        $this->assertSame($quotation->id, $document->quotation_id);
        $this->assertSame('682.00', $returned->fresh()->total);
        $this->assertSame($policies, DB::table('policies')->count());

        $page = $this->actingAs($agent)->get(route('quotations.show', $quotation));
        $page->assertOk()
            ->assertSee('Insurer Quote Confirmed')
            ->assertSee('Casey Agent')
            ->assertSee('£700.00')
            ->assertSee('01/12/2026')
            ->assertSee('GBP 700.00')
            ->assertSee('Not ready for customer acceptance')
            ->assertDontSee('Live identity verification is not configured.')
            ->assertSee('Send Quotation for Acceptance')
            ->assertDontSee('This is not an insurer confirmation.')
            ->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee($document->path)
            ->assertDontSee('The insurer quotation has not been confirmed.');

        $pack = app(ESignPackBuilder::class)->prepareRequest(
            $quotation->fresh(),
            $agent,
            'casey.confirm@example.com',
            'Please review your proposal',
            'The secure link is added when this request is sent.',
        );
        $this->assertTrue($pack->snapshot['facts']['confirmed']);
        $this->assertSame($confirmation->id, $pack->snapshot['facts']['confirmation_id']);
        $this->assertFalse(app(ESignSigning::class)->productionAcceptanceReady($pack));
        $proposal = Storage::disk('local')->get(Document::query()->where('name', 'like', 'Quotation Proposal%')->firstOrFail()->path);
        $this->assertStringContainsString('GBP 700.00', $proposal);
        $this->assertStringContainsString('not a policy', $proposal);
        $this->assertStringNotContainsString($document->path, $proposal);

        $this->travel(1)->minutes();
        $this->actingAs($agent)->post(route('quotations.insurer-confirmation.store', $quotation), $this->payload($entry, [
            'insurer_reference' => 'IQ-200',
            'terms' => 'Updated terms.',
        ]))->assertRedirect();
        $this->assertSame(1, InsurerQuoteConfirmation::query()->count());
        $updated = $confirmation->fresh();
        $this->assertSame('IQ-200', $updated->insurer_reference);
        $this->assertSame($document->id, $updated->document_id);
        $this->assertTrue($updated->confirmed_at->greaterThan($confirmation->confirmed_at));

        $foreign = Document::query()->create([
            'brand_id' => Brand::query()->where('code', 'RIV')->firstOrFail()->id,
            'name' => 'Other brand file',
            'disk' => 'local',
            'path' => 'documents/other/file.pdf',
            'mime' => 'application/pdf',
            'size' => 4,
        ]);
        $this->actingAs($agent)->post(route('quotations.insurer-confirmation.store', $quotation), $this->payload($entry, [
            'document_id' => $foreign->id,
            'terms' => 'Updated terms.',
        ]))->assertSessionHasErrors('document_id');
        $this->assertSame($document->id, $confirmation->fresh()->document_id);

        $this->actingAs($this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail()))
            ->post(route('quotations.insurer-confirmation.store', $quotation), $this->payload($entry))
            ->assertNotFound();
        $this->actingAs($this->staff('read-only', $brand))
            ->post(route('quotations.insurer-confirmation.store', $quotation), $this->payload($entry))
            ->assertForbidden();
        auth()->logout();
        $this->post(route('quotations.insurer-confirmation.store', $quotation), $this->payload($entry))
            ->assertRedirect(route('login'));
        $this->assertSame($policies, DB::table('policies')->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(InsurerMatrixEntry $entry, array $overrides = []): array
    {
        return array_merge([
            'insurer_matrix_entry_id' => $entry->id,
            'insurer_reference' => 'IQ-100',
            'insurer_premium' => '600.00',
            'ipt' => '72.00',
            'insurer_fees' => '10.00',
            'customer_premium' => '700.00',
            'cover_start_date' => '2026-12-01',
            'excess' => '250.00',
            'terms' => 'Comprehensive terms.',
            'agent_confirmation' => '1',
        ], $overrides);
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

    private function entry(Brand $brand, Insurer $insurer, string $insurerLabel, string $scheme): InsurerMatrixEntry
    {
        return InsurerMatrixEntry::query()->create([
            'brand_id' => $brand->id,
            'insurer_id' => $insurer->id,
            'product_code' => 'private_car',
            'name' => $insurerLabel.' '.$scheme,
            'insurer_label' => $insurerLabel,
            'scheme_label' => $scheme,
            'source_key' => 'confirm-'.$brand->code.'-'.$insurerLabel,
            'review_status' => 'pending_review',
            'status' => RecordStatus::Active,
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

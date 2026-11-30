<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentDeskTest extends TestCase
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

    public function test_customer_documents_page_stores_a_chosen_file(): void
    {
        [$alex, $customer] = $this->customer();

        $this->actingAs($alex)->get(route('customers.show', ['customer' => $customer, 'tab' => 'documents']))
            ->assertOk()
            ->assertSee('Drag and drop a file here or')
            ->assertSee('Driving licence — front')
            ->assertSee('Save document')
            ->assertSee('No documents uploaded.');

        $this->actingAs($alex)->post(route('documents.store'), [
            'customer_id' => $customer->id,
            'kind' => 'licence_front',
            'reference' => 'LIC-FRONT',
            'shared_on_portal' => '0',
            'file' => UploadedFile::fake()->create('licence-front.pdf', 20, 'application/pdf'),
        ])->assertRedirect()->assertSessionHas('status', 'Driving licence — front stored.');

        $document = Document::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame('licence_front', $document->kind);
        $this->assertSame('LIC-FRONT', $document->reference);
        $this->assertFalse($document->shared_on_portal);

        $this->actingAs($alex)->get(route('customers.show', ['customer' => $customer, 'tab' => 'documents']))
            ->assertOk()
            ->assertSee('Driving licence — front')
            ->assertSee('LIC-FRONT')
            ->assertSee('Download');
    }

    public function test_quotation_documents_page_keeps_the_upload_desk_with_the_acceptance_pack(): void
    {
        [$alex, $customer, $quotation] = $this->quotation();
        $quotation->forceFill(['source' => 'agent'])->save();

        $this->actingAs($alex)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'documents']))
            ->assertOk()
            ->assertSee('Drag and drop a file here or')
            ->assertSee('Save document')
            ->assertSee('Send Quotation for Acceptance')
            ->assertSee('Confirm insurer quotation');

        $this->actingAs($alex)->post(route('documents.store'), [
            'customer_id' => $customer->id,
            'quotation_id' => $quotation->id,
            'kind' => 'insurer_quotation',
            'reference' => 'ERS-REF',
            'shared_on_portal' => '0',
            'file' => UploadedFile::fake()->create('ers-quote.pdf', 20, 'application/pdf'),
        ])->assertRedirect();

        $this->assertSame($quotation->id, Document::query()->where('reference', 'ERS-REF')->firstOrFail()->quotation_id);
    }

    /**
     * @return array{0: User, 1: Customer}
     */
    private function customer(): array
    {
        [$alex, $customer] = $this->quotation();

        return [$alex, $customer];
    }

    /**
     * @return array{0: User, 1: Customer, 2: Quotation}
     */
    private function quotation(): array
    {
        $brand = Brand::query()->where('code', 'HBR')->firstOrFail();
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $alex->forceFill(['current_brand_id' => $brand->id])->save();
        $product = Product::query()->where('code', 'private_car')->firstOrFail();

        $this->actingAs($alex)->withSession(['brand_id' => $brand->id])->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => 'joe.desk@example.com',
        ])->assertRedirect();
        $customer = Customer::query()->where('email', 'joe.desk@example.com')->firstOrFail();
        $this->actingAs($alex)->withSession(['brand_id' => $brand->id])->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => '2026-11-20',
        ])->assertRedirect();

        return [$alex, $customer, Quotation::query()->where('customer_id', $customer->id)->firstOrFail()];
    }
}

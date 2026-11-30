<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\ProviderScheme;
use App\Models\ProviderSchemeDocument;
use App\Models\Role;
use App\Models\User;
use App\Services\Documents\InsurerDocumentLibrary;
use Carbon\Carbon;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InsurerDocumentLibraryTest extends TestCase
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

    public function test_the_documents_page_lists_discovered_schemes_and_keeps_the_wording_from_the_purchase_date(): void
    {
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $riviera);
        $agent = $this->staff('sales-agent', $riviera);
        $scheme = ProviderScheme::query()->create([
            'brand_id' => $riviera->id,
            'provider' => 'nvt',
            'product_code' => 'taxi',
            'insurer_name' => 'Eridge FC Taxi AGG',
            'scheme_code' => 'EFCA',
            'scheme_name' => 'Eridge FC Taxi AGG',
            'provider_key' => 'nvt:taxi:eridge:efca',
            'discovery_status' => 'discovered',
            'source_label' => 'Stored NVT quotation response',
        ]);

        $this->actingAs($manager)->get(route('documents.index'))
            ->assertOk()
            ->assertSee('Insurer & scheme documents')
            ->assertSee('Eridge FC Taxi AGG')
            ->assertSee('EFCA')
            ->assertSee('NVT')
            ->assertSee('Stored NVT quotation response')
            ->assertSee('IPID missing')
            ->assertSee('Manage docs')
            ->assertDontSee('product-icon')
            ->assertDontSee('Drag and drop a file here or');

        $this->actingAs($agent)->post(route('documents.insurers.store', $scheme), [
            'name' => 'Should not store',
            'category' => 'wording',
            'file' => UploadedFile::fake()->create('blocked.pdf', 10, 'application/pdf'),
        ])->assertForbidden();

        $this->actingAs($manager)->post(route('documents.insurers.store', $scheme), [
            'name' => 'Eridge Taxi Policy Wording',
            'category' => 'wording',
            'effective_on' => '2026-01-01',
            'effective_until' => '2026-06-01',
            'file' => UploadedFile::fake()->createWithContent(
                'wording.pdf',
                "%PDF-1.4\n(Public hire taxi cover applies for policies bought in this window.)\n%%EOF",
            ),
        ])->assertRedirect(route('documents.insurers.show', $scheme));

        $first = ProviderSchemeDocument::query()->where('name', 'Eridge Taxi Policy Wording')->firstOrFail();
        $this->assertSame('2026-01-01', $first->effective_on->toDateString());
        $this->assertSame('2026-06-01', $first->effective_until->toDateString());
        $this->assertStringContainsString('Public hire taxi cover', (string) $first->excerpt);

        $later = $scheme->documents()->create([
            'brand_id' => $riviera->id,
            'category' => 'wording',
            'name' => 'Eridge Taxi Policy Wording later',
            'effective_on' => '2026-06-02',
            'status' => 'active',
            'uploaded_by' => $manager->id,
            'original_name' => 'later.pdf',
            'disk' => 'local',
            'path' => 'insurer-documents/later.pdf',
            'excerpt' => 'This later wording does not apply to a March purchase.',
        ]);
        Storage::disk('local')->put('insurer-documents/later.pdf', 'later');

        $library = app(InsurerDocumentLibrary::class);
        $scheme->load('documents');
        $this->assertTrue($first->is($library->inForce($scheme, 'wording', Carbon::parse('2026-03-01'))));
        $this->assertTrue($later->is($library->inForce($scheme, 'wording', Carbon::parse('2026-12-01'))));

        $this->actingAs($manager)->put(route('documents.insurers.update', [$scheme, $first]), [
            'name' => 'Eridge Taxi Policy Wording 2026',
            'category' => 'wording',
            'effective_on' => '2026-01-01',
            'effective_until' => '2026-06-01',
            'status' => 'active',
        ])->assertRedirect();

        $this->assertSame('Eridge Taxi Policy Wording 2026', $first->fresh()->name);
        $this->actingAs($manager)->get(route('documents.insurers.show', $scheme))
            ->assertOk()
            ->assertSee('Eridge Taxi Policy Wording 2026')
            ->assertSee('Add a document')
            ->assertSee('Public hire taxi cover')
            ->assertDontSee('doc-modal', false);

        $this->actingAs($manager)->post(route('documents.insurers.store', $scheme), [
            'name' => 'Eridge Taxi IPID',
            'category' => 'ipid',
            'effective_on' => '2026-01-01',
            'file' => UploadedFile::fake()->createWithContent(
                'ipid.pdf',
                "%PDF-1.4\n(This IPID explains the taxi cover for the same purchase window.)\n%%EOF",
            ),
        ])->assertRedirect(route('documents.insurers.show', $scheme));

        $this->assertSame(3, $scheme->documents()->count());
        $this->assertNotNull($scheme->documents()->where('category', 'ipid')->where('name', 'Eridge Taxi IPID')->first());

        $this->actingAs($manager)->get(route('documents.index', ['manage' => $scheme->id]))
            ->assertRedirect(route('documents.insurers.show', $scheme));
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

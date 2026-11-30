<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Customer;
use App\Models\Document;
use App\Models\InsurancePolicy;
use App\Models\Insurer;
use App\Models\PolicyDocumentRequirement;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Task;
use App\Models\User;
use App\Services\Insurance\AllSportNewBusinessDocuments;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AllSportNewBusinessDocumentsTest extends TestCase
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
        Carbon::setTestNow('2026-11-19 09:00:00');
    }

    public function test_a_live_all_sport_private_car_asks_for_every_driver_document_and_a_chase_in_three_days(): void
    {
        [$alex, $quotation] = $this->sale('HBR');
        $version = $quotation->latestVersion;
        $proposal = is_array($version?->proposal_data) ? $version->proposal_data : [];
        $proposal['motor_risk']['additional_drivers'] = [[
            'first_name' => 'Sam',
            'surname' => 'Extra',
            'name' => 'Sam Extra',
            'date_of_birth' => '1992-02-02',
        ]];
        $version?->forceFill(['proposal_data' => $proposal])->save();

        $this->actingAs($alex)->withSession(['brand_id' => Brand::query()->where('code', 'HBR')->value('id')])->post(route('policies.store'), [
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'insurer_id' => Insurer::query()->value('id'),
            'status' => 'live',
            'inception_date' => '2026-11-20',
            'expiry_date' => '2027-11-19',
            'gross_premium' => '600',
            'ipt' => '0',
            'fees' => '0',
        ])->assertRedirect();

        $policy = InsurancePolicy::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $task = Task::query()->where('policy_id', $policy->id)->firstOrFail();
        $this->assertSame('Chase outstanding documents — '.$policy->policy_number, $task->title);
        $this->assertSame('2026-11-22', $task->due_at?->timezone('Europe/London')->toDateString());
        $this->assertSame($alex->id, $task->assigned_user_id);
        $this->assertSame(7, PolicyDocumentRequirement::query()->where('policy_id', $policy->id)->count());
        $this->assertSame('2026-11-26', PolicyDocumentRequirement::query()->where('policy_id', $policy->id)->firstOrFail()->due_on?->toDateString());
        $this->assertSame(1, Task::query()->where('policy_id', $policy->id)->count());

        app(AllSportNewBusinessDocuments::class)->request($policy->fresh());
        $this->assertSame(1, Task::query()->where('policy_id', $policy->id)->count());

        $this->actingAs($alex)->get(route('policies.show', $policy))
            ->assertOk()
            ->assertSee('Due within 7 days')
            ->assertSee('Driving licence — front — Casey Driver')
            ->assertSee('Licence summary — Sam Extra')
            ->assertSee('Proof of no claim bonus')
            ->assertSee('Save document')
            ->assertSee('Outstanding');
        $this->actingAs($alex)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'documents']))
            ->assertOk()
            ->assertSee('Due within 7 days')
            ->assertSee('Save document');
    }

    public function test_a_pending_sale_and_another_brand_do_not_open_the_document_chase(): void
    {
        [$alex, $quotation] = $this->sale('HBR');

        $this->actingAs($alex)->withSession(['brand_id' => Brand::query()->where('code', 'HBR')->value('id')])->post(route('policies.store'), [
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'insurer_id' => Insurer::query()->value('id'),
            'inception_date' => '2026-11-20',
            'expiry_date' => '2027-11-19',
            'gross_premium' => '600',
            'ipt' => '0',
            'fees' => '0',
        ])->assertRedirect();

        $this->assertSame(0, Task::query()->where('title', 'like', 'Chase outstanding documents%')->count());

        [$alex, $rivieraQuote] = $this->sale('RIV');
        $this->actingAs($alex)->withSession(['brand_id' => Brand::query()->where('code', 'RIV')->value('id')])->post(route('policies.store'), [
            'quotation_id' => $rivieraQuote->id,
            'customer_id' => $rivieraQuote->customer_id,
            'insurer_id' => Insurer::query()->value('id'),
            'status' => 'live',
            'inception_date' => '2026-11-20',
            'expiry_date' => '2027-11-19',
            'gross_premium' => '600',
            'ipt' => '0',
            'fees' => '0',
        ])->assertRedirect();

        $this->assertSame(0, PolicyDocumentRequirement::query()->count());
    }

    public function test_received_documents_complete_the_chase_and_stay_off_the_portal_unless_shared(): void
    {
        [$alex, $quotation] = $this->sale('HBR');
        $this->actingAs($alex)->withSession(['brand_id' => Brand::query()->where('code', 'HBR')->value('id')])->post(route('policies.store'), [
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'insurer_id' => Insurer::query()->value('id'),
            'status' => 'live',
            'inception_date' => '2026-11-20',
            'expiry_date' => '2027-11-19',
            'gross_premium' => '600',
            'ipt' => '0',
            'fees' => '0',
        ])->assertRedirect();

        $policy = InsurancePolicy::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $requirements = PolicyDocumentRequirement::query()->where('policy_id', $policy->id)->get();
        $shared = $requirements->firstWhere('kind', 'ncb_proof');
        $this->assertNotNull($shared);

        $this->actingAs($alex)->post(route('policies.documents.store', $policy), [
            'requirement_id' => $shared->id,
            'reference' => 'NCB-2024',
            'shared_on_portal' => '1',
            'file' => UploadedFile::fake()->create('ncb.pdf', 20, 'application/pdf'),
        ])->assertRedirect()->assertSessionHas('status', 'Proof of no claim bonus stored.');

        $this->assertTrue(Document::query()->where('reference', 'NCB-2024')->firstOrFail()->shared_on_portal);
        $this->assertSame('open', Task::query()->where('policy_id', $policy->id)->firstOrFail()->status->value);

        foreach ($requirements->where('id', '!=', $shared->id) as $requirement) {
            $this->actingAs($alex)->post(route('policies.documents.store', $policy), [
                'requirement_id' => $requirement->id,
                'file' => UploadedFile::fake()->create('licence.pdf', 20, 'application/pdf'),
            ])->assertRedirect();
        }

        $this->assertSame('completed', Task::query()->where('policy_id', $policy->id)->firstOrFail()->status->value);
        $this->assertSame(0, PolicyDocumentRequirement::query()->where('policy_id', $policy->id)->whereNull('document_id')->count());
        $this->assertSame(1, Document::query()->where('policy_id', $policy->id)->where('shared_on_portal', true)->count());

        $customer = Customer::query()->findOrFail($quotation->customer_id);
        $customer->forceFill(['portal_password' => 'portal-secret'])->save();
        auth()->logout();
        $this->post(route('portal.login.store'), [
            'email' => $customer->email,
            'password' => 'portal-secret',
        ])->assertRedirect(route('portal.home'));
        $this->get(route('portal.documents'))
            ->assertOk()
            ->assertSee('Proof of no claim bonus')
            ->assertDontSee('Driving licence — front — Casey Driver');

        $this->actingAs($alex)->post(route('policies.documents.store', $policy), [
            'requirement_id' => $shared->id,
            'file' => UploadedFile::fake()->create('notes.txt', 4, 'text/plain'),
        ])->assertSessionHasErrors('file');
    }

    /**
     * @return array{0: User, 1: Quotation}
     */
    private function sale(string $code): array
    {
        $brand = Brand::query()->where('code', $code)->firstOrFail();
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $alex->forceFill(['current_brand_id' => $brand->id])->save();
        $product = Product::query()->where('code', 'private_car')->firstOrFail();

        $this->actingAs($alex)->withSession(['brand_id' => $brand->id])->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => 'casey.'.$code.'@example.com',
        ])->assertRedirect();
        $customer = Customer::query()->where('email', 'casey.'.$code.'@example.com')->firstOrFail();
        $this->actingAs($alex)->withSession(['brand_id' => $brand->id])->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => '2026-11-20',
        ])->assertRedirect();

        return [$alex, Quotation::query()->where('customer_id', $customer->id)->firstOrFail()];
    }
}

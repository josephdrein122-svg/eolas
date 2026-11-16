<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Document;
use App\Models\InsurancePolicy;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomerPortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    public function test_a_customer_can_only_open_their_own_policies_and_documents(): void
    {
        Storage::fake('local');

        $helen = Customer::withoutGlobalScopes()->where('email', 'helen.cartwright@example.com')->firstOrFail();
        $other = Customer::withoutGlobalScopes()->where('email', 'office@northquay.example')->firstOrFail();
        $helen->forceFill(['portal_password' => 'portal-secret'])->save();
        $otherPolicy = InsurancePolicy::withoutGlobalScopes()->where('customer_id', $other->id)->firstOrFail();

        $own = Document::withoutGlobalScopes()->create([
            'brand_id' => $helen->brand_id,
            'customer_id' => $helen->id,
            'name' => 'Helen schedule',
            'disk' => 'local',
            'path' => 'documents/helen.pdf',
        ]);
        $foreign = Document::withoutGlobalScopes()->create([
            'brand_id' => $other->brand_id,
            'customer_id' => $other->id,
            'name' => 'North Quay schedule',
            'disk' => 'local',
            'path' => 'documents/north-quay.pdf',
        ]);
        Storage::disk('local')->put($own->path, 'helen-document');
        Storage::disk('local')->put($foreign->path, 'other-document');

        $this->get(route('portal.home'))->assertRedirect(route('portal.login'));

        $this->post(route('portal.login.store'), [
            'email' => $helen->email,
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');

        $this->post(route('portal.login.store'), [
            'email' => $helen->email,
            'password' => 'portal-secret',
        ])->assertRedirect(route('portal.home'));

        $this->get(route('portal.home'))
            ->assertOk()
            ->assertSee('Hello '.$helen->display_name)
            ->assertDontSee($otherPolicy->policy_number);

        $this->get(route('portal.policies'))
            ->assertOk()
            ->assertDontSee($otherPolicy->policy_number);

        $this->get(route('portal.documents'))
            ->assertOk()
            ->assertSee('Helen schedule')
            ->assertDontSee('North Quay schedule');

        $this->get(route('portal.documents.download', $foreign))->assertNotFound();
        $this->get(route('portal.documents.download', $own))->assertOk();

        $this->get(route('portal.support'))
            ->assertOk()
            ->assertSee('does not start a claim');
    }
}

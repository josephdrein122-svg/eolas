<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\PaymentStatus;
use App\Enums\PolicyStatus;
use App\Enums\QuoteStatus;
use App\Enums\QuoteWorkflowState;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\MotorQuoteAttempt;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\ReferenceSequence;
use App\Models\Role;
use App\Models\SimulatedPayment;
use App\Models\User;
use App\Support\BrokerReferenceStem;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SimulatedPurchaseTest extends TestCase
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

    public function test_simulated_payment_allocates_a_purchase_reference_once(): void
    {
        $this->assertSame('DRJX', BrokerReferenceStem::from(new Customer(['first_name' => 'Joe', 'last_name' => 'Drein'])));
        $this->assertSame('OBJX', BrokerReferenceStem::from(new Customer(['first_name' => 'José', 'last_name' => "O'Brien"])));
        $this->assertSame('OXPX', BrokerReferenceStem::from(new Customer(['first_name' => 'Pat', 'last_name' => 'O'])));

        [$agent, $quotation] = $this->selectedQuotation('joe.drein@example.com', '1012.93');
        $this->app['env'] = 'production';
        config(['eolas.payment_simulator' => true, 'eolas.demonstration_environment' => false]);
        $this->actingAs($agent)->get(route('quotations.purchase', $quotation))->assertForbidden();
        config(['eolas.demonstration_environment' => true]);
        $this->actingAs($agent)->get(route('quotations.purchase', $quotation))
            ->assertOk()
            ->assertSee('No money is taken on this screen')
            ->assertSee('All Sport Insurance')
            ->assertSee('1,012.93');
        $this->app['env'] = 'testing';

        $this->actingAs($agent)->post(route('quotations.handoff', $quotation), [
            'kind' => 'selected_insurer',
            'confirmed' => '1',
        ])->assertRedirect();
        $quotation->refresh();
        $this->assertSame('DRJX001', $quotation->simulated_broker_reference);

        [$sameAgent, $second] = $this->selectedQuotation('joe.drein.2@example.com', '880.00', $agent);
        $this->actingAs($sameAgent)->post(route('quotations.handoff', $second), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertRedirect();
        $this->assertSame('DRJX002', $second->fresh()->simulated_broker_reference);
        $this->assertNull($second->fresh()->purchased_broker_reference);
        $second->delete();

        [$sameAgent, $third] = $this->selectedQuotation('joe.drein.3@example.com', '770.00', $agent);
        $this->actingAs($sameAgent)->post(route('quotations.handoff', $third), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertRedirect();
        $this->assertSame('DRJX003', $third->fresh()->simulated_broker_reference);
        $this->assertSame(3, ReferenceSequence::query()->where('type', 'broker_handoff')->value('current'));

        $this->actingAs($agent)->post(route('quotations.purchase.store', $quotation), [
            'outcome' => 'declined',
            'idempotency_key' => 'decline-once',
        ])->assertRedirect();
        $quotation->refresh();
        $this->assertNull($quotation->purchased_broker_reference);
        $this->assertSame(PaymentStatus::Failed, $quotation->payment_status);
        $this->assertNotSame(QuoteWorkflowState::PurchaseSimulated, $quotation->workflow_state);
        $this->assertSame('declined', SimulatedPayment::query()->where('quotation_id', $quotation->id)->value('status'));
        $this->assertSame(0, InsurancePolicy::query()->where('quotation_id', $quotation->id)->count());

        $this->actingAs($agent)->post(route('quotations.purchase.store', $quotation), [
            'outcome' => 'cancelled',
            'idempotency_key' => 'cancel-once',
        ])->assertRedirect();
        $this->assertNull($quotation->fresh()->purchased_broker_reference);
        $this->assertSame(0, ReferenceSequence::query()->where('type', 'broker_purchase')->count());

        $this->actingAs($agent)->post(route('quotations.purchase.store', $quotation), [
            'outcome' => 'success',
            'idempotency_key' => 'success-once',
        ])->assertRedirect();
        $this->actingAs($agent)->post(route('quotations.purchase.store', $quotation), [
            'outcome' => 'success',
            'idempotency_key' => 'success-once',
        ])->assertRedirect();
        $this->actingAs($agent)->post(route('quotations.purchase.store', $quotation), [
            'outcome' => 'success',
            'idempotency_key' => 'success-again',
        ])->assertRedirect();

        $quotation->refresh();
        $this->assertSame('DRJX01 PC01', $quotation->purchased_broker_reference);
        $this->assertSame('DRJX001', $quotation->simulated_broker_reference);
        $this->assertSame(QuoteWorkflowState::PurchaseSimulated, $quotation->workflow_state);
        $this->assertSame(PaymentStatus::Confirmed, $quotation->payment_status);
        $this->assertSame(1, SimulatedPayment::query()->where('quotation_id', $quotation->id)->where('status', 'succeeded')->count());
        $this->assertTrue(SimulatedPayment::query()->where('status', 'succeeded')->value('simulated'));
        $this->assertSame(1, ReferenceSequence::query()->where('type', 'broker_purchase')->value('current'));
        $this->assertSame(1, InsurancePolicy::query()->where('quotation_id', $quotation->id)->count());
        $policy = InsurancePolicy::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertTrue($policy->simulated);
        $this->assertSame(PolicyStatus::Simulated, $policy->status);
        $this->assertSame('SIM-'.$quotation->reference, $policy->policy_number);
        $this->assertNotSame(PolicyStatus::Live, $policy->status);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('DRJX01 PC01')
            ->assertSee('Payment successful')
            ->assertSee('DRJX001')
            ->assertSee('Broker Ref');
        $this->actingAs($agent)->get(route('quotations.index'))
            ->assertOk()
            ->assertSee('DRJX01 PC01');
        $this->actingAs($agent)->get(route('customers.show', $quotation->customer))
            ->assertOk()
            ->assertSee('DRJX01 PC01')
            ->assertSee($policy->policy_number)
            ->assertSee('New quotation');
        $this->actingAs($agent)->get(route('policies.index'))
            ->assertOk()
            ->assertSee($policy->policy_number)
            ->assertSee('Active');
        $this->actingAs($agent)->get(route('quotations.new', ['customer' => $quotation->customer_id, 'product' => 'private_car']))
            ->assertOk()
            ->assertSee('Joe')
            ->assertSee('Drein');
        $policy->forceDelete();
        $this->artisan('policies:reconcile-simulated')->assertSuccessful();
        $this->assertSame(1, InsurancePolicy::query()->where('simulated_payment_id', $policy->simulated_payment_id)->count());
        $this->artisan('policies:reconcile-simulated')->assertSuccessful();
        $this->assertSame(1, InsurancePolicy::query()->where('simulated_payment_id', $policy->simulated_payment_id)->count());
        $this->app['env'] = 'production';
        config(['eolas.payment_simulator' => false, 'eolas.demonstration_environment' => false]);
        $this->artisan('policies:reconcile-simulated')->assertFailed();

        Http::assertNothingSent();
    }

    /**
     * @return array{0: User, 1: Quotation}
     */
    private function selectedQuotation(string $email, string $premium, ?User $agent = null): array
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent ??= $this->staff('sales-agent', $allSport);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => $email,
            'confirm_not_duplicate' => '1',
        ])->assertRedirect();
        $customer = Customer::query()->where('email', $email)->firstOrFail();
        $quotation = Quotation::query()->where('customer_id', $customer->id)->latest('created_at')->firstOrFail();
        $attempt = MotorQuoteAttempt::query()->create([
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion->id,
            'brand_id' => $allSport->id,
            'attempt_number' => 1,
            'status' => 'quoted',
            'risk_xml' => '<Risk></Risk>',
        ]);
        $option = $quotation->latestVersion->options()->create([
            'status' => QuoteStatus::Draft,
            'outcome' => InsurerOutcome::Quoted,
            'total' => $premium,
            'excess' => '350.00',
            'currency' => 'GBP',
            'external_reference' => 'RIV-TEST',
            'response_data' => [
                'attempt_id' => $attempt->id,
                'insurer_name' => 'ABC Insurance',
                'scheme' => 'ABC1',
                'sequence' => '243',
                'quote_reference' => 'RIV-TEST',
            ],
        ]);
        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), [
            'option' => $option->id,
        ])->assertRedirect();

        return [$agent, $quotation->fresh()];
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

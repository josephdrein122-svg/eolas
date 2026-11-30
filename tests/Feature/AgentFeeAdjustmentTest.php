<?php

namespace Tests\Feature;

use App\Enums\ESignPackStatus;
use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Enums\TaskStatus;
use App\Models\Brand;
use App\Models\BrokerLossPolicy;
use App\Models\BrokerSchemeControl;
use App\Models\Customer;
use App\Models\DiscountApproval;
use App\Models\DiscountApprovalAudit;
use App\Models\ESignPack;
use App\Models\InsurancePolicy;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\PricingRule;
use App\Models\Product;
use App\Models\ProviderScheme;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\SalesAuthority;
use App\Models\SimulatedPayment;
use App\Models\Task;
use App\Models\User;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Services\Insurance\InsurancePolicyService;
use App\Services\Pricing\SchemeCatalogue;
use App\Services\Quotes\PublicQuoteJourney;
use App\Services\Sales\CustomerOfferGate;
use App\Services\Underwriting\CustomerQuotationAcceptance;
use App\Services\Underwriting\ESignPackBuilder;
use App\Services\Underwriting\ESignSigning;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AgentFeeAdjustmentTest extends TestCase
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

    public function test_an_authorised_scheme_discount_applies_to_an_ordinary_agent_without_an_approval(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $this->control($option, 'discount', 'percent', '10.00', 'commission', '120.00');
        $this->assertSame(0, SalesAuthority::query()->where('brand_id', $brand->id)->where('user_id', $agent->id)->count());

        $priced = app(QuotedCustomerPrice::class)->explain($option->fresh());
        $this->assertSame('1080.00', $priced['customer_total']);
        $this->assertSame('1200.00', $priced['original_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertSame('10% discount included', $priced['adjustment_label']);
        $this->assertSame(0, DiscountApproval::query()->count());

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $option->quoteVersion->quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('£1,080.00')
            ->assertSee('10% discount included')
            ->assertSee('Insurer price £1,200.00')
            ->assertDontSee('Manager approval required');
    }

    public function test_an_active_pricing_rule_applies_without_a_per_agent_approval(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $this->rule($brand, $this->scheme($option));

        $priced = app(QuotedCustomerPrice::class)->explain($option->fresh());
        $this->assertSame('1175.00', $priced['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertSame(0, DiscountApproval::query()->count());

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $option->quoteVersion->quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('£25 discount included')
            ->assertDontSee('Request discount');
    }

    public function test_a_draft_scheme_adjustment_does_not_change_the_customer_price(): void
    {
        [, , $option] = $this->desk();
        $this->control($option, 'discount', 'percent', '10.00', 'commission', '120.00', [
            'adjustment_status' => 'draft',
            'approved_at' => null,
        ]);

        $priced = app(QuotedCustomerPrice::class)->explain($option->fresh());
        $this->assertSame('1200.00', $priced['customer_total']);
        $this->assertFalse($priced['adjustment_applied']);
        $this->assertSame(0, DiscountApproval::query()->count());
    }

    public function test_an_agent_can_save_a_negative_fee_before_approval_and_a_resave_does_not_duplicate_the_task(): void
    {
        [, $agent, $option] = $this->desk('150.00');
        $quotation = $option->quoteVersion->quotation;
        $policies = InsurancePolicy::query()->count();

        $this->actingAs($agent)
            ->post(route('quotations.fee-adjustments.store', $quotation), ['option' => $option->id, 'amount' => '-100.00'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Saved — Awaiting manager approval');

        $option->refresh();
        $approval = DiscountApproval::query()->where('adjustment', 'fee')->firstOrFail();
        $priced = app(QuotedCustomerPrice::class)->explain($option);
        $this->assertSame('-100.00', (string) $option->agent_fee_adjustment);
        $this->assertSame('1200.00', $option->total);
        $this->assertSame('1200.00', $priced['customer_total']);
        $this->assertSame('1100.00', $priced['proposed_price']);
        $this->assertTrue($priced['pending_approval']);
        $this->assertSame('pending', $approval->status);
        $this->assertSame('100.00', (string) $approval->adjustment_amount);
        $this->assertSame('broker_fee', $approval->funding_source);
        $this->assertSame(QuoteStatus::Draft, $quotation->fresh()->status);
        $this->assertSame($policies, InsurancePolicy::query()->count());
        $this->assertSame(1, Task::query()->where('title', 'Approve additional £100 price reduction')->count());

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('£1,100.00 — Proposed')
            ->assertSee('Standard approved customer price £1,200.00')
            ->assertSee('£100 additional reduction — Awaiting manager approval')
            ->assertSee('value="-100.00"', false);

        $this->actingAs($agent)
            ->post(route('quotations.fee-adjustments.store', $quotation), ['option' => $option->id, 'amount' => '-100.00'])
            ->assertRedirect();

        $this->assertSame(1, DiscountApproval::query()->where('adjustment', 'fee')->count());
        $this->assertSame(1, Task::query()->where('title', 'Approve additional £100 price reduction')->count());
        $this->assertTrue(DiscountApprovalAudit::query()->where('discount_approval_id', $approval->id)->where('action', 'updated')->exists());
        $this->assertSame('-100.00', (string) $option->fresh()->agent_fee_adjustment);
    }

    public function test_payment_checkout_signature_and_policy_issue_stay_blocked_while_the_fee_is_pending(): void
    {
        [, $agent, $option] = $this->desk('150.00');
        $quotation = $option->quoteVersion->quotation;
        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), ['option' => $option->id])->assertRedirect();
        $this->actingAs($agent)->post(route('quotations.fee-adjustments.store', $quotation), [
            'option' => $option->id,
            'amount' => '-100.00',
        ])->assertRedirect();
        $policies = InsurancePolicy::query()->count();

        $this->actingAs($agent)
            ->get(route('quotations.purchase', $quotation))
            ->assertSessionHasErrors('price');
        $this->actingAs($agent)
            ->post(route('quotations.purchase.store', $quotation), ['outcome' => 'success', 'idempotency_key' => 'fee-pending'])
            ->assertSessionHasErrors('price');
        $this->actingAs($agent)
            ->post(route('quotations.simulated-payment', $quotation), [])
            ->assertSessionHasErrors('price');
        $this->assertPriceBlocked(fn () => app(ESignPackBuilder::class)->save($quotation->fresh(), $agent, [], false));
        $this->assertPriceBlocked(fn () => app(ESignPackBuilder::class)->prepareRequest(
            $quotation->fresh(),
            $agent,
            'customer@example.com',
            'Your quotation',
            'Please review this quotation.',
        ));
        $pack = $this->pack($quotation, $agent);
        $this->assertPriceBlocked(fn () => app(ESignSigning::class)->issue($pack, $agent));
        $this->actingAs($agent)
            ->post(route('quotations.esign.send', [$quotation, $pack]), ['confirm_recipient' => '1'])
            ->assertNotFound();

        $this->assertPriceBlocked(fn () => app(InsurancePolicyService::class)->create(['customer_id' => $quotation->customer_id], $quotation->fresh()));

        $quotation->current_step = 'review';
        $proposal = $quotation->latestVersion->proposal_data ?? [];
        $proposal['demonstration'] = false;
        $proposal['selection'] = ['insurer' => 'Eridge', 'result_source' => 'uat', 'demonstration' => false];
        $quotation->latestVersion->proposal_data = $proposal;
        $quotation->latestVersion->save();
        $quotation->save();

        try {
            app(PublicQuoteJourney::class)->beginPurchase($quotation->fresh());
            $this->fail('Checkout should stay blocked.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Manager approval is required before this reduced price can be paid or accepted.',
                $exception->errors()['price'][0],
            );
        }

        $this->assertSame('review', $quotation->fresh()->current_step);
        $offer = app(CustomerQuotationAcceptance::class)->offer($quotation->fresh());
        $this->assertTrue($offer['blocked']);
        $this->assertSame('This quotation cannot be accepted yet.', $offer['block_reason']);
        $this->assertSame($policies, InsurancePolicy::query()->count());
        $this->assertSame(0, SimulatedPayment::query()->count());

        $html = view('quote.partials.results', [
            'product' => 'taxi',
            'quotation' => $quotation->fresh(),
            'token' => 'customer-token',
        ])->render();
        $this->assertStringContainsString('£1,200.00', $html);
        $this->assertStringNotContainsString('Proposed', $html);
        $this->assertStringNotContainsString('Awaiting manager', $html);
        $this->assertStringNotContainsString('£1,100.00', $html);
    }

    public function test_a_manager_approval_applies_the_reduction_once_and_leaves_the_insurer_premium_unchanged(): void
    {
        [, $agent, $option] = $this->desk('150.00');
        $quotation = $option->quoteVersion->quotation;
        $policies = InsurancePolicy::query()->count();
        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), ['option' => $option->id]);
        $this->actingAs($agent)->post(route('quotations.fee-adjustments.store', $quotation), [
            'option' => $option->id,
            'amount' => '-100.00',
        ]);
        $approval = DiscountApproval::query()->where('adjustment', 'fee')->firstOrFail();
        $manager = User::query()->findOrFail($approval->assigned_to);

        $this->actingAs($agent)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), ['decision' => 'approved'])
            ->assertSessionHasErrors('decision');

        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), [
                'decision' => 'approved',
                'notes' => 'Agreed additional reduction',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'The adjustment was approved. The insurer premium is unchanged and no cover was bound.');

        $option->refresh();
        $priced = app(QuotedCustomerPrice::class)->explain($option);
        $selection = InsurerQuoteSelection::query()->where('quotation_id', $quotation->id)->whereNull('superseded_at')->firstOrFail();
        $this->assertSame('approved', $approval->fresh()->status);
        $this->assertSame($manager->id, $approval->fresh()->decided_by);
        $this->assertNotNull($approval->fresh()->decided_at);
        $this->assertSame('-100.00', (string) $option->agent_fee_adjustment);
        $this->assertSame('1100.00', $priced['customer_total']);
        $this->assertSame('1200.00', $option->total);
        $this->assertSame('1200.00', $priced['original_total']);
        $this->assertSame('1100.00', (string) $selection->annual_premium);
        $this->assertSame('1100.00', $selection->snapshot['approved_customer_price']);
        $this->assertSame(TaskStatus::Completed, $approval->fresh()->task->status);
        $this->assertTrue(DiscountApprovalAudit::query()->where('action', 'approved')->where('discount_approval_id', $approval->id)->exists());
        $this->assertNull(app(CustomerOfferGate::class)->denial($quotation->fresh()));
        $this->assertSame($policies, InsurancePolicy::query()->count());
        $this->assertSame(0, SimulatedPayment::query()->count());
    }

    public function test_rejection_keeps_the_audit_and_blocks_payment_until_the_agent_removes_the_fee(): void
    {
        [, $agent, $option] = $this->desk('150.00');
        $quotation = $option->quoteVersion->quotation;
        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), ['option' => $option->id]);
        $this->actingAs($agent)->post(route('quotations.fee-adjustments.store', $quotation), [
            'option' => $option->id,
            'amount' => '-100.00',
        ]);
        $approval = DiscountApproval::query()->where('adjustment', 'fee')->firstOrFail();
        $manager = User::query()->findOrFail($approval->assigned_to);

        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), [
                'decision' => 'rejected',
                'notes' => 'Not this time',
            ])
            ->assertRedirect();

        $priced = app(QuotedCustomerPrice::class)->explain($option->fresh());
        $this->assertSame('rejected', $approval->fresh()->status);
        $this->assertSame('-100.00', (string) $option->fresh()->agent_fee_adjustment);
        $this->assertSame('1200.00', $priced['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertTrue(DiscountApprovalAudit::query()->where('action', 'rejected')->exists());
        $this->assertNotNull(app(CustomerOfferGate::class)->denial($quotation->fresh()));

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('This reduction was rejected');

        $this->actingAs($agent)
            ->post(route('quotations.purchase.store', $quotation), ['outcome' => 'cancelled', 'idempotency_key' => 'still-blocked'])
            ->assertSessionHasErrors('price');

        $this->actingAs($agent)
            ->post(route('quotations.fee-adjustments.store', $quotation), ['option' => $option->id, 'amount' => '0'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Quotation saved. The insurer premium is unchanged.');

        $this->assertNull($option->fresh()->agent_fee_adjustment);
        $this->assertSame('rejected', $approval->fresh()->status);
        $this->assertNull(app(CustomerOfferGate::class)->denial($quotation->fresh()));
        $this->assertSame('1200.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);

        $this->actingAs($agent)
            ->post(route('quotations.purchase.store', $quotation), ['outcome' => 'cancelled', 'idempotency_key' => 'fee-cleared'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame(0, InsurancePolicy::query()->where('quotation_id', $quotation->id)->count());
    }

    public function test_changing_an_approved_fee_or_the_selected_insurer_requires_a_new_decision(): void
    {
        [, $agent, $option] = $this->desk('150.00');
        $quotation = $option->quoteVersion->quotation;
        $other = $this->option($quotation, 'ERS', 'ERS1', '900.00');
        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), ['option' => $option->id]);
        $this->actingAs($agent)->post(route('quotations.fee-adjustments.store', $quotation), [
            'option' => $option->id,
            'amount' => '-100.00',
        ]);
        $approval = DiscountApproval::query()->where('adjustment', 'fee')->firstOrFail();
        $manager = User::query()->findOrFail($approval->assigned_to);
        $this->actingAs($manager)->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), ['decision' => 'approved']);

        $this->actingAs($agent)
            ->post(route('quotations.fee-adjustments.store', $quotation), ['option' => $option->id, 'amount' => '-80.00'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Saved — Awaiting manager approval');

        $this->assertSame('superseded', $approval->fresh()->status);
        $replacement = DiscountApproval::query()->where('adjustment', 'fee')->where('status', 'pending')->firstOrFail();
        $this->assertSame('80.00', (string) $replacement->adjustment_amount);
        $this->assertNotSame($approval->id, $replacement->id);
        $this->assertSame('1200.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertNotNull(app(CustomerOfferGate::class)->denial($quotation->fresh()));

        $this->actingAs($manager)->post(route('quotations.discount-approvals.decide', [$quotation, $replacement]), ['decision' => 'approved']);
        $this->assertNull(app(CustomerOfferGate::class)->denial($quotation->fresh()));

        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), ['option' => $other->id])->assertRedirect();
        $this->assertSame('superseded', $replacement->fresh()->status);
        $this->assertSame('-80.00', (string) $option->fresh()->agent_fee_adjustment);
        $this->assertNull(app(CustomerOfferGate::class)->denial($quotation->fresh()));

        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), ['option' => $option->id])->assertRedirect();
        $this->assertNotNull(app(CustomerOfferGate::class)->denial($quotation->fresh()));
        $this->assertSame('1200.00', $option->fresh()->total);
    }

    public function test_a_negative_fee_cannot_use_another_brands_quotation(): void
    {
        [, , $option] = $this->desk('150.00');
        $harbour = Brand::query()->where('code', 'HBR')->firstOrFail();
        $outsider = $this->staff('sales-agent', $harbour, 'Harbour Agent');

        $this->actingAs($outsider)
            ->post(route('quotations.fee-adjustments.store', $option->quoteVersion->quotation), [
                'option' => $option->id,
                'amount' => '-100.00',
            ])
            ->assertNotFound();
        $this->assertSame(0, DiscountApproval::query()->count());
    }

    public function test_a_scheme_discount_and_an_approved_fee_are_not_applied_twice(): void
    {
        [, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $this->control($option, 'discount', 'percent', '10.00', 'commission', '220.00');
        $this->actingAs($agent)->post(route('quotations.fee-adjustments.store', $quotation), [
            'option' => $option->id,
            'amount' => '-100.00',
        ])->assertRedirect();
        $approval = DiscountApproval::query()->where('adjustment', 'fee')->firstOrFail();
        $this->assertSame('1080.00', (string) $approval->existing_price);
        $this->assertSame('980.00', (string) $approval->proposed_price);
        $this->assertSame('commission', $approval->funding_source);

        $manager = User::query()->findOrFail($approval->assigned_to);
        $this->actingAs($manager)->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), ['decision' => 'approved']);

        $priced = app(QuotedCustomerPrice::class)->explain($option->fresh());
        $this->assertSame('980.00', $priced['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertSame('120.00', $priced['commission_discount']);
        $this->assertStringContainsString('10% discount included', (string) $priced['adjustment_label']);
        $this->assertStringContainsString('£100 additional reduction included', (string) $priced['adjustment_label']);
    }

    public function test_an_unfunded_negative_fee_is_saved_for_manager_review(): void
    {
        [, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;

        $this->actingAs($agent)
            ->post(route('quotations.fee-adjustments.store', $quotation), ['option' => $option->id, 'amount' => '-100.00'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Saved — Loss-making adjustment requires approval');

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('value="-100.00"', false)
            ->assertSee('Saved — Loss-making adjustment requires approval')
            ->assertDontSee('Commission receivable');

        $approval = DiscountApproval::query()->where('adjustment', 'fee')->firstOrFail();
        $this->assertSame('-100.00', (string) $option->fresh()->agent_fee_adjustment);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertSame('1200.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);
        $this->assertSame('loss', $approval->funding_breakdown['path']);
        $this->assertSame('100.00', $approval->funding_breakdown['uncovered']);
        $this->assertTrue($approval->funding_breakdown['margin_unknown']);
        $this->assertSame(1, Task::query()->where('title', 'Approve loss-making £100 price reduction')->count());
        $this->assertSame(QuoteStatus::Draft, $quotation->fresh()->status);

        $this->actingAs($agent)
            ->post(route('quotations.fee-adjustments.store', $quotation), ['option' => $option->id, 'amount' => '-100.00'])
            ->assertRedirect();
        $this->assertSame(1, DiscountApproval::query()->where('adjustment', 'fee')->count());
        $this->assertSame(1, Task::query()->where('title', 'Approve loss-making £100 price reduction')->count());
    }

    public function test_an_authorised_manager_can_approve_a_loss_and_release_payment_without_changing_the_insurer_premium(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $this->permitLoss($brand);
        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), ['option' => $option->id]);
        $this->actingAs($agent)->post(route('quotations.fee-adjustments.store', $quotation), [
            'option' => $option->id,
            'amount' => '-100.00',
        ]);
        $approval = DiscountApproval::query()->where('adjustment', 'fee')->firstOrFail();
        $manager = User::query()->findOrFail($approval->assigned_to);
        $policies = InsurancePolicy::query()->count();

        $this->actingAs($agent)
            ->post(route('quotations.purchase.store', $quotation), ['outcome' => 'success', 'idempotency_key' => 'loss-pending'])
            ->assertSessionHasErrors('price');

        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), $this->lossDecision())
            ->assertRedirect()
            ->assertSessionHas('status', 'The adjustment was approved. The insurer premium is unchanged and no cover was bound.');

        $priced = app(QuotedCustomerPrice::class)->explain($option->fresh());
        $selection = InsurerQuoteSelection::query()->whereNull('superseded_at')->firstOrFail();
        $this->assertSame('approved', $approval->fresh()->status);
        $this->assertSame('1100.00', $priced['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertSame('100.00', $approval->fresh()->funding_breakdown['authorised_shortfall']);
        $this->assertSame('1100.00', (string) $selection->annual_premium);
        $this->assertSame('100.00', $selection->snapshot['broker_funded_shortfall']);
        $this->assertNull(app(CustomerOfferGate::class)->denial($quotation->fresh()));
        $this->assertSame($policies, InsurancePolicy::query()->count());

        $this->actingAs($agent)
            ->post(route('quotations.purchase.store', $quotation), ['outcome' => 'cancelled', 'idempotency_key' => 'loss-approved'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }

    public function test_a_manager_below_the_loss_limit_must_escalate_to_a_director(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $this->permitLoss($brand, ['manager_limit' => '40.00', 'director_required_above' => '40.00']);
        $this->actingAs($agent)->post(route('quotations.fee-adjustments.store', $quotation), [
            'option' => $option->id,
            'amount' => '-100.00',
        ]);
        $approval = DiscountApproval::query()->firstOrFail();
        $manager = User::query()->findOrFail($approval->assigned_to);

        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), $this->lossDecision())
            ->assertSessionHasErrors('decision');
        $this->assertSame('pending', $approval->fresh()->status);

        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), ['decision' => 'escalate'])
            ->assertRedirect();
        $this->assertSame('escalated', $approval->fresh()->status);
        $director = User::query()->findOrFail($approval->fresh()->assigned_to);

        $this->actingAs($director)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval->fresh()]), $this->lossDecision('Director authorised the retention loss'))
            ->assertRedirect();
        $this->assertSame('approved', $approval->fresh()->status);
        $this->assertSame('1100.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
    }

    public function test_a_loss_needs_a_commercial_reason_a_returned_remittance_review_and_budget_room(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $this->permitLoss($brand, ['monthly_budget' => '50.00']);
        $this->actingAs($agent)->post(route('quotations.fee-adjustments.store', $quotation), [
            'option' => $option->id,
            'amount' => '-100.00',
        ]);
        $approval = DiscountApproval::query()->firstOrFail();
        $manager = User::query()->findOrFail($approval->assigned_to);
        $this->assertTrue($approval->funding_breakdown['margin_unknown']);
        $this->assertNull($approval->funding_breakdown['remittance']);

        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), [
                'decision' => 'approved',
                'confirm_loss' => '1',
                'confirm_remittance' => '1',
                'acknowledge_review' => '1',
            ])
            ->assertSessionHasErrors('notes');

        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), [
                'decision' => 'approved',
                'notes' => 'Retain the customer after a complaint',
                'confirm_loss' => '1',
                'confirm_remittance' => '1',
            ])
            ->assertSessionHasErrors('acknowledge_review');

        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), $this->lossDecision())
            ->assertSessionHasErrors('decision');
        $this->assertSame('pending', $approval->fresh()->status);
        $this->assertSame('1200.00', $option->fresh()->total);
    }

    public function test_an_existing_approved_discount_is_not_counted_twice(): void
    {
        [, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        DiscountApproval::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'insurer_quote_option_id' => $option->id,
            'requested_by' => $agent->id,
            'adjustment' => 'discount',
            'calculation_basis' => 'amount',
            'existing_price' => '1200.00',
            'proposed_price' => '1050.00',
            'adjustment_amount' => '150.00',
            'insurer_total' => '1200.00',
            'funding_source' => 'commission',
            'reason' => 'Approved retention discount',
            'status' => 'approved',
            'decided_at' => now(),
            'within_authority' => false,
        ]);

        $this->actingAs($agent)->post(route('quotations.fee-adjustments.store', $quotation), [
            'option' => $option->id,
            'amount' => '-100.00',
        ])->assertRedirect();

        $fee = DiscountApproval::query()->where('adjustment', 'fee')->firstOrFail();
        $priced = app(QuotedCustomerPrice::class)->explain($option->fresh());
        $this->assertSame('approved', DiscountApproval::query()->where('adjustment', 'discount')->firstOrFail()->status);
        $this->assertSame('1050.00', (string) $fee->existing_price);
        $this->assertSame('950.00', (string) $fee->proposed_price);
        $this->assertSame('150.00', $fee->funding_breakdown['existing_agent_discount']);
        $this->assertSame('100.00', $fee->funding_breakdown['uncovered']);
        $this->assertSame('1050.00', $priced['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
    }

    public function test_a_prohibited_scheme_or_finance_rule_blocks_loss_approval(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $policy = $this->permitLoss($brand, ['prohibited_schemes' => ['EFCN']]);
        $this->actingAs($agent)->post(route('quotations.fee-adjustments.store', $quotation), [
            'option' => $option->id,
            'amount' => '-100.00',
        ]);
        $approval = DiscountApproval::query()->firstOrFail();
        $manager = User::query()->findOrFail($approval->assigned_to);

        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), $this->lossDecision())
            ->assertSessionHasErrors('decision');

        $policy->update(['prohibited_schemes' => [], 'finance_approval_required' => true]);
        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval->fresh()]), $this->lossDecision())
            ->assertSessionHasErrors('decision');
        $this->assertSame('pending', $approval->fresh()->status);

        $director = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();
        $this->actingAs($director)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval->fresh()]), $this->lossDecision('Finance director accepted the retention loss'))
            ->assertRedirect();
        $this->assertSame('approved', $approval->fresh()->status);
        $this->assertSame('1200.00', $option->fresh()->total);
    }

    public function test_an_accepted_quotation_keeps_its_recorded_price_when_a_fee_or_scheme_changes(): void
    {
        [$brand, $agent, $option] = $this->desk('150.00');
        $quotation = $option->quoteVersion->quotation;
        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), ['option' => $option->id]);
        $selection = InsurerQuoteSelection::query()->firstOrFail();
        $recorded = (string) $selection->annual_premium;
        $this->pack($quotation, $agent, ESignPackStatus::Signed);

        $this->actingAs($agent)
            ->post(route('quotations.fee-adjustments.store', $quotation), ['option' => $option->id, 'amount' => '-100.00'])
            ->assertSessionHasErrors('amount');
        $this->assertNull($option->fresh()->agent_fee_adjustment);
        $this->assertSame($recorded, (string) $selection->fresh()->annual_premium);
        $this->assertSame(0, DiscountApproval::query()->count());

        $this->control($option, 'discount', 'percent', '10.00', 'commission', '120.00');
        $this->actingAs($agent)
            ->post(route('quotations.recalculate-price', $quotation))
            ->assertSessionHasErrors('option');
        $this->assertSame($recorded, (string) $selection->fresh()->annual_premium);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertSame($brand->id, $quotation->brand_id);
    }

    public function test_a_positive_fee_is_saved_without_manager_approval(): void
    {
        [, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;

        $this->actingAs($agent)
            ->post(route('quotations.fee-adjustments.store', $quotation), ['option' => $option->id, 'amount' => '25.00'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Quotation saved. The insurer premium is unchanged.');

        $priced = app(QuotedCustomerPrice::class)->explain($option->fresh());
        $this->assertSame('25.00', (string) $option->fresh()->agent_fee_adjustment);
        $this->assertSame('1225.00', $priced['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertSame(0, DiscountApproval::query()->count());
        $this->assertNull(app(CustomerOfferGate::class)->denial($quotation->fresh()));
    }

    private function assertPriceBlocked(callable $action): void
    {
        try {
            $action();
            $this->fail('The unapproved reduced price should stay blocked.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'Manager approval is required before this reduced price can be paid or accepted.',
                $exception->errors()['price'][0],
            );
        }
    }

    /**
     * @return array{0: Brand, 1: User, 2: InsurerQuoteOption}
     */
    private function desk(?string $brokerFee = null): array
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand, 'Sam Agent');
        $customer = Customer::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-FEE-'.str_pad((string) (Customer::query()->count() + 1), 4, '0', STR_PAD_LEFT),
            'display_name' => 'Fee Customer',
            'status' => 'active',
        ]);
        $quotation = Quotation::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'customer_id' => $customer->id,
            'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
            'reference' => 'QTE-FEE-'.str_pad((string) (Quotation::query()->count() + 1), 4, '0', STR_PAD_LEFT),
            'status' => 'draft',
            'source' => 'agent',
            'inception_date' => '2026-12-01',
            'currency' => 'GBP',
            'created_by' => $agent->id,
        ]);
        $quotation->versions()->create([
            'version_number' => 1,
            'status' => 'draft',
            'proposal_data' => ['answers' => [[
                'postcode' => 'TQ4 7AB',
                'date_of_birth' => '1989-06-01',
                'licensing_authority' => 'Torbay',
                'year' => '2020',
            ]]],
        ]);
        $option = $this->option($quotation->fresh(), 'Eridge', 'EFCN', '1200.00', $brokerFee);

        return [$brand, $agent, $option];
    }

    private function option(Quotation $quotation, string $insurer, string $scheme, string $total, ?string $brokerFee = null): InsurerQuoteOption
    {
        $option = $quotation->latestVersion->options()->create([
            'status' => 'quoted',
            'outcome' => InsurerOutcome::Quoted,
            'provider' => 'nvt',
            'result_source' => 'uat',
            'gross_premium' => $total,
            'ipt' => '0.00',
            'broker_fee' => $brokerFee,
            'total' => $total,
            'currency' => 'GBP',
            'response_data' => [
                'insurer_name' => $insurer,
                'scheme' => $insurer,
                'scheme_id' => $scheme,
            ],
        ]);
        $proposal = $quotation->latestVersion->proposal_data ?? [];
        $results = $proposal['insurer_results'] ?? [];
        $results[] = [
            'status' => 'quoted',
            'premium' => $total,
            'insurer' => $insurer,
            'scheme' => $insurer,
            'scheme_id' => $scheme,
            'provider' => 'nvt',
            'result_source' => 'uat',
        ];
        $proposal['insurer_results'] = $results;
        $quotation->latestVersion->proposal_data = $proposal;
        $quotation->latestVersion->save();

        return $option;
    }

    private function pack(Quotation $quotation, User $agent, ESignPackStatus $status = ESignPackStatus::Draft): ESignPack
    {
        return ESignPack::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'customer_id' => $quotation->customer_id,
            'version_number' => 1,
            'reference' => 'ESN-FEE-'.ESignPack::query()->count(),
            'status' => $status,
            'risk_hash' => hash('sha256', 'fee-'.$quotation->id),
            'snapshot' => ['facts' => ['customer_premium' => '1200.00']],
            'document_ids' => [],
            'created_by' => $agent->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function control(InsurerQuoteOption $option, string $direction, string $basis, string $value, string $funding, string $limit, array $overrides = []): BrokerSchemeControl
    {
        $scheme = $this->scheme($option);
        $quotation = $option->quoteVersion->quotation;
        $attributes = [
            'brand_id' => $quotation->brand_id,
            'active' => true,
            'new_business' => true,
            'renewals' => true,
            'agent_available' => true,
            'customer_available' => true,
            'referral_only' => false,
            'adjustment_direction' => $direction,
            'adjustment_basis' => $basis,
            'adjustment_value' => $value,
            'adjustment_status' => 'active',
            'funding_source' => $funding,
            'permitted_limit' => $limit,
            'approved_at' => now(),
            ...$overrides,
        ];

        return $scheme->control()->create($attributes);
    }

    private function scheme(InsurerQuoteOption $option): ProviderScheme
    {
        $option->loadMissing('quoteVersion.quotation.product');
        $quotation = $option->quoteVersion->quotation;
        $response = $option->response_data;

        return ProviderScheme::query()->firstOrCreate(
            [
                'brand_id' => $quotation->brand_id,
                'provider_key' => app(SchemeCatalogue::class)->keyForQuote($option),
            ],
            [
                'provider' => $option->provider,
                'product_code' => $quotation->product->code,
                'insurer_name' => $response['insurer_name'],
                'scheme_code' => $response['scheme_id'],
                'scheme_name' => $response['scheme'],
                'discovery_status' => 'discovered',
                'source_label' => 'Stored quotation response',
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function rule(Brand $brand, ProviderScheme $scheme, array $overrides = []): PricingRule
    {
        return PricingRule::query()->create([
            'brand_id' => $brand->id,
            'provider_scheme_id' => $scheme->id,
            'product_code' => 'taxi',
            'name' => 'TQ4 discount',
            'rule_type' => 'postcode_discount',
            'status' => 'active',
            'priority' => 10,
            'condition_field' => 'postcode_district',
            'condition_operator' => 'eq',
            'condition_value' => 'TQ4',
            'action' => 'discount',
            'calculation_basis' => 'amount',
            'adjustment_value' => '25.00',
            'funding_source' => 'commission',
            'permitted_limit' => '25.00',
            'audience' => 'both',
            'approved_at' => now(),
            ...$overrides,
        ]);
    }

    private function staff(string $role, Brand $brand, string $name): User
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function permitLoss(Brand $brand, array $overrides = []): BrokerLossPolicy
    {
        return BrokerLossPolicy::query()->create([
            'brand_id' => $brand->id,
            'permitted' => true,
            'manager_limit' => '150.00',
            'director_limit' => '1000.00',
            'monthly_budget' => '5000.00',
            'reason_required' => true,
            'finance_approval_required' => false,
            'prohibited_products' => [],
            'prohibited_schemes' => [],
            ...$overrides,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function lossDecision(string $reason = 'Retain this customer after a service complaint'): array
    {
        return [
            'decision' => 'approved',
            'notes' => $reason,
            'confirm_loss' => '1',
            'confirm_remittance' => '1',
            'acknowledge_review' => '1',
        ];
    }
}

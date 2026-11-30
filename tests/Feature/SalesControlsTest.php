<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\TaskStatus;
use App\Models\Brand;
use App\Models\BrokerReferral;
use App\Models\Customer;
use App\Models\DiscountApproval;
use App\Models\DiscountApprovalAudit;
use App\Models\InsurancePolicy;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\PricingRule;
use App\Models\Product;
use App\Models\ProviderScheme;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\SalesAuthority;
use App\Models\Task;
use App\Models\User;
use App\Services\Commercial\QuotedCustomerPrice;
use App\Services\Pricing\SchemeCatalogue;
use App\Services\Quotes\PublicQuoteJourney;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SalesControlsTest extends TestCase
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

    public function test_an_agent_cannot_grant_sales_authority_and_a_manager_can(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand, 'Sam Agent');
        $manager = $this->staff('product-manager', $brand, 'Pricing Manager');
        $role = Role::query()->where('slug', 'sales-agent')->firstOrFail();

        $this->actingAs($agent)
            ->post(route('pricing.sales.store'), ['scope' => 'user', 'user_id' => $agent->id, 'max_fixed_discount' => '999'])
            ->assertForbidden();
        $this->assertSame(0, SalesAuthority::query()->count());

        $this->actingAs($manager)
            ->post(route('pricing.sales.store'), [
                'scope' => 'role',
                'role_id' => $role->id,
                'max_fixed_discount' => '50',
                'authorise_quotes' => '1',
            ])
            ->assertRedirect(route('pricing.index', ['section' => 'sales']));

        $this->actingAs($manager)
            ->get(route('pricing.index', ['section' => 'sales']))
            ->assertOk()
            ->assertSee('Maximum fixed discount')
            ->assertSee('Role Sales Agent')
            ->assertSee('£50.00');

        $other = $this->staff('product-manager', Brand::query()->where('code', 'HBR')->firstOrFail(), 'Harbour Manager');
        $this->actingAs($other)
            ->get(route('pricing.index', ['section' => 'sales']))
            ->assertOk()
            ->assertDontSee('Role Sales Agent');
    }

    public function test_a_discount_inside_authority_changes_only_the_customer_price(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $this->grant($brand, 'role', Role::query()->where('slug', 'sales-agent')->value('id'), ['max_fixed_discount' => '50.00']);
        $policies = InsurancePolicy::query()->count();

        $this->actingAs($agent)
            ->post(route('quotations.discount-approvals.store', $option->quoteVersion->quotation), $this->discount($option, '40', 'Retained customer discount'))
            ->assertRedirect()
            ->assertSessionHas('status', 'The adjustment is within your authority and is included in the customer price. No cover was bound.');

        $priced = app(QuotedCustomerPrice::class)->explain($option->fresh());
        $this->assertSame('1160.00', $priced['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertSame($policies, InsurancePolicy::query()->count());
        $this->assertSame(0, InsurerQuoteSelection::query()->count());
        $this->assertSame(0, Task::query()->count());
    }

    public function test_a_discount_above_authority_needs_manager_approval_and_does_not_change_the_price(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $this->grant($brand, 'role', Role::query()->where('slug', 'sales-agent')->value('id'), ['max_fixed_discount' => '50.00']);

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('Fee adjustment');

        $this->actingAs($agent)
            ->post(route('quotations.discount-approvals.store', $quotation), $this->discount($option, '150', 'Large retained discount'))
            ->assertRedirect()
            ->assertSessionHas('status', 'Manager approval required.');

        $this->actingAs($agent)
            ->post(route('quotations.discount-approvals.store', $quotation), $this->discount($option, '150', 'Large retained discount'))
            ->assertSessionHasErrors('adjustment');

        $approval = DiscountApproval::query()->firstOrFail();
        $this->assertSame('pending', $approval->status);
        $this->assertSame('1200.00', (string) $approval->existing_price);
        $this->assertSame('1050.00', (string) $approval->proposed_price);
        $this->assertSame('150.00', (string) $approval->adjustment_amount);
        $this->assertSame('commission', $approval->funding_source);
        $this->assertSame('50.00', (string) $approval->authority_limit);
        $this->assertSame($agent->id, $approval->requested_by);
        $this->assertNotNull($approval->assigned_to);
        $this->assertNotNull($approval->task_id);
        $this->assertSame(1, Task::query()->where('title', 'Approve discount on '.$quotation->reference)->count());
        $assignee = User::query()->findOrFail($approval->assigned_to);
        $this->assertTrue($assignee->notifications->contains(fn ($note): bool => ($note->data['title'] ?? '') === 'Approval requested'));
        $this->assertSame('1200.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('Manager approval required.')
            ->assertSee('£1,200.00')
            ->assertSee('Proposed customer price');

        $this->actingAs($agent)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), ['decision' => 'approved'])
            ->assertSessionHasErrors('decision');
        $this->assertSame('pending', $approval->fresh()->status);
    }

    public function test_a_manager_can_approve_or_reject_without_binding_cover(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $manager = $this->staff('product-manager', $brand, 'Pricing Manager');
        $this->grant($brand, 'role', Role::query()->where('slug', 'sales-agent')->value('id'), ['max_fixed_discount' => '50.00']);
        $policies = InsurancePolicy::query()->count();

        $this->actingAs($agent)->post(route('quotations.discount-approvals.store', $quotation), $this->discount($option, '150', 'Large retained discount'));
        $approval = DiscountApproval::query()->firstOrFail();
        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), ['decision' => 'approved', 'notes' => 'Agreed for this renewal'])
            ->assertRedirect();

        $priced = app(QuotedCustomerPrice::class)->explain($option->fresh());
        $this->assertSame('1050.00', $priced['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);
        $this->assertSame('approved', $approval->fresh()->status);
        $this->assertSame($manager->id, $approval->fresh()->decided_by);
        $this->assertNotNull($approval->fresh()->decided_at);
        $this->assertSame(TaskStatus::Completed, $approval->fresh()->task->status);
        $this->assertSame($policies, InsurancePolicy::query()->count());
        $this->assertSame(0, InsurerQuoteSelection::query()->count());
        $this->assertTrue(DiscountApprovalAudit::query()->where('discount_approval_id', $approval->id)->where('action', 'approved')->exists());

        $this->actingAs($agent)
            ->post(route('quotations.discount-approvals.store', $quotation), $this->discount($option, '10', 'Second discount attempt'))
            ->assertSessionHasErrors('adjustment');
        $this->assertSame('1050.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);
    }

    public function test_a_manager_rejection_leaves_the_customer_price_unchanged(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $manager = $this->staff('product-manager', $brand, 'Pricing Manager');
        $this->grant($brand, 'role', Role::query()->where('slug', 'sales-agent')->value('id'), ['max_fixed_discount' => '50.00']);
        $this->actingAs($agent)->post(route('quotations.discount-approvals.store', $quotation), $this->discount($option, '150', 'Large retained discount'));
        $approval = DiscountApproval::query()->firstOrFail();

        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), ['decision' => 'rejected', 'notes' => 'Not this time'])
            ->assertRedirect();

        $this->assertSame('rejected', $approval->fresh()->status);
        $this->assertSame(TaskStatus::Completed, $approval->fresh()->task->status);
        $this->assertSame('1200.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);
    }

    public function test_expired_stale_and_cross_brand_approvals_are_refused(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $manager = $this->staff('product-manager', $brand, 'Pricing Manager');
        $this->grant($brand, 'role', Role::query()->where('slug', 'sales-agent')->value('id'), ['max_fixed_discount' => '50.00']);
        $this->actingAs($agent)->post(route('quotations.discount-approvals.store', $quotation), $this->discount($option, '150', 'Large retained discount'));
        $approval = DiscountApproval::query()->firstOrFail();
        $approval->forceFill(['expires_at' => now()->subDay()])->save();

        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), ['decision' => 'approved', 'notes' => 'Too late'])
            ->assertSessionHasErrors('decision');
        $this->assertSame('pending', $approval->fresh()->status);

        $approval->forceFill(['expires_at' => now()->addDay()])->save();
        $option->forceFill(['total' => '1300.00'])->save();
        $this->actingAs($manager)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), ['decision' => 'approved', 'notes' => 'Old price'])
            ->assertSessionHasErrors('decision');
        $this->assertSame('1300.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);

        $harbour = $this->staff('product-manager', Brand::query()->where('code', 'HBR')->firstOrFail(), 'Harbour Manager');
        $this->actingAs($harbour)
            ->post(route('quotations.discount-approvals.decide', [$quotation, $approval]), ['decision' => 'approved', 'notes' => 'Other brand'])
            ->assertNotFound();
    }

    public function test_an_insurer_decline_cannot_be_approved(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $option->forceFill(['outcome' => InsurerOutcome::Declined])->save();

        $this->actingAs($agent)
            ->post(route('quotations.discount-approvals.store', $quotation), $this->discount($option, '25', 'Discount a decline'))
            ->assertSessionHasErrors('option');
        $this->assertSame(0, DiscountApproval::query()->count());
    }

    public function test_an_individual_limit_replaces_the_role_limit(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $this->grant($brand, 'role', Role::query()->where('slug', 'sales-agent')->value('id'), ['max_fixed_discount' => '50.00']);
        $this->grant($brand, 'user', $agent->id, ['max_fixed_discount' => '10.00']);

        $this->actingAs($agent)
            ->post(route('quotations.discount-approvals.store', $option->quoteVersion->quotation), $this->discount($option, '40', 'Above the personal limit'))
            ->assertSessionHas('status', 'Manager approval required.');
        $this->assertSame('pending', DiscountApproval::query()->firstOrFail()->status);
        $this->assertSame('10.00', (string) DiscountApproval::query()->firstOrFail()->authority_limit);
    }

    public function test_a_stage_three_referral_blocks_until_a_manager_resolves_it(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $quotation->forceFill(['current_step' => 'summary'])->save();
        $manager = $this->staff('product-manager', $brand, 'Pricing Manager');
        $scheme = $this->scheme($option);
        $this->rule($brand, $scheme, [
            'name' => 'Torbay licensing referral',
            'rule_type' => 'licensing_referral',
            'condition_field' => 'licensing_authority',
            'condition_value' => 'Torbay',
            'action' => 'refer',
            'calculation_basis' => null,
            'adjustment_value' => null,
            'funding_source' => null,
            'permitted_limit' => null,
            'rationale' => 'The licensing authority needs a broker review.',
        ]);
        $this->storeResults($quotation, $option);
        $policies = InsurancePolicy::query()->count();

        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk()
            ->assertSee('View referral');
        $this->actingAs($agent)
            ->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']))
            ->assertOk();

        $referral = BrokerReferral::query()->firstOrFail();
        $this->assertSame(1, BrokerReferral::query()->count());
        $this->assertSame('open', $referral->status);
        $this->assertSame(1, Task::query()->where('title', 'Review referral on '.$quotation->reference)->count());
        $assignee = User::query()->findOrFail($referral->assigned_to);
        $this->assertTrue($assignee->notifications->contains(fn ($note): bool => ($note->data['title'] ?? '') === 'Referral opened'));

        $this->actingAs($agent)
            ->post(route('quotations.select-quote', $quotation), ['option' => $option->id])
            ->assertSessionHasErrors('option');
        $this->expectException(HttpException::class);
        try {
            app(PublicQuoteJourney::class)->selectResult($quotation->fresh(), 0);
        } finally {
            $this->assertSame(0, InsurerQuoteSelection::query()->count());
        }
    }

    public function test_a_manager_referral_decision_is_recorded_and_does_not_bind_cover(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $quotation->forceFill(['current_step' => 'summary', 'created_by' => $agent->id])->save();
        $manager = $this->staff('product-manager', $brand, 'Pricing Manager');
        $scheme = $this->scheme($option);
        $this->rule($brand, $scheme, [
            'name' => 'Torbay licensing referral',
            'rule_type' => 'licensing_referral',
            'condition_field' => 'licensing_authority',
            'condition_value' => 'Torbay',
            'action' => 'refer',
            'calculation_basis' => null,
            'adjustment_value' => null,
            'funding_source' => null,
            'permitted_limit' => null,
            'rationale' => 'The licensing authority needs a broker review.',
        ]);
        $this->storeResults($quotation, $option);
        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']));
        $referral = BrokerReferral::query()->firstOrFail();
        $policies = InsurancePolicy::query()->count();

        $this->actingAs($agent)
            ->post(route('quotations.referrals.decide', [$quotation, $referral]), ['decision' => 'approved', 'notes' => 'I approve myself'])
            ->assertSessionHasErrors('decision');

        $this->actingAs($manager)
            ->post(route('quotations.referrals.decide', [$quotation, $referral]), ['decision' => 'approved', 'notes' => 'Within broker authority'])
            ->assertRedirect();

        $this->assertSame('approved', $referral->fresh()->status);
        $this->assertSame(TaskStatus::Completed, $referral->fresh()->task->status);
        $this->assertGreaterThan(1, $referral->fresh()->events()->count());
        $this->actingAs($agent)
            ->post(route('quotations.select-quote', $quotation), ['option' => $option->id])
            ->assertRedirect();
        $this->assertSame(1, InsurerQuoteSelection::query()->count());
        $this->assertSame($policies, InsurancePolicy::query()->count());
        $this->assertSame('1200.00', $option->fresh()->total);
    }

    public function test_a_manager_cannot_approve_an_exclusion_or_a_decline(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $manager = $this->staff('product-manager', $brand, 'Pricing Manager');
        $scheme = $this->scheme($option);
        $this->rule($brand, $scheme, [
            'name' => 'Hide this scheme',
            'rule_type' => 'scheme_exclusion',
            'action' => 'exclude',
            'calculation_basis' => null,
            'adjustment_value' => null,
            'funding_source' => null,
            'permitted_limit' => null,
            'rationale' => 'This scheme is outside the brokerage appetite.',
        ]);
        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'results']));
        $referral = BrokerReferral::query()->where('kind', 'scheme_exclusion')->firstOrFail();

        $this->actingAs($manager)
            ->post(route('quotations.referrals.decide', [$quotation, $referral]), ['decision' => 'approved', 'notes' => 'Override the exclusion'])
            ->assertSessionHasErrors('decision');
        $this->actingAs($agent)
            ->post(route('quotations.select-quote', $quotation), ['option' => $option->id])
            ->assertSessionHasErrors('option');
        $this->assertSame(0, InsurerQuoteSelection::query()->count());

        $option->forceFill(['outcome' => InsurerOutcome::Declined])->save();
        $open = BrokerReferral::query()->create([
            'brand_id' => $brand->id,
            'quotation_id' => $quotation->id,
            'insurer_quote_option_id' => $option->id,
            'requested_by' => $agent->id,
            'assigned_to' => $manager->id,
            'kind' => 'manual_confirmation',
            'reason' => 'Please confirm this declined insurer.',
            'status' => 'open',
            'insurer_outcome' => 'declined',
        ]);
        $this->actingAs($manager)
            ->post(route('quotations.referrals.decide', [$quotation, $open]), ['decision' => 'approved', 'notes' => 'Override the decline'])
            ->assertSessionHasErrors('decision');
    }

    public function test_stage_three_rules_change_live_prices_only_when_authorised(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $quotation->forceFill(['current_step' => 'summary'])->save();
        $scheme = $this->scheme($option);
        $draft = $this->rule($brand, $scheme, ['status' => 'draft', 'approved_at' => null, 'name' => 'Draft postcode discount']);
        $this->assertSame('1200.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);

        $draft->forceFill(['status' => 'active', 'approved_at' => now()])->save();
        $this->assertSame('1175.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);
        $this->assertSame('1200.00', $option->fresh()->total);

        $this->actingAs($agent)
            ->post(route('quotations.discount-approvals.store', $quotation), $this->discount($option, '10', 'Stack another discount'))
            ->assertSessionHasErrors('adjustment');
        $this->assertSame('1175.00', app(QuotedCustomerPrice::class)->explain($option->fresh())['customer_total']);
    }

    public function test_an_authorised_exclusion_is_hidden_from_the_customer_and_cannot_be_selected(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $quotation->forceFill(['current_step' => 'summary'])->save();
        $scheme = $this->scheme($option);
        $this->rule($brand, $scheme, [
            'name' => 'Hide this scheme',
            'rule_type' => 'scheme_exclusion',
            'action' => 'exclude',
            'calculation_basis' => null,
            'adjustment_value' => null,
            'funding_source' => null,
            'permitted_limit' => null,
            'rationale' => 'This scheme is outside the brokerage appetite.',
        ]);
        $this->storeResults($quotation, $option);

        $this->actingAs($agent)
            ->post(route('quotations.select-quote', $quotation), ['option' => $option->id])
            ->assertSessionHasErrors('option');

        $html = view('quote.partials.results', [
            'product' => 'taxi',
            'quotation' => $quotation->fresh('latestVersion.options'),
            'token' => 'customer-token',
        ])->render();
        $this->assertStringContainsString('No insurer offered a price.', $html);
        $this->assertStringNotContainsString('Declined', $html);
        $this->assertStringNotContainsString('Select quote', $html);
    }

    public function test_the_customer_sees_a_review_message_without_internal_limits(): void
    {
        [$brand, , $option] = $this->desk();
        $quotation = $option->quoteVersion->quotation;
        $scheme = $this->scheme($option);
        $this->rule($brand, $scheme, [
            'name' => 'Torbay licensing referral',
            'rule_type' => 'licensing_referral',
            'condition_field' => 'licensing_authority',
            'condition_value' => 'Torbay',
            'action' => 'refer',
            'calculation_basis' => null,
            'adjustment_value' => null,
            'funding_source' => null,
            'permitted_limit' => null,
            'rationale' => 'Internal authority limit is fifty pounds.',
        ]);
        $this->storeResults($quotation, $option);

        $html = view('quote.partials.results', [
            'product' => 'taxi',
            'quotation' => $quotation->fresh('latestVersion.options'),
            'token' => 'customer-token',
        ])->render();

        $this->assertStringContainsString('Your quotation needs a little more information. Our team will review it.', $html);
        $this->assertStringNotContainsString('Manager referral required', $html);
        $this->assertStringNotContainsString('fifty pounds', $html);
        $this->assertStringNotContainsString('Select quote', $html);
    }

    public function test_an_agent_without_authority_to_offer_a_quote_cannot_select_it(): void
    {
        [$brand, $agent, $option] = $this->desk();
        $this->grant($brand, 'role', Role::query()->where('slug', 'sales-agent')->value('id'), [
            'authorise_quotes' => false,
            'product_codes' => ['private_car'],
        ]);

        $this->actingAs($agent)
            ->post(route('quotations.select-quote', $option->quoteVersion->quotation), ['option' => $option->id])
            ->assertSessionHasErrors('option');
        $this->assertSame(0, InsurerQuoteSelection::query()->count());
    }

    public function test_a_personal_block_stops_a_manager_activating_a_pricing_rule(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('product-manager', $brand, 'Pricing Manager');
        $this->grant($brand, 'user', $manager->id, ['activate_pricing_rules' => false]);
        $option = $this->quote($brand, $manager);
        $rule = $this->rule($brand, $this->scheme($option), ['status' => 'draft', 'approved_at' => null]);

        $this->actingAs($manager)
            ->post(route('pricing.rules.status', $rule), ['status' => 'active'])
            ->assertForbidden();
        $this->assertSame('draft', $rule->fresh()->status);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function grant(Brand $brand, string $scope, ?string $id, array $overrides = []): SalesAuthority
    {
        $key = match ($scope) {
            'role' => 'role:'.$id,
            'user' => 'user:'.$id,
            'team' => 'team:'.$id,
            default => 'brand',
        };

        return SalesAuthority::query()->create([
            'brand_id' => $brand->id,
            'scope' => $scope,
            'scope_key' => $key,
            'role_id' => $scope === 'role' ? $id : null,
            'user_id' => $scope === 'user' ? $id : null,
            'team_id' => $scope === 'team' ? $id : null,
            'max_fixed_discount' => '0.00',
            'authorise_quotes' => true,
            ...$overrides,
        ]);
    }

    /**
     * @return array{0: Brand, 1: User, 2: InsurerQuoteOption}
     */
    private function desk(): array
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand, 'Sam Agent');

        return [$brand, $agent, $this->quote($brand, $agent)];
    }

    /**
     * @return array<string, string>
     */
    private function discount(InsurerQuoteOption $option, string $value, string $reason): array
    {
        return [
            'option' => $option->id,
            'adjustment' => 'discount',
            'basis' => 'amount',
            'value' => $value,
            'reason' => $reason,
        ];
    }

    private function quote(Brand $brand, User $agent): InsurerQuoteOption
    {
        $suffix = strtoupper(substr(sha1($brand->code.uniqid('', true)), 0, 8));
        $customer = Customer::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'type' => 'individual',
            'reference' => 'CUS-SAL-'.$suffix,
            'status' => 'active',
            'display_name' => 'Sales Customer',
        ]);
        $quotation = Quotation::query()->create([
            'brand_id' => $brand->id,
            'legal_entity_id' => $brand->legal_entity_id,
            'customer_id' => $customer->id,
            'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
            'reference' => 'QTE-SAL-'.$suffix,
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

        return $quotation->fresh()->latestVersion->options()->create([
            'status' => 'quoted',
            'outcome' => InsurerOutcome::Quoted,
            'provider' => 'nvt',
            'result_source' => 'uat',
            'gross_premium' => '1200.00',
            'ipt' => '144.00',
            'total' => '1200.00',
            'currency' => 'GBP',
            'response_data' => [
                'insurer_name' => 'Eridge',
                'scheme' => 'Eridge',
                'scheme_id' => 'EFCN',
            ],
        ]);
    }

    private function storeResults(Quotation $quotation, InsurerQuoteOption $option): void
    {
        $response = $option->response_data;
        $proposal = $quotation->latestVersion->proposal_data ?? [];
        $proposal['insurer_results'] = [[
            'status' => 'quoted',
            'premium' => (string) $option->total,
            'insurer' => $response['insurer_name'],
            'scheme' => $response['scheme'],
            'scheme_id' => $response['scheme_id'],
            'provider' => 'nvt',
            'result_source' => 'uat',
        ]];
        $quotation->latestVersion->proposal_data = $proposal;
        $quotation->latestVersion->save();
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
}

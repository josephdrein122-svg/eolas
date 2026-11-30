<?php

namespace Tests\Feature;

use App\Enums\InsurerOutcome;
use App\Enums\QuoteStatus;
use App\Enums\QuoteWorkflowState;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\InsurerQuoteOption;
use App\Models\InsurerQuoteSelection;
use App\Models\MotorQuoteAttempt;
use App\Models\PrivateCarSaleSelection;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuoteHandoff;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuoteSelectionHandoffTest extends TestCase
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

    public function test_an_agent_can_select_a_stored_quote_and_simulate_a_broker_handoff(): void
    {
        [$agent, $quotation, $option, $attempt] = $this->quotedQuotation('1012.93', '400.00');
        $xml = $attempt->risk_xml;

        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), [
            'option' => $option->id,
        ])->assertRedirect(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'results',
        ]));

        $quotation->refresh();
        $option->refresh();
        $attempt->refresh();
        $selection = InsurerQuoteSelection::query()->where('quotation_id', $quotation->id)->whereNull('superseded_at')->firstOrFail();

        $this->assertSame(QuoteStatus::Draft, $quotation->status);
        $this->assertSame(QuoteWorkflowState::QuoteSelected, $quotation->workflow_state);
        $this->assertSame('ABC Insurance', $selection->insurer_name);
        $this->assertSame('1012.93', $selection->annual_premium);
        $this->assertSame('400.00', $selection->excess);
        $this->assertSame('RIV-CBF2X0500', $selection->snapshot['quote_reference']);
        $this->assertSame('243', $selection->snapshot['sequence']);
        $this->assertSame('1012.93', $option->total);
        $this->assertSame($xml, $attempt->risk_xml);
        $this->assertSame(1, MotorQuoteAttempt::query()->count());
        $this->assertSame(0, PrivateCarSaleSelection::query()->count());
        $this->assertNotNull(Activity::query()->where('event', 'quote.insurer_selected')->first());

        $this->actingAs($agent)->get(route('quotations.show', [
            'quotation' => $quotation,
            'journey' => 'guided',
            'step' => 'results',
        ]))->assertOk()
            ->assertSee('Selected: ABC Insurance')
            ->assertSee('1,012.93')
            ->assertSee('Continue to purchase')
            ->assertSee('Send to Broker')
            ->assertDontSee('Sent successfully to Open GI');

        $this->actingAs($agent)->get(route('quotations.index'))
            ->assertOk()
            ->assertSee('ABC Insurance')
            ->assertSee('1,012.93')
            ->assertSee('View ↗', false)
            ->assertDontSee('400.00')
            ->assertSee('Quote selected');

        $this->actingAs($agent)->post(route('quotations.handoff', $quotation), [
            'kind' => 'selected_insurer',
            'confirmed' => '1',
        ])->assertRedirect(route('quotations.show', $quotation));

        $quotation->refresh();
        $handoff = QuoteHandoff::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame(QuoteWorkflowState::BrokerTransferSimulated, $quotation->workflow_state);
        $this->assertSame('selected_insurer', $handoff->kind);
        $this->assertSame('simulated', $handoff->mode);
        $this->assertSame('awaiting_real_broker_transfer', $handoff->status);
        $this->assertSame('RIV-CBF2X0500', $handoff->quote_reference);
        $this->assertSame('243', $handoff->insurer_sequence);
        $this->assertFalse($handoff->snapshot['open_gi_accepted']);
        $this->assertFalse($handoff->snapshot['provider_called']);
        $this->assertSame($xml, $attempt->fresh()->risk_xml);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('ABC Insurance')
            ->assertSee('Broker handoff')
            ->assertSee('EXJX001')
            ->assertSee('Broker Ref')
            ->assertSee('RIV-CBF2X0500')
            ->assertDontSee('No Ionad code is waiting')
            ->assertDontSee('Sent successfully to Open GI')
            ->assertDontSee('Provider transfer confirmed')
            ->assertDontSee('@if', false)
            ->assertDontSee('@else', false)
            ->assertDontSee('@endif', false)
            ->assertDontSee('endif', false)
            ->assertDontSee('if ($quoteHandoff', false);
    }

    public function test_a_completed_risk_can_be_handed_off_without_selecting_an_insurer(): void
    {
        [$agent, $quotation, $option] = $this->quotedQuotation('1083.28', '350.00');

        $this->actingAs($agent)->post(route('quotations.handoff', $quotation), [
            'kind' => 'no_insurer',
        ])->assertSessionHasErrors('confirmed');
        $this->assertSame(0, QuoteHandoff::query()->count());

        $this->actingAs($agent)->post(route('quotations.handoff', $quotation), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertRedirect(route('quotations.show', $quotation));

        $quotation->refresh();
        $handoff = QuoteHandoff::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame(0, InsurerQuoteSelection::query()->count());
        $this->assertNull($handoff->insurer_quote_selection_id);
        $this->assertNull($handoff->quote_reference);
        $this->assertNull($handoff->insurer_sequence);
        $this->assertSame('no_insurer', $handoff->kind);
        $this->assertFalse($handoff->snapshot['open_gi_accepted']);
        $this->assertStringContainsString('sendToBroker', $handoff->snapshot['note']);
        $this->assertSame(QuoteWorkflowState::BrokerHandoffNoInsurer, $quotation->workflow_state);
        $this->assertSame(QuoteStatus::Draft, $quotation->status);
        $this->assertSame('1083.28', $option->fresh()->total);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Broker quotation required')
            ->assertSee('No insurer selected in Eòlas')
            ->assertSee('Broker handoff — no insurer selected');

        $this->actingAs($agent)->get(route('quotations.index'))
            ->assertOk()
            ->assertSee('Insurer not selected — broker quotation required')
            ->assertDontSee('1,083.28 annual premium');
    }

    public function test_placeholder_and_declined_responses_cannot_be_selected(): void
    {
        [$agent, $quotation] = $this->quotedQuotation('1012.93', '400.00');
        $version = $quotation->latestVersion;
        $placeholder = $version->options()->create([
            'status' => QuoteStatus::Draft,
            'outcome' => InsurerOutcome::Quoted,
            'total' => '1.12',
            'currency' => 'GBP',
            'response_data' => [
                'attempt_id' => MotorQuoteAttempt::query()->where('quotation_id', $quotation->id)->value('id'),
                'insurer_name' => 'First Underwriting',
                'pre_ipt_premium' => '1.00',
            ],
        ]);
        $declined = $version->options()->create([
            'status' => QuoteStatus::Draft,
            'outcome' => InsurerOutcome::Declined,
            'currency' => 'GBP',
            'response_data' => [
                'attempt_id' => MotorQuoteAttempt::query()->where('quotation_id', $quotation->id)->value('id'),
                'insurer_name' => 'ERS',
            ],
        ]);

        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), [
            'option' => $placeholder->id,
        ])->assertSessionHasErrors('option');
        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), [
            'option' => $declined->id,
        ])->assertSessionHasErrors('option');
        $this->assertSame(0, InsurerQuoteSelection::query()->count());
    }

    public function test_a_taxi_overview_can_change_the_stored_quote_from_the_insurer_list(): void
    {
        $brand = Brand::query()->where('code', 'RIV')->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'taxi')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Drein',
            'email' => 'joe.drein@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('source', 'agent')->latest('created_at')->firstOrFail();
        $attempt = MotorQuoteAttempt::query()->create([
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion->id,
            'brand_id' => $brand->id,
            'attempt_number' => 1,
            'status' => 'quoted',
            'risk_xml' => '<Risk><Person><Surname>Drein</Surname></Person></Risk>',
        ]);
        $selected = $quotation->latestVersion->options()->create([
            'status' => QuoteStatus::Draft,
            'outcome' => InsurerOutcome::Quoted,
            'total' => '1136.16',
            'excess' => '425.00',
            'currency' => 'GBP',
            'response_data' => [
                'attempt_id' => $attempt->id,
                'insurer_name' => 'Eridge',
                'scheme' => 'EFCN',
            ],
        ]);
        $alternative = $quotation->latestVersion->options()->create([
            'status' => QuoteStatus::Draft,
            'outcome' => InsurerOutcome::Quoted,
            'total' => '1570.00',
            'excess' => '500.00',
            'currency' => 'GBP',
            'response_data' => [
                'attempt_id' => $attempt->id,
                'insurer_name' => 'ERTi',
                'scheme' => 'ERSN',
            ],
        ]);

        $this->actingAs($agent)->post(route('quotations.select-quote', $quotation), [
            'option' => $selected->id,
        ])->assertRedirect();

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('href="#insurer-quotations"', false);

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'quotes']))
            ->assertOk()
            ->assertSee('id="insurer-quotations"', false)
            ->assertSee('ERTi')
            ->assertSee('name="option" value="'.$alternative->id.'"', false)
            ->assertSee('Use this quote')
            ->assertDontSee('name="option" value="'.$selected->id.'"', false);
    }

    public function test_the_simulation_stays_closed_when_the_configuration_is_off(): void
    {
        config(['integrations.providers.hosted_quotes.simulate_broker_handoff' => false]);
        [$agent, $quotation] = $this->quotedQuotation('1012.93', '400.00');

        $this->actingAs($agent)->post(route('quotations.handoff', $quotation), [
            'kind' => 'no_insurer',
            'confirmed' => '1',
        ])->assertForbidden();
        $this->assertSame(0, QuoteHandoff::query()->count());
    }

    /**
     * @return array{0: User, 1: Quotation, 2: InsurerQuoteOption, 3: MotorQuoteAttempt}
     */
    private function quotedQuotation(string $premium, string $excess): array
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Joe',
            'last_name' => 'Example',
            'email' => 'joe.example@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('source', 'agent')->latest('created_at')->firstOrFail();
        $attempt = MotorQuoteAttempt::query()->create([
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion->id,
            'brand_id' => $allSport->id,
            'attempt_number' => 1,
            'status' => 'quoted',
            'risk_xml' => '<Risk><Person><Surname>Example</Surname></Person></Risk>',
        ]);
        $option = $quotation->latestVersion->options()->create([
            'status' => QuoteStatus::Draft,
            'outcome' => InsurerOutcome::Quoted,
            'total' => $premium,
            'ipt' => '116.07',
            'excess' => $excess,
            'currency' => 'GBP',
            'external_reference' => 'RIV-CBF2X0500',
            'response_data' => [
                'attempt_id' => $attempt->id,
                'attempt_number' => 1,
                'insurer_name' => 'ABC Insurance',
                'scheme' => 'ABCI',
                'scheme_id' => '243',
                'sequence' => '243',
                'pre_ipt_premium' => '967.21',
                'diagnostic' => true,
            ],
        ]);

        return [$agent, $quotation, $option, $attempt];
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

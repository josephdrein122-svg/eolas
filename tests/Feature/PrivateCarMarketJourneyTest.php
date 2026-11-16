<?php

namespace Tests\Feature;

use App\Integrations\HostedQuotes\HostedQuotesExchange;
use App\Models\Brand;
use App\Models\HistoricalMarketQuote;
use App\Models\HistoricalMarketResponse;
use App\Models\ImportedEmail;
use App\Models\InsurancePolicy;
use App\Models\IntegrationAuditEvent;
use App\Models\PrivateCarMarketAction;
use App\Models\PrivateCarSaleSelection;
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
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PrivateCarMarketJourneyTest extends TestCase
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
        Mail::fake();
    }

    public function test_the_sale_journey_is_on_all_sport_private_car_and_not_on_the_other_brands(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'Alex', 'Morgan', 'alex.market@example.com');

        $this->actingAs($agent)
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('All Sport Private Car sale')
            ->assertSee('Check CTM')
            ->assertSee('Compare the Market integration is not connected.')
            ->assertSee('Click to copy Ionad code')
            ->assertSee('Send to Broker')
            ->assertSee('Unavailable')
            ->assertSee('Get Eòlas Opinion stays closed until Send to Broker')
            ->assertDontSee('Sent to Broker — Confirmed')
            ->assertDontSee(route('quotations.market.opinion', $quotation), false);

        [$rivieraAgent, $riviera] = $this->quotation('RIV', 'River', 'Agent', 'river.market@example.com');
        $this->actingAs($rivieraAgent)
            ->get(route('quotations.show', $riviera))
            ->assertOk()
            ->assertDontSee('All Sport Private Car sale')
            ->assertDontSee('Check CTM');

        [$got2Agent, $got2] = $this->quotation('G2I', 'Got', 'Agent', 'got2.market@example.com');
        $this->actingAs($got2Agent)
            ->get(route('quotations.show', $got2))
            ->assertOk()
            ->assertDontSee('Check CTM');
    }

    public function test_aggregator_and_broker_transfer_are_recorded_without_an_external_call(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'Casey', 'Brooks', 'casey.market@example.com');
        $exchange = app(HostedQuotesExchange::class);

        $this->actingAs($agent)->post(route('quotations.market.aggregator', $quotation))->assertRedirect();
        $this->actingAs($agent)->post(route('quotations.market.rating', $quotation))->assertRedirect();
        $this->actingAs($agent)->post(route('quotations.market.transfer', $quotation))->assertRedirect();
        $this->actingAs($agent)
            ->from(route('quotations.show', $quotation))
            ->post(route('quotations.market.opinion', $quotation))
            ->assertRedirect()
            ->assertSessionHasErrors('opinion');

        $this->assertSame(0, $exchange->soapCalls);
        $this->assertSame(0, IntegrationAuditEvent::query()->whereIn('operation', ['getQuote', 'sendToBroker', 'create-brooms'])->count());
        $this->assertFalse(config('integrations.providers.compare_the_market.enabled'));
        $this->assertSame(0, PrivateCarMarketAction::query()->where('quotation_id', $quotation->id)->where('kind', 'aggregator')->count());
        $this->assertSame(0, PrivateCarMarketAction::query()->where('kind', 'open_gi_rate')->count());
        $this->assertSame('not_authorised', PrivateCarMarketAction::query()->where('kind', 'broker_transfer')->value('status'));
        $this->assertNull(PrivateCarMarketAction::query()->where('kind', 'broker_transfer')->value('operation'));

        $this->actingAs($agent)
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Compare the Market integration is not connected.')
            ->assertSee('Not sent — transfer contract not verified')
            ->assertSee('Unavailable')
            ->assertDontSee('Sent to Broker — Confirmed');
    }

    public function test_opinion_uses_stored_history_for_this_broker_and_a_small_sample_has_no_average(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'Drew', 'Lane', 'drew.market@example.com');
        $this->completeRisk($agent, $quotation);
        $quotation->refresh();
        $this->history($quotation->brand_id, 'Harbour Lane', [1000, 1100, 1200]);
        $this->history($quotation->brand_id, 'Harbour Lane', [9], 'unknown');
        $this->history($quotation->brand_id, 'Harbour Lane', [1], 'quoted', false);
        $this->history($quotation->brand_id, 'Harbour Lane', [2], 'quoted', true, now()->subYears(2)->toDateString());
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $this->history($riviera->id, 'Other Broker Market', [9]);
        $this->confirmTransfer($quotation, $agent);

        $this->actingAs($agent)
            ->from(route('quotations.show', $quotation))
            ->post(route('quotations.market.opinion', $quotation))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($agent)
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Limited historical observation: Harbour Lane')
            ->assertSee('Limited data — not a prediction.')
            ->assertSee('£1,100.00')
            ->assertSee('Historical average — not a live quote')
            ->assertSee('Comparable cases: 3')
            ->assertDontSee('Other Broker Market');

        [$smallAgent, $small] = $this->quotation('HBR', 'Sam', 'Small', 'sam.small@example.com');
        $this->completeRisk($smallAgent, $small, 'Professional golfer');
        $small->refresh();
        $this->history($small->brand_id, 'Thin Market', [500], 'quoted', true, null, 'Professional golfer');
        $this->confirmTransfer($small, $smallAgent);

        $this->actingAs($smallAgent)->post(route('quotations.market.opinion', $small))->assertRedirect();

        $this->actingAs($smallAgent)
            ->get(route('quotations.show', $small))
            ->assertOk()
            ->assertSee('Limited data — not a prediction.')
            ->assertSee('Not calculated')
            ->assertDontSee('£500.00');
    }

    public function test_email_insurer_prepares_a_draft_and_only_an_agent_confirmation_marks_it_sent(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'Erin', 'Cole', 'erin.market@example.com');
        $this->completeRisk($agent, $quotation);
        $contact = $this->contact($agent, 'Harbour Lane');

        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$contact],
        ])->assertRedirect();
        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [$contact],
        ])->assertRedirect();

        $submission = UnderwriterSubmission::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame(1, UnderwriterSubmission::query()->where('quotation_id', $quotation->id)->count());
        $this->assertSame($quotation->latestVersion?->id, $submission->quote_version_id);
        $this->assertSame('draft', $submission->delivery_evidence ?? 'draft');
        $this->assertStringStartsWith('Private Car Quotation Request — '.$quotation->reference, (string) $submission->subject);
        $this->assertStringNotContainsString('Licence number:', (string) $submission->body);
        $versionId = $submission->quote_version_id;

        $this->actingAs($agent)->put(route('quotations.submissions.update', [$quotation, $submission]), [
            'subject' => 'Development draft for Harbour Lane',
            'body' => 'Please quote this All Sport Private Car enquiry. Development data only.',
        ])->assertRedirect();
        $submission->refresh();
        $this->assertSame('Development draft for Harbour Lane', $submission->subject);
        $this->assertSame($versionId, $submission->quote_version_id);
        $this->assertNull($submission->submitted_on);

        $this->actingAs($agent)->post(route('quotations.submissions.sent', [$quotation, $submission]), [
            'submitted_on' => now()->toDateString(),
        ])->assertRedirect();

        $submission->refresh();
        $this->assertSame('agent_confirmed', $submission->delivery_evidence);
        $this->actingAs($agent)
            ->from(route('quotations.show', ['quotation' => $quotation, 'section' => 'submissions']))
            ->put(route('quotations.submissions.update', [$quotation, $submission]), [
                'subject' => 'Changed after sending',
                'body' => 'This edit must be rejected.',
            ])
            ->assertSessionHasErrors('body');
        $this->assertSame('Development draft for Harbour Lane', $submission->refresh()->subject);
        $this->assertNotSame('provider_confirmed', $submission->delivery_evidence);
        Mail::assertNothingSent();

        $this->actingAs($agent)->post(route('quotations.submissions.responses', [$quotation, $submission]), [
            'status' => 'quoted',
            'insurer_name' => 'Harbour Lane',
            'premium' => '1250.00',
            'compulsory_excess' => '250',
            'cover_type' => 'Comprehensive',
            'underwriter_reference' => 'HL-100',
            'notes' => 'Terms recorded from the underwriter reply.',
        ])->assertRedirect();

        $this->actingAs($agent)
            ->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Sent — agent confirmed')
            ->assertSee('£1,250.00')
            ->assertSee('Quoted')
            ->assertDontSee('Sent — provider confirmed');
    }

    public function test_recording_a_selected_insurer_does_not_issue_a_policy_and_a_new_version_retires_the_transfer(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'Noah', 'Price', 'noah.market@example.com');
        $this->completeRisk($agent, $quotation);
        $quotation->refresh();
        $this->confirmTransfer($quotation, $agent);

        $this->actingAs($agent)->post(route('quotations.market.sale', $quotation), [
            'insurer_name' => 'Harbour Lane',
            'scheme' => 'Sports private car',
            'source' => 'manual',
            'stage' => 'selected',
            'insurer_premium' => '1250',
            'ipt' => '150',
            'broker_fee' => '50',
            'total_customer_premium' => '1450',
            'excess' => '250',
            'cover' => 'Comprehensive',
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        $sale = PrivateCarSaleSelection::query()->where('quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame('Harbour Lane', $sale->insurer_name);
        $this->assertSame('selected', $sale->stage);
        $this->assertSame('not_issued', $sale->issuance_status);
        $this->assertSame('not_started', $sale->payment_status);
        $this->assertNull($sale->insurer_policy_reference);
        $this->assertSame(0, InsurancePolicy::query()->where('quotation_id', $quotation->id)->count());
        $this->actingAs($agent)->post(route('quotations.market.sale', $quotation), [
            'insurer_name' => 'Harbour Lane',
            'source' => 'manual',
            'stage' => 'issued',
        ])->assertSessionHasErrors('stage');

        $this->actingAs($agent)->put(route('quotations.private-car.update', $quotation), [
            'intent' => 'version',
            'risk' => [
                'registration' => 'AB12 CDE',
                'make' => 'Audi',
                'model' => 'A4',
                'occupation' => 'Athlete',
                'sporting_profession' => 'Professional cyclist',
                'convictions' => 'no',
                'claims' => 'yes',
                'claim_details' => 'Windscreen claim in 2024',
                'postcode' => 'PO1 1AA',
                'cover_type' => 'comprehensive',
                'inception_date' => now()->addWeek()->toDateString(),
            ],
        ])->assertRedirect();

        $this->assertNotNull(PrivateCarMarketAction::query()->where('quotation_id', $quotation->id)->where('kind', 'broker_transfer')->value('superseded_at'));
        $this->actingAs($agent)
            ->from(route('quotations.show', $quotation))
            ->post(route('quotations.market.opinion', $quotation))
            ->assertSessionHasErrors('opinion');
    }

    public function test_another_broker_cannot_use_the_all_sport_market_actions(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'Pat', 'Owner', 'pat.market@example.com');
        $riviera = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail());

        $this->post(route('quotations.market.transfer', $quotation))->assertRedirect('/');
        $this->actingAs($riviera)->post(route('quotations.market.transfer', $quotation))->assertNotFound();
        $this->actingAs($agent)->post(route('quotations.market.sale', $quotation), [])->assertSessionHasErrors(['insurer_name', 'source', 'stage']);
        $this->actingAs($agent)->post(route('quotations.market.exception', $quotation), [
            'reason' => 'The Open GI service could not be reached during this enquiry.',
        ])->assertForbidden();
        $manager = $this->staff('branch-manager', Brand::query()->where('code', 'HBR')->firstOrFail());
        $this->actingAs($manager)->post(route('quotations.market.exception', $quotation), [
            'reason' => 'The Open GI service could not be reached during this enquiry.',
        ])->assertRedirect();
        $this->assertSame('granted', PrivateCarMarketAction::query()->where('kind', 'opinion_exception')->value('status'));
        $this->assertNotSame('confirmed', PrivateCarMarketAction::query()->where('kind', 'broker_transfer')->value('status'));
    }

    /**
     * @param  list<int>  $premiums
     */
    private function history(string $brandId, string $insurer, array $premiums, string $outcome = 'quoted', bool $include = true, ?string $quotedOn = null, string $profession = 'Professional cyclist'): void
    {
        foreach ($premiums as $index => $premium) {
            $email = ImportedEmail::query()->create([
                'brand_id' => $brandId,
                'external_message_id' => $insurer.'-'.$outcome.'-'.$premium.'-'.$index.'-'.str()->random(6),
                'direction' => 'inbound',
                'sender_email' => 'underwriter@example.com',
                'recipients' => ['broker@example.com'],
                'subject' => 'Stored terms',
                'body' => 'Stored underwriter terms.',
                'attachments' => [],
                'import_source' => 'mailbox',
            ]);
            $quote = HistoricalMarketQuote::query()->create([
                'brand_id' => $brandId,
                'evidence_key' => $email->id,
                'product_code' => 'private_car',
                'risk' => ['sporting_profession' => $profession],
                'placement_outcome' => 'unknown',
            ]);
            HistoricalMarketResponse::query()->create([
                'brand_id' => $brandId,
                'historical_market_quote_id' => $quote->id,
                'imported_email_id' => $email->id,
                'sequence' => 1,
                'outcome' => $outcome,
                'insurer_name' => $insurer,
                'premium' => $premium,
                'quoted_on' => $quotedOn ?? now()->toDateString(),
                'include_in_intelligence' => $include,
                'confirmation' => $include ? 'verified' : 'provisional',
            ]);
        }
    }

    private function confirmTransfer(Quotation $quotation, User $agent): void
    {
        PrivateCarMarketAction::query()->create([
            'brand_id' => $quotation->brand_id,
            'quotation_id' => $quotation->id,
            'quote_version_id' => $quotation->latestVersion?->id,
            'kind' => 'broker_transfer',
            'status' => 'confirmed',
            'operation' => 'sendToBroker',
            'returned_reference' => 'STORED-ACK',
            'outcome' => ['verified' => true, 'note' => 'Inserted by the test. The web action cannot create this status.'],
            'initiated_by' => $agent->id,
            'occurred_at' => now(),
        ]);
    }

    /**
     * @return array{0: User, 1: Quotation}
     */
    private function quotation(string $code, string $first, string $last, string $email): array
    {
        $brand = Brand::query()->where('code', $code)->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $product = Product::query()->where('code', 'private_car')->firstOrFail();

        $this->actingAs($agent)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
        ])->assertRedirect();

        $customer = $brand->customers()->where('email', $email)->firstOrFail();
        $this->actingAs($agent)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        return [$agent, Quotation::query()->where('customer_id', $customer->id)->firstOrFail()];
    }

    private function completeRisk(User $agent, Quotation $quotation, string $profession = 'Professional cyclist'): void
    {
        $this->actingAs($agent)->put(route('quotations.private-car.update', $quotation), [
            'risk' => [
                'registration' => 'AB12 CDE',
                'make' => 'Audi',
                'model' => 'A4',
                'occupation' => 'Athlete',
                'sporting_profession' => $profession,
                'convictions' => 'no',
                'claims' => 'yes',
                'claim_details' => 'Windscreen claim in 2024',
                'postcode' => 'PO1 1AA',
                'cover_type' => 'comprehensive',
                'inception_date' => now()->addWeek()->toDateString(),
            ],
        ])->assertRedirect();
    }

    private function contact(User $agent, string $organisation): string
    {
        $manager = $this->staff('product-manager', Brand::query()->where('code', 'HBR')->firstOrFail());
        $privateCar = Product::query()->where('code', 'private_car')->firstOrFail();

        $this->actingAs($manager)->post(route('underwriters.store'), [
            'name' => $organisation,
            'kind' => 'mga',
            'product_ids' => [$privateCar->id],
            'occupations' => 'Professional sportspeople',
            'risk_appetite' => 'Sports private cars',
            'information_source' => 'Written appetite note dated 1 March 2026',
            'information_confirmed_on' => '2026-03-01',
            'status' => 'active',
        ])->assertRedirect();

        $record = UnderwriterOrganisation::query()->where('name', $organisation)->firstOrFail();

        $this->actingAs($manager)->post(route('underwriters.contacts.store', $record), [
            'name' => 'Pat Quinn',
            'email' => str($organisation)->slug().'@example.com',
            'information_source' => 'Confirmed by the MGA on 2 March 2026',
            'information_confirmed_on' => '2026-03-02',
            'status' => 'active',
        ])->assertRedirect();

        return (string) $record->contacts()->firstOrFail()->id;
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

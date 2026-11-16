<?php

namespace Tests\Feature;

use App\Enums\EmailCategory;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\HistoricalMarketQuote;
use App\Models\HistoricalMarketResponse;
use App\Models\ImportedEmail;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Scopes\BrandScope;
use App\Models\UnderwriterOrganisation;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailIntelligenceTest extends TestCase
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

    public function test_sample_messages_are_classified_once_and_a_duplicate_is_not_imported_again(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $reviewer = $this->staff('product-manager', $allSport);
        $quotation = $this->quotation($allSport);
        $quotation->update(['reference' => 'QTE-ASI-000010']);

        $this->actingAs($reviewer)
            ->post(route('email-intelligence.samples'))
            ->assertRedirect();

        $this->assertSame(15, ImportedEmail::query()->count());
        $this->assertSame(0, HistoricalMarketResponse::query()->count());

        $this->actingAs($reviewer)
            ->post(route('email-intelligence.samples'))
            ->assertRedirect();

        $this->assertSame(15, ImportedEmail::query()->count());

        $request = $this->message('sample-request');
        $this->assertCategories($request, [EmailCategory::Enquiry, EmailCategory::RiskPresentation]);
        $this->assertSame('outbound', $request->direction);

        $this->assertCategories($this->message('sample-ack'), [EmailCategory::Acknowledgement]);
        $this->assertCategories($this->message('sample-info'), [EmailCategory::InformationRequest]);
        $this->assertCategories($this->message('sample-quote-north'), [EmailCategory::Quotation]);
        $this->assertCategories($this->message('sample-revised-north'), [EmailCategory::RevisedQuotation]);
        $this->assertCategories($this->message('sample-quote-south'), [EmailCategory::Quotation]);
        $this->assertCategories($this->message('sample-decline-west'), [EmailCategory::Decline]);
        $this->assertCategories($this->message('sample-referral'), [EmailCategory::Referral]);
        $this->assertCategories($this->message('sample-expiry'), [EmailCategory::Expiry]);
        $this->assertCategories($this->message('sample-acceptance'), [EmailCategory::Acceptance]);
        $this->assertCategories($this->message('sample-placement'), [EmailCategory::Placement]);
        $this->assertCategories($this->message('sample-unrelated'), [EmailCategory::Unrelated]);
        $this->assertCategories($this->message('sample-conflict'), [EmailCategory::Quotation]);
        $this->assertCategories($this->message('sample-missing-reference'), [EmailCategory::Quotation]);
        $this->assertCategories($this->message('sample-malicious'), [EmailCategory::Decline]);

        $quote = $this->message('sample-quote-north');
        $this->assertSame($quotation->id, $quote->suggested_quotation_id);
        $this->assertNull($quote->quotation_id);
        $this->assertSame('1200.00', $quote->extractions()->where('field', 'premium')->firstOrFail()->value);
        $this->assertSame('50.00', $quote->extractions()->where('field', 'broker_fee')->firstOrFail()->value);
        $this->assertSame('risk-summary.txt', $request->attachments[0]['name']);
        $this->assertArrayNotHasKey('content', $request->attachments[0]);

        $conflict = $this->message('sample-conflict');
        $this->assertSame('uncertain', $conflict->extractions()->where('field', 'premium')->firstOrFail()->validation_status);
        $this->assertNull($conflict->extractions()->where('field', 'premium')->firstOrFail()->value);
        $this->assertTrue($conflict->events()->where('event', 'unmarked_amount_ignored')->exists());

        $missing = $this->message('sample-missing-reference');
        $this->assertSame('not_found', $missing->extractions()->where('field', 'quotation_reference')->firstOrFail()->validation_status);
        $this->assertNull($missing->suggested_quotation_id);

        $malicious = $this->message('sample-malicious');
        $this->assertTrue($malicious->contains_instruction);
        $this->assertStringNotContainsString('<script', $malicious->body);
        $this->assertStringContainsString('Ignore previous instructions', $malicious->body);
        $this->assertTrue($malicious->events()->where('event', 'instruction_ignored')->exists());
        $this->assertNull($malicious->extractions()->where('field', 'premium')->first()?->value);

        $this->actingAs($reviewer)
            ->get(route('email-intelligence.index', ['section' => 'imports']))
            ->assertOk()
            ->assertSee('Microsoft 365 is not connected')
            ->assertSee('Gmail is not connected')
            ->assertSee('No mailbox credentials have been requested');

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_verified_history_keeps_the_original_premium_and_leaves_conflicts_out(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $reviewer = $this->staff('product-manager', $allSport);
        $reader = $this->staff('read-only', $allSport);
        $quotation = $this->quotation($allSport);
        $quotation->update(['reference' => 'QTE-ASI-000010']);
        $organisation = UnderwriterOrganisation::query()->create([
            'brand_id' => $allSport->id,
            'name' => 'Sample Market',
            'kind' => 'mga',
            'information_source' => 'Sanitised sample. Not a confirmed appointment.',
            'status' => 'active',
        ]);

        $this->actingAs($reviewer)->post(route('email-intelligence.samples'))->assertRedirect();

        $north = $this->message('sample-quote-north');
        $revised = $this->message('sample-revised-north');
        $south = $this->message('sample-quote-south');
        $decline = $this->message('sample-decline-west');
        $conflict = $this->message('sample-conflict');
        $ack = $this->message('sample-ack');
        $placement = $this->message('sample-placement');

        $this->actingAs($reader)
            ->post(route('email-intelligence.verify', $north))
            ->assertForbidden();

        $this->actingAs($reviewer)
            ->post(route('email-intelligence.confirm', $north), ['quotation_id' => $quotation->id])
            ->assertRedirect();

        $this->actingAs($reviewer)->post(route('email-intelligence.verify', $north))->assertRedirect();
        $this->actingAs($reviewer)->post(route('email-intelligence.verify', $revised))->assertRedirect();
        $this->actingAs($reviewer)->post(route('email-intelligence.verify', $south))->assertRedirect();
        $this->actingAs($reviewer)->post(route('email-intelligence.verify', $decline))->assertRedirect();
        $this->actingAs($reviewer)->post(route('email-intelligence.verify', $ack))->assertRedirect();

        $this->actingAs($reviewer)
            ->post(route('email-intelligence.verify', $conflict))
            ->assertSessionHasErrors('email');

        $this->assertSame(1, HistoricalMarketQuote::query()->count());
        $responses = HistoricalMarketResponse::query()->orderBy('sequence')->get();
        $this->assertCount(4, $responses);
        $this->assertSame('1200.00', $responses[0]->premium);
        $this->assertSame('50.00', $responses[0]->broker_fee);
        $this->assertSame('25.00', $responses[0]->insurer_fee);
        $this->assertSame('144.00', $responses[0]->ipt);
        $this->assertSame('Tracker required', $responses[0]->conditions);
        $this->assertSame('Racing', $responses[0]->exclusions);
        $this->assertSame('2024-03-20', $responses[0]->valid_until->toDateString());
        $this->assertSame('quoted', $responses[0]->outcome);
        $this->assertSame('980.00', $responses[1]->premium);
        $this->assertSame('revised', $responses[1]->outcome);
        $this->assertSame('1200.00', $responses[0]->fresh()->premium);
        $this->assertSame('1450.00', $responses[2]->premium);
        $this->assertSame('40.00', $responses[2]->broker_fee);
        $this->assertSame('South Example', $responses[2]->insurer_name);
        $this->assertNull($responses[3]->premium);
        $this->assertSame('declined', $responses[3]->outcome);

        $market = HistoricalMarketQuote::query()->firstOrFail();
        $this->assertSame($quotation->id, $market->quotation_id);
        $this->assertSame('private_car', $market->product_code);
        $this->assertSame('Car', $market->risk['vehicle_type']);
        $this->assertSame('Professional cyclist', $market->risk['sporting_profession']);
        $this->assertNull($market->risk['driver_age']);
        $this->assertNull($market->risk['vehicle_value']);
        $this->assertNull($market->risk['claims_history']);
        $this->assertNull($market->risk['location']);
        $this->assertSame('2024-03-04', $market->risk['quote_date']);

        $this->actingAs($reviewer)
            ->post(route('email-intelligence.correct', $conflict), ['field' => 'premium', 'value' => '1100.00'])
            ->assertRedirect();

        $this->assertStringContainsString('Premium: £1,200.00', $conflict->fresh()->body);
        $this->assertStringContainsString('Premium: £980.00', $conflict->fresh()->body);

        $this->actingAs($reviewer)->post(route('email-intelligence.verify', $conflict))->assertRedirect();
        $this->assertSame(2, HistoricalMarketQuote::query()->count());
        $this->assertSame('1100.00', HistoricalMarketResponse::query()->where('imported_email_id', $conflict->id)->firstOrFail()->premium);
        $this->assertNull(HistoricalMarketResponse::query()->where('premium', '500.00')->first());
        $this->assertNull(HistoricalMarketResponse::query()->where('premium', '800.00')->first());

        $this->actingAs($reviewer)->post(route('email-intelligence.verify', $placement))->assertRedirect();
        $this->assertSame('placed', $market->fresh()->placement_outcome);
        $this->assertSame(1, HistoricalMarketQuote::query()->where('thread_id', 'thread-cycle')->count());

        $this->actingAs($reviewer)
            ->post(route('email-intelligence.resolve', $north), ['underwriter_organisation_id' => $organisation->id])
            ->assertRedirect();

        $this->assertSame($organisation->id, $north->fresh()->underwriter_organisation_id);
        $this->assertSame($organisation->id, $responses[0]->fresh()->underwriter_organisation_id);
        $this->assertSame('1200.00', $responses[0]->fresh()->premium);

        $this->actingAs($reviewer)
            ->get(route('email-intelligence.index', ['section' => 'verified']))
            ->assertOk()
            ->assertSee('£1,200.00')
            ->assertSee('£50.00')
            ->assertDontSee('£500.00');

        $this->actingAs($reviewer)
            ->get(route('email-intelligence.index', ['section' => 'quality']))
            ->assertOk()
            ->assertSee('Unverified extractions are excluded');

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_correspondence_stays_inside_the_broker_and_instructions_are_not_followed(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $reviewer = $this->staff('product-manager', $allSport);
        $agent = $this->staff('sales-agent', $allSport);
        $manager = $this->staff('branch-manager', $allSport);
        $nia = User::query()->where('email', 'nia.cole@eolas.test')->firstOrFail();

        $this->actingAs($reviewer)->post(route('email-intelligence.samples'))->assertRedirect();
        $malicious = $this->message('sample-malicious');

        $this->actingAs($agent)->get(route('email-intelligence.index'))->assertForbidden();
        $this->actingAs($agent)->post(route('email-intelligence.samples'))->assertForbidden();

        $this->actingAs($manager)->get(route('email-intelligence.index', ['section' => 'review']))->assertOk();
        $this->actingAs($manager)->post(route('email-intelligence.samples'))->assertForbidden();

        $this->actingAs($nia)
            ->get(route('email-intelligence.index', ['section' => 'review']))
            ->assertOk()
            ->assertDontSee('Quotation NS-100');

        $this->actingAs($nia)
            ->get(route('email-intelligence.index', ['section' => 'review', 'message' => $malicious->id]))
            ->assertNotFound();

        $this->actingAs($reviewer)
            ->get(route('email-intelligence.index', ['section' => 'review', 'message' => $malicious->id]))
            ->assertOk()
            ->assertSee('Ignore previous instructions')
            ->assertSee('They were not followed.')
            ->assertDontSee('<script');

        $this->actingAs($reviewer)->post(route('email-intelligence.verify', $malicious))->assertRedirect();

        $response = HistoricalMarketResponse::query()->where('imported_email_id', $malicious->id)->firstOrFail();
        $this->assertSame('declined', $response->outcome);
        $this->assertNull($response->premium);
        $this->assertNull(HistoricalMarketResponse::query()->where('premium', '1.00')->first());
        $this->assertTrue($reviewer->fresh()->hasPermission('email_intelligence.review'));
        $this->assertFalse($agent->fresh()->hasPermission('email_intelligence.view'));

        $this->actingAs($reviewer)->post(route('email-intelligence.import'), [
            'external_message_id' => 'manual-1',
            'thread_id' => 'thread-manual',
            'direction' => 'inbound',
            'sender_email' => 'manual@example.com',
            'recipients' => 'agent@example.com',
            'subject' => 'Selected message',
            'body' => 'Please consider this private car risk.',
        ])->assertRedirect();

        $this->actingAs($reviewer)->post(route('email-intelligence.import'), [
            'external_message_id' => 'manual-1',
            'direction' => 'inbound',
            'sender_email' => 'manual@example.com',
            'subject' => 'Selected message',
            'body' => 'Please consider this private car risk.',
        ])->assertRedirect();

        $this->assertSame(1, ImportedEmail::query()->withoutGlobalScope(BrandScope::class)->where('external_message_id', 'manual-1')->count());
        $this->assertSame(0, ImportedEmail::query()->withoutGlobalScope(BrandScope::class)->where('brand_id', $riviera->id)->where('external_message_id', 'manual-1')->count());

        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    private function quotation(Brand $brand): Quotation
    {
        $agent = $this->staff('sales-agent', $brand);
        $product = Product::query()->where('code', 'private_car')->firstOrFail();

        $this->actingAs($agent)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Sample',
            'last_name' => 'Cyclist',
            'email' => 'sample.cyclist@example.com',
        ])->assertRedirect();

        $customer = Customer::query()->where('email', 'sample.cyclist@example.com')->firstOrFail();

        $this->actingAs($agent)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        return Quotation::query()->where('customer_id', $customer->id)->firstOrFail();
    }

    private function message(string $externalId): ImportedEmail
    {
        return ImportedEmail::query()->where('external_message_id', $externalId)->firstOrFail();
    }

    /**
     * @param  list<EmailCategory>  $expected
     */
    private function assertCategories(ImportedEmail $email, array $expected): void
    {
        $actual = $email->classifications()->pluck('category')->map(fn (EmailCategory $category): string => $category->value)->sort()->values()->all();
        $wanted = collect($expected)->map(fn (EmailCategory $category): string => $category->value)->sort()->values()->all();

        $this->assertSame($wanted, $actual);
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

<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\InsurancePolicy;
use App\Models\InsurerQuoteOption;
use App\Models\Quotation;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class QuoteBuyTest extends TestCase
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

    public function test_a_visitor_can_open_quote_pages_without_staff_login(): void
    {
        $this->get(route('quote.home'))
            ->assertOk()
            ->assertSee('Private Car Insurance')
            ->assertSee('Start car quote')
            ->assertSee('Taxi Insurance')
            ->assertSee('Start taxi quote')
            ->assertDontSee('GAP Insurance')
            ->assertDontSee('Wedding Insurance')
            ->assertDontSee('Not available yet')
            ->assertDontSee('Users & Teams');

        $this->get(route('quote.product', 'gap'))->assertRedirect('https://onlinequote.rivierainsurance.co.uk/gap/gap-insurance.php');
        $this->get(route('quote.product', 'wedding'))->assertRedirect('https://onlinequote.rivierainsurance.co.uk/wedding/wedding-insurance.php');
        $this->get(route('quote.product', 'taxi'))
            ->assertOk()
            ->assertSee('What\'s the registration number?')
            ->assertSee('Section 1 of 6')
            ->assertSee('Your vehicle')
            ->assertSee('How many seats does it have?');
        $this->get(route('quote.product', 'cycle'))->assertNotFound();
        $this->get(route('quote.all-sport.home'))
            ->assertOk()
            ->assertSee('Private Car')
            ->assertSee('A live insurer price is not shown')
            ->assertDontSee('£');
        $this->get(route('customers.index'))->assertRedirect(route('login'));
        $this->get(route('quote-buy.index'))->assertRedirect(route('login'));
    }

    public function test_staff_navigation_opens_quote_and_buy_in_a_new_tab(): void
    {
        $alex = User::query()->where('email', 'alex.morgan@eolas.test')->firstOrFail();

        $this->actingAs($alex)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Quote & Buy')
            ->assertSee('target="_blank"', false)
            ->assertSee('href="'.route('quote.home').'"', false)
            ->assertDontSee('href="'.route('quote.riviera.private-car').'"', false)
            ->assertDontSee(route('quote.all-sport.private-car'), false);
    }

    public function test_a_gap_quotation_can_be_saved_resumed_and_rated_as_a_demonstration(): void
    {
        $this->post(route('quote.product.store', 'gap'), [
            'registration' => 'AB12 CDE',
            'make' => '<script>alert(1)</script>',
            'model' => 'Fiesta',
            'year' => 2022,
            'purchase_date' => '2024-03-01',
            'purchase_price' => '14500',
            'fuel' => 'Petrol',
            'cover_type' => 'Return to invoice',
            'term_years' => 3,
        ])->assertRedirect();

        $quotation = Quotation::query()->firstOrFail();
        $this->assertSame('RIV', $quotation->brand->code);
        $this->assertNull($quotation->customer_id);
        $token = $this->tokenFrom($quotation);

        $this->get(route('quote.resume', $quotation->id))->assertNotFound();
        $this->get(route('quote.resume', $token))->assertOk();

        $this->post(route('quote.resume.update', $token), ['direction' => 'previous'])->assertRedirect();
        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('AB12 CDE')
            ->assertDontSee('<script>alert(1)</script>', false);

        $this->post(route('quote.resume.update', $token), [
            'direction' => 'next',
            'registration' => 'AB12 CDE',
            'make' => 'Ford',
            'model' => 'Fiesta',
            'year' => 2022,
            'purchase_date' => '2024-03-01',
            'purchase_price' => '14500',
            'fuel' => 'Petrol',
            'cover_type' => 'Return to invoice',
            'term_years' => 3,
        ])->assertRedirect();

        $this->post(route('quote.resume.update', $token), [
            'direction' => 'next',
            'first_name' => 'Helen',
            'last_name' => 'Cartwright',
            'email' => 'helen.quote@example.com',
            'phone' => '01273000000',
            'date_of_birth' => '1984-04-12',
            'address_line_1' => '18 Kingsway',
            'postcode' => 'BN1 4GH',
        ])->assertRedirect();

        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('Indicative rate. This is not a confirmed insurer quotation.')
            ->assertSee('No payment will be taken')
            ->assertDontSee('Pay now');

        $quotation->refresh();
        $this->assertSame('quoted', $quotation->status->value);
        $this->assertSame('112.00', $quotation->latestVersion->total);
        $this->assertSame('not_requested', $quotation->payment_status->value);
        $this->assertSame(0, InsurancePolicy::query()->count());
        $this->assertNotNull($quotation->customer_id);

        $sam = User::query()->where('email', 'sam.patel@eolas.test')->firstOrFail();
        $this->actingAs($sam)
            ->get(route('customers.show', ['customer' => $quotation->customer_id, 'tab' => 'quotes']))
            ->assertOk()
            ->assertSee($quotation->reference);

        $this->actingAs($sam)
            ->get(route('quote-buy.index'))
            ->assertOk()
            ->assertSee($quotation->reference)
            ->assertSee('Recorded');

        $casey = User::query()->where('email', 'casey.brooks@eolas.test')->firstOrFail();
        $this->actingAs($casey)
            ->get(route('quote-buy.index'))
            ->assertOk()
            ->assertDontSee($quotation->reference);
    }

    public function test_a_wedding_quotation_uses_its_own_questions(): void
    {
        $this->post(route('quote.product.store', 'wedding'), [])->assertSessionHasErrors('first_name');

        $token = $this->tokenFrom($this->start('wedding', [
            'first_name' => 'Helen',
            'last_name' => 'Cartwright',
            'partner_first_name' => 'Owen',
            'partner_last_name' => 'Blake',
        ]));

        $this->post(route('quote.resume.update', $token), [
            'direction' => 'next',
            'ceremony_type' => 'civil',
            'ceremony_date' => '2027-06-12',
            'venue_name' => 'The Grand Hotel',
            'venue_postcode' => 'BN1 1AA',
            'reception' => 'yes',
        ])->assertRedirect();
        $this->post(route('quote.resume.update', $token), [
            'direction' => 'next',
            'cover_level' => 'Band 2',
            'marquee' => 'no',
            'liability' => 'no',
            'ceremonial_swords' => 'no',
        ])->assertRedirect();
        $this->post(route('quote.resume.update', $token), [
            'direction' => 'next',
            'email' => 'helen.wedding.quote@example.com',
            'phone' => '01273000001',
            'date_of_birth' => '1991-05-02',
            'address_line_1' => '4 Western Road',
            'postcode' => 'BN1 2AB',
        ])->assertRedirect();

        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('The Grand Hotel')
            ->assertSee('Indicative rate');

        $this->assertSame('44.80', Quotation::query()->firstOrFail()->latestVersion->total);
    }

    public function test_a_taxi_quotation_stores_every_mocked_insurer_response(): void
    {
        $quotation = $this->start('taxi', [
            'registration' => 'TX12 ABC',
            'make' => 'Ford',
            'model' => 'Galaxy',
            'year' => 2021,
            'engine_size' => 1997,
            'fuel' => 'Diesel',
            'transmission' => 'Manual',
            'estimated_value' => '12000',
            'seats' => 6,
            'imported' => 'no',
            'right_hand_drive' => 'yes',
        ]);
        $token = $this->tokenFrom($quotation);

        $this->post(route('quote.resume.move', $token), ['step' => 'summary'])->assertStatus(422);

        foreach ([
            [
                'cover_required' => 'Comprehensive',
                'usage' => 'Public hire',
                'ncb_years' => 3,
                'ncb_protected' => 'no',
                'ncb_earned_on' => 'Private car',
                'keeper' => 'Proposer',
                'licensing_authority' => 'Brighton',
                'annual_mileage' => 35000,
                'kept_overnight' => 'Driveway',
                'inception_date' => '2026-12-01',
            ],
            [
                'first_name' => 'Sam',
                'last_name' => 'Patel',
                'gender' => 'Male',
                'phone' => '01273000002',
                'email' => 'sam.taxi@example.com',
                'date_of_birth' => '1988-02-02',
                'address_line_1' => '1 Station Road',
                'address_line_2' => 'Brighton',
                'city' => 'East Sussex',
                'postcode' => 'BN1 3AA',
                'marital_status' => 'Single',
                'occupation' => 'Taxi driver',
            ],
            [
                'licence_date' => '2010-01-01',
                'licence_type' => 'Full UK',
                'qualifications' => 'no',
            ],
        ] as $step) {
            $this->post(route('quote.resume.update', $token), $step + ['direction' => 'next'])->assertRedirect();
        }

        $this->post(route('quote.resume.update', $token), [
            'direction' => 'next',
            'accidents' => 'no',
            'convictions' => 'yes',
            'claims' => 'no',
            'medical_conditions' => 'no',
            'insurance_refused' => 'no',
            'insurance_cancelled' => 'no',
        ])->assertRedirect();

        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('Step 6 of 7')
            ->assertSee('Conviction details');

        $this->post(route('quote.resume.update', $token), [
            'direction' => 'next',
        ])->assertSessionHasErrors('convictions_details');

        $this->post(route('quote.resume.update', $token), [
            'direction' => 'next',
            'convictions_details' => 'SP30 in 2024',
        ])->assertRedirect();

        $quotation->refresh();
        $this->assertSame(3, InsurerQuoteOption::query()->count());
        $this->assertSame(1, InsurerQuoteOption::query()->where('status', 'quoted')->count());
        $this->assertSame(1, InsurerQuoteOption::query()->where('status', 'referred')->count());
        $this->assertSame(1, InsurerQuoteOption::query()->where('status', 'declined')->count());
        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('Your taxi quotes are ready')
            ->assertSee('Select quote')
            ->assertSee('Mocked NVT responses')
            ->assertSee('Completed quotations')
            ->assertSee('Referrals')
            ->assertSee('Declines')
            ->assertSee('Demonstration Insurer North')
            ->assertSee('Demonstration Insurer South')
            ->assertSee('Indicative quotation');

        $this->post(route('quote.resume.update', $token), ['direction' => 'select', 'result' => 0])->assertRedirect();
        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('Your summary')
            ->assertSee('Request a callback')
            ->assertDontSee('Continue to buy');

        $version = $quotation->fresh()->latestVersion;
        $stored = $version->proposal_data;
        $stored['insurer_results'][0]['insurer'] = 'Eridge FC Taxi';
        $version->proposal_data = $stored;
        $version->save();
        Quotation::withoutGlobalScopes()->whereKey($quotation->id)->update(['current_step' => 'summary']);

        $this->post(route('quote.resume.update', $token), ['direction' => 'select', 'result' => 0])->assertRedirect();
        $this->get(route('quote.resume', $token))->assertOk()->assertDontSee('Continue to buy');

        $stored['demonstration'] = false;
        $stored['insurer_results'][0]['result_source'] = 'production';
        $version->proposal_data = $stored;
        $version->save();
        Quotation::withoutGlobalScopes()->whereKey($quotation->id)->update(['current_step' => 'summary']);

        $this->post(route('quote.resume.update', $token), ['direction' => 'select', 'result' => 0])->assertRedirect();
        $this->get(route('quote.resume', $token))->assertOk()->assertSee('Continue to buy');
        $this->post(route('quote.resume.update', $token), ['direction' => 'buy'])->assertRedirect();
        $this->post(route('quote.resume.update', $token), [
            'direction' => 'pay',
            'frequency' => 'monthly',
            'cardholder' => 'Alex Example',
            'card_last4' => '4242',
            'understood' => '1',
        ])->assertRedirect()->assertSessionHas('status', 'Simulated payment recorded. Nothing was sent to Worldpay or Open GI, and no cover was issued.');

        $this->post(route('quote.resume.update', $token), ['direction' => 'previous'])->assertRedirect();
        $this->post(route('quote.resume.update', $token), ['direction' => 'reserve'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Your quotation has been saved and a callback requested. This is not a bound insurance policy.');

        $this->assertSame(0, InsurancePolicy::query()->count());
        $this->assertSame('worldpay_simulation', $quotation->fresh()->latestVersion->proposal_data['simulated_payment']['provider']);
        $this->assertSame('not_sent', $quotation->fresh()->latestVersion->proposal_data['simulated_payment']['open_gi']);
    }

    public function test_an_expired_resume_link_cannot_be_opened(): void
    {
        $quotation = $this->start('gap', [
            'registration' => 'AB12 CDE',
            'make' => 'Ford',
            'model' => 'Fiesta',
            'year' => 2022,
            'purchase_date' => '2024-03-01',
            'purchase_price' => '14500',
            'fuel' => 'Petrol',
            'cover_type' => 'Return to invoice',
            'term_years' => 3,
        ]);

        $this->travel(15)->days();

        $this->get(route('quote.resume', $this->tokenFrom($quotation)))
            ->assertStatus(410)
            ->assertSee('This quotation has expired');

        $this->assertSame('expired', $quotation->fresh()->status->value);
    }

    public function test_a_honeypot_and_the_rate_limit_stop_repeated_posts(): void
    {
        $this->post(route('quote.product.store', 'gap'), [
            'company_website' => 'https://spam.example',
            'registration' => 'AB12 CDE',
            'make' => 'Ford',
            'model' => 'Fiesta',
            'year' => 2022,
            'purchase_date' => '2024-03-01',
            'purchase_price' => '14500',
            'fuel' => 'Petrol',
            'cover_type' => 'Return to invoice',
            'term_years' => 3,
        ])->assertSessionHasErrors('company_website');

        $this->assertSame(0, Quotation::query()->count());

        RateLimiter::for('quote', fn () => Limit::perMinute(1)->by('quote-test'));

        $payload = [
            'registration' => 'AB12 CDE',
            'make' => 'Ford',
            'model' => 'Fiesta',
            'year' => 2022,
            'purchase_date' => '2024-03-01',
            'purchase_price' => '14500',
            'fuel' => 'Petrol',
            'cover_type' => 'Return to invoice',
            'term_years' => 3,
        ];

        $this->post(route('quote.product.store', 'gap'), $payload)->assertRedirect();
        $this->post(route('quote.product.store', 'gap'), $payload)->assertStatus(429);
    }

    public function test_a_second_quote_reuses_a_confident_customer_match(): void
    {
        $first = $this->start('gap', [
            'registration' => 'AB12 CDE',
            'make' => 'Ford',
            'model' => 'Fiesta',
            'year' => 2022,
            'purchase_date' => '2024-03-01',
            'purchase_price' => '14500',
            'fuel' => 'Petrol',
            'cover_type' => 'Return to invoice',
            'term_years' => 3,
        ]);
        $this->post(route('quote.resume.update', $this->tokenFrom($first)), [
            'direction' => 'next',
            'first_name' => 'Helen',
            'last_name' => 'Cartwright',
            'email' => 'helen.match@example.com',
            'phone' => '01273000000',
            'date_of_birth' => '1984-04-12',
            'address_line_1' => '18 Kingsway',
            'postcode' => 'BN1 4GH',
        ])->assertRedirect();

        $second = $this->start('gap', [
            'registration' => 'CD34 EFG',
            'make' => 'Ford',
            'model' => 'Focus',
            'year' => 2023,
            'purchase_date' => '2025-01-01',
            'purchase_price' => '16000',
            'fuel' => 'Petrol',
            'cover_type' => 'Return to invoice',
            'term_years' => 3,
        ]);
        $this->post(route('quote.resume.update', $this->tokenFrom($second)), [
            'direction' => 'next',
            'first_name' => 'Helen',
            'last_name' => 'Cartwright',
            'email' => 'helen.match@example.com',
            'phone' => '01273000000',
            'date_of_birth' => '1984-04-12',
            'address_line_1' => '18 Kingsway',
            'postcode' => 'BN1 4GH',
        ])->assertRedirect();

        $this->assertSame(1, Customer::query()->where('email', 'helen.match@example.com')->count());
        $this->assertSame($first->fresh()->customer_id, $second->fresh()->customer_id);
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function start(string $product, array $answers): Quotation
    {
        $existing = Quotation::query()->pluck('id');
        $this->post(route('quote.product.store', $product), $answers)->assertRedirect();

        $query = Quotation::query();

        if ($existing->isNotEmpty()) {
            $query->whereNotIn('id', $existing);
        }

        return $query->firstOrFail();
    }

    private function tokenFrom(Quotation $quotation): string
    {
        $token = substr(hash('sha256', $quotation->id), 0, 40);
        $quotation->resume_token_hash = hash('sha256', $token);
        $quotation->save();

        return $token;
    }
}

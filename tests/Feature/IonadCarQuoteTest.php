<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Brand;
use App\Models\IonadAccessCode;
use App\Models\IonadExtensionToken;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuoteVersion;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class IonadCarQuoteTest extends TestCase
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

    public function test_an_authorised_token_returns_the_current_private_car_version_for_either_source(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'agent');
        $this->remember($quotation, [
            'registration' => 'DEV24 JNY',
            'usage' => 'social',
            'overnight_parking' => 'garage',
            'annual_mileage' => '8000',
            'occupation' => 'Development cyclist',
            'employment_status' => 'employed',
            'licence_type' => 'full',
            'licence_number' => 'DEV123456',
            'claims' => 'no',
            'convictions' => 'yes',
            'postcode' => 'DEV1 1AA',
            'address_line_1' => '1 Development Lane',
            'city' => 'Testville',
            'voluntary_excess' => '250',
            'owner' => 'policyholder',
        ]);
        $token = $this->token($agent, $quotation->brand_id);

        $response = $this->withToken($token)->getJson(route('ionad.car-quotes.show', $quotation->reference));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('schemaVersion', '1.1')
            ->assertJsonPath('quoteReference', $quotation->reference)
            ->assertJsonPath('quoteVersion', 1)
            ->assertJsonPath('vehicle.registration', 'DEV24 JNY')
            ->assertJsonPath('vehicle.usage', 'Social use only')
            ->assertJsonPath('ers.insurer', 'ERS')
            ->assertJsonPath('ers.url', 'https://etrade.ers.com/')
            ->assertJsonFragment(['section' => 'Vehicle Details', 'label' => 'Registration Number', 'value' => 'DEV24 JNY'])
            ->assertJsonFragment(['section' => 'Usage', 'label' => 'Use', 'value' => 'Social, Domestic and Pleasure'])
            ->assertJsonFragment(['section' => 'About the Policyholder', 'label' => 'First Name', 'value' => 'Casey'])
            ->assertJsonMissingPath('ers.rates')
            ->assertJsonPath('vehicle.annualMileage', 8000)
            ->assertJsonPath('proposer.firstName', 'Casey')
            ->assertJsonPath('proposer.surname', 'Driver')
            ->assertJsonPath('proposer.occupation', 'Development cyclist')
            ->assertJsonPath('proposer.employmentStatus', 'Employed')
            ->assertJsonPath('proposer.address.postcode', 'DEV1 1AA')
            ->assertJsonPath('driving.licenceType', 'Full')
            ->assertJsonPath('proposerHasClaims', 'No')
            ->assertJsonPath('proposerHasConvictions', 'Yes')
            ->assertJsonFragment(['field' => 'Registered owner', 'source' => 'policyholder', 'status' => 'unverified'])
            ->assertJsonFragment(['field' => 'Business use', 'source' => 'Not selected', 'status' => 'review'])
            ->assertJsonFragment(['field' => 'Convictions', 'source' => 'Yes', 'status' => 'review'])
            ->assertJsonFragment(['field' => 'No claims bonus', 'source' => 'No answer', 'status' => 'unanswered'])
            ->assertJsonFragment(['field' => 'Additional drivers', 'source' => 'None recorded', 'status' => 'review'])
            ->assertJsonMissingPath('vehicle.nightParking')
            ->assertJsonMissingPath('unmapped')
            ->assertJsonMissingPath('payment')
            ->assertJsonMissingPath('licenceNumber')
            ->assertJsonMissingPath('proposal');
        $this->assertStringNotContainsString('DEV123456', $response->getContent());
        $this->assertSame(1, Activity::query()->where('event', 'ionad.quote_retrieved')->count());

        $quotation->forceFill(['source' => 'quote_buy'])->save();
        $this->withToken($token)->getJson(route('ionad.car-quotes.show', $quotation->reference))
            ->assertOk()
            ->assertJsonPath('vehicle.registration', 'DEV24 JNY');

        $quotation->versions()->create([
            'version_number' => 2,
            'status' => $quotation->latestVersion?->status,
            'proposal_data' => ['motor_risk' => ['values' => ['registration' => 'NEW24 CAR'], 'selections' => [], 'additional_drivers' => []]],
            'created_by' => $agent->id,
        ]);

        $this->withToken($token)->getJson(route('ionad.car-quotes.show', strtolower($quotation->reference)))
            ->assertOk()
            ->assertJsonPath('quoteVersion', 2)
            ->assertJsonPath('vehicle.registration', 'NEW24 CAR')
            ->assertJsonMissingPath('vehicle.usage');
    }

    public function test_missing_access_another_broker_and_another_product_do_not_reveal_the_customer(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'agent');
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $other = $this->staff('sales-agent', $riviera);
        $otherToken = $this->token($other, $riviera->id);
        $missing = [
            'success' => false,
            'message' => 'No quote found for that reference.',
        ];

        $this->getJson(route('ionad.car-quotes.show', $quotation->reference))->assertUnauthorized();
        $this->withToken('not-a-token')->getJson(route('ionad.car-quotes.show', $quotation->reference))->assertUnauthorized();
        $this->withToken($otherToken)->getJson(route('ionad.car-quotes.show', $quotation->reference))
            ->assertNotFound()
            ->assertExactJson($missing);
        $this->assertStringNotContainsString('Casey', $this->withToken($otherToken)->getJson(route('ionad.car-quotes.show', $quotation->reference))->getContent());

        $quotation->forceFill(['product_id' => Product::query()->where('code', 'home')->value('id')])->save();
        $this->withToken($this->token($agent, $quotation->brand_id))
            ->getJson(route('ionad.car-quotes.show', $quotation->reference))
            ->assertNotFound()
            ->assertExactJson($missing);
        $missingReference = $this->withoutToken()->getJson(route('ionad.car-quotes.show', 'NOSUCHQUOTE'));
        $missingReference->assertUnauthorized();
    }

    public function test_an_expired_or_revoked_token_is_rejected_and_requests_are_limited(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'agent');
        $plain = $this->token($agent, $quotation->brand_id);
        $record = IonadExtensionToken::query()->firstOrFail();
        $record->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->withToken($plain)->getJson(route('ionad.car-quotes.show', $quotation->reference))->assertUnauthorized();

        $record->forceFill(['expires_at' => now()->addHour(), 'revoked_at' => now()])->save();
        $this->withToken($plain)->getJson(route('ionad.car-quotes.show', $quotation->reference))->assertUnauthorized();

        $fresh = $this->token($agent, $quotation->brand_id);
        RateLimiter::for('ionad', fn () => Limit::perMinute(1)->by('ionad-test'));
        $this->withToken($fresh)->getJson(route('ionad.car-quotes.show', $quotation->reference))->assertOk();
        $this->withToken($fresh)->getJson(route('ionad.car-quotes.show', $quotation->reference))->assertStatus(429);
    }

    public function test_an_ionad_code_is_created_when_requested_and_works_once(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'agent');
        $this->remember($quotation, ['registration' => 'DEV24 JNY', 'usage' => 'social']);
        [, $riviera] = $this->quotation('RIV', 'public');
        $other = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail());

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee($quotation->reference.' — Casey Driver')
            ->assertSee('Click to copy Ionad code')
            ->assertSee('required details')
            ->assertSee('Assigned agent')
            ->assertSee('Ionad Autofill')
            ->assertSee('No code is waiting')
            ->assertDontSee('Connect to Eòlas')
            ->assertDontSee('Approve again')
            ->assertDontSee('has not been retrieved');
        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'driver']))
            ->assertOk()
            ->assertSee('Married')
            ->assertDontSee('has not been retrieved');
        $this->get(route('quote.riviera.private-car'))->assertOk()->assertDontSee('has not been retrieved');
        $this->get(route('quote.all-sport.private-car'))->assertOk()->assertDontSee('has not been retrieved');

        auth()->logout();
        $this->postJson(route('quotations.ionad-code.store', $quotation))->assertUnauthorized();
        $this->actingAs($other)->postJson(route('quotations.ionad-code.store', $quotation))->assertNotFound();

        $first = $this->actingAs($agent)->postJson(route('quotations.ionad-code.store', $quotation))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->json('code');
        $replacement = $this->actingAs($agent)->postJson(route('quotations.ionad-code.store', $quotation))->assertOk()->json('code');
        $this->assertIsString($first);
        $this->assertIsString($replacement);
        $this->assertGreaterThanOrEqual(30, strlen($replacement));
        $this->assertNotSame($quotation->reference, $replacement);
        $this->assertSame(hash('sha256', $replacement), IonadAccessCode::query()->whereNull('consumed_at')->value('code_hash'));
        $this->assertStringNotContainsString($replacement, (string) Activity::query()->get()->toJson());
        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertDontSee($replacement)
            ->assertSee('Waiting until')
            ->assertSee('Revoke Ionad code')
            ->assertDontSee('?code=');

        $this->postJson(route('ionad.redeem'), ['code' => $first])->assertNotFound();
        $quotation->forceFill(['source' => 'quote_buy'])->save();
        $this->postJson(route('ionad.redeem'), ['code' => $replacement])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('quoteReference', $quotation->reference)
            ->assertJsonPath('product', 'Private Car')
            ->assertJsonPath('quoteVersion', 1)
            ->assertJsonPath('vehicle.registration', 'DEV24 JNY')
            ->assertDontSee($riviera->reference);
        $this->postJson(route('ionad.redeem'), ['code' => $replacement])->assertNotFound();
        $this->assertStringNotContainsString($replacement, (string) Activity::query()->get()->toJson());

        $quotation->versions()->create([
            'version_number' => 2,
            'status' => $quotation->latestVersion?->status,
            'proposal_data' => ['motor_risk' => ['values' => ['registration' => 'NEW24 CAR'], 'selections' => [], 'additional_drivers' => []]],
            'created_by' => $agent->id,
        ]);
        $updated = $this->actingAs($agent)->postJson(route('quotations.ionad-code.store', $quotation))->assertOk()->json('code');
        $this->postJson(route('ionad.redeem'), ['code' => $updated])
            ->assertOk()
            ->assertJsonPath('quoteVersion', 2)
            ->assertJsonPath('vehicle.registration', 'NEW24 CAR');

        $waiting = $this->actingAs($agent)->postJson(route('quotations.ionad-code.store', $quotation))->assertOk()->json('code');
        $this->actingAs($agent)->delete(route('quotations.ionad-code.revoke', $quotation))->assertRedirect();
        $this->postJson(route('ionad.redeem'), ['code' => $waiting])->assertNotFound();

        $expiring = $this->actingAs($agent)->postJson(route('quotations.ionad-code.store', $quotation))->assertOk()->json('code');
        $this->travel(11)->minutes();
        $this->postJson(route('ionad.redeem'), ['code' => $expiring])->assertNotFound();
        $this->travelBack();

        $unknown = str_repeat('a', 40);
        $this->postJson(route('ionad.redeem'), ['code' => $unknown])->assertNotFound();
        $this->assertStringNotContainsString($unknown, (string) Activity::query()->get()->toJson());
        RateLimiter::for('ionad-redeem', fn () => Limit::perMinute(1)->by('ionad-redeem-test'));
        $limited = $this->actingAs($agent)->postJson(route('quotations.ionad-code.store', $quotation))->assertOk()->json('code');
        $this->postJson(route('ionad.redeem'), ['code' => $limited])->assertOk();
        $again = $this->actingAs($agent)->postJson(route('quotations.ionad-code.store', $quotation))->assertOk()->json('code');
        $this->postJson(route('ionad.redeem'), ['code' => $again])->assertStatus(429);
    }

    public function test_a_connection_code_is_single_use_and_stays_with_the_approving_staff_member(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'agent');
        $other = $this->staff('sales-agent', $quotation->brand);

        $this->actingAs($agent)->post(route('ionad.token'))->assertRedirect();
        $code = session('ionad_grant');
        $this->assertIsString($code);

        auth()->logout();
        $this->postJson(route('ionad.connect.exchange'), ['code' => $code])->assertUnauthorized();
        $this->actingAs($other)->postJson(route('ionad.connect.exchange'), ['code' => $code])->assertNotFound();
        $this->actingAs($agent)
            ->postJson(route('ionad.connect.exchange'), ['code' => $code], ['Origin' => 'https://evil.example'])
            ->assertNotFound();
        $issued = $this->actingAs($agent)->postJson(route('ionad.connect.exchange'), ['code' => $code])->assertOk();
        $this->actingAs($agent)->postJson(route('ionad.connect.exchange'), ['code' => $code])->assertNotFound();

        $this->travel(3)->minutes();
        $this->actingAs($agent)->post(route('ionad.token'))->assertRedirect();
        $expired = session('ionad_grant');
        $this->travel(3)->minutes();
        $this->actingAs($agent)->postJson(route('ionad.connect.exchange'), ['code' => $expired])->assertNotFound();

        $this->withToken($issued->json('token'))
            ->getJson(route('ionad.car-quotes.show', $quotation->reference))
            ->assertOk();
    }

    public function test_commuting_and_business_use_are_left_for_manual_entry(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'agent');
        $this->remember($quotation, [
            'usage' => 'commuting',
            'overnight_parking' => 'driveway',
            'ncb_years' => '5',
            'cover_type' => 'comprehensive',
        ]);

        $this->withToken($this->token($agent, $quotation->brand_id))
            ->getJson(route('ionad.car-quotes.show', $quotation->reference))
            ->assertOk()
            ->assertJsonPath('vehicle.nightParking', 'Driveway')
            ->assertJsonPath('driving.ncdYears', 5)
            ->assertJsonMissingPath('vehicle.usage')
            ->assertJsonFragment(['field' => 'Vehicle use', 'source' => 'commuting', 'status' => 'unverified'])
            ->assertJsonFragment(['field' => 'Business use', 'source' => 'commuting', 'status' => 'unverified'])
            ->assertJsonFragment(['field' => 'Claims', 'source' => 'No answer', 'status' => 'unanswered'])
            ->assertJsonFragment(['field' => 'Additional drivers', 'source' => 'None recorded', 'status' => 'review'])
            ->assertJsonFragment(['section' => 'Vehicle Details', 'label' => 'Cover', 'value' => 'Comprehensive']);
    }

    public function test_a_disabled_autofill_service_is_not_reported_as_ready(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'agent');
        config(['integrations.providers.ionad.enabled' => false]);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Unavailable')
            ->assertDontSee('API ready')
            ->assertDontSee('Click to copy Ionad code');
        $this->actingAs($agent)->postJson(route('quotations.ionad-code.store', $quotation))->assertForbidden();
        $this->postJson(route('ionad.redeem'), ['code' => str_repeat('b', 40)])->assertStatus(503);
        $this->withToken($this->token($agent, $quotation->brand_id))
            ->getJson(route('ionad.car-quotes.show', $quotation->reference))
            ->assertStatus(503);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function test_ionad_payload_uses_verified_destination_values_and_leaves_broad_parking_unmapped(): void
    {
        [$agent, $quotation] = $this->quotation('HBR', 'mapped');
        $quotation->customer?->forceFill([
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'date_of_birth' => '1990-04-02',
        ])->save();
        $quotation->latestVersion?->forceFill([
            'proposal_data' => ['motor_risk' => [
                'values' => [
                    'occupation' => '225',
                    'employer_business_type' => '507',
                    'employment_status' => 'E',
                    'household_vehicles' => '2',
                    'vehicle_kept_at_address' => 'yes',
                    'overnight_parking' => 'garage',
                    'daytime_parking' => 'garage',
                    'ionad_night_location' => '10',
                    'ionad_day_location' => 'VKD1',
                    'uses_other_vehicles' => 'yes',
                    'other_vehicle_type' => '1VE',
                    'claims' => 'N',
                    'convictions' => 'N',
                    'medical_condition' => 'no',
                    'insurance_cancelled' => 'no',
                    'insurer_declined_or_special_terms' => 'no',
                    'ncb_years' => '7',
                    'licence_type' => 'full',
                ],
                'selections' => [
                    'occupation' => ['label' => 'Office Manager', 'code' => '225'],
                    'employer_business_type' => ['label' => 'Office Services', 'code' => '507'],
                ],
                'additional_driver_choice' => 'no',
                'additional_drivers' => [],
            ]],
        ])->save();
        $token = $this->token($agent, $quotation->brand_id);

        $response = $this->withToken($token)->getJson(route('ionad.car-quotes.show', $quotation->reference));
        $response->assertOk()
            ->assertJsonPath('proposer.occupation', '225')
            ->assertJsonPath('proposer.occupationDescription', 'Office Manager')
            ->assertJsonPath('proposer.industry', 'Office Services')
            ->assertJsonPath('proposer.employmentStatus', 'Employed')
            ->assertJsonPath('vehicle.carsAtHousehold', 2)
            ->assertJsonPath('vehicle.atHomeOvernight', 'Yes')
            ->assertJsonPath('vehicle.dayParking', 'VKD1')
            ->assertJsonPath('vehicle.nightParking', '10')
            ->assertJsonPath('proposer.usesOtherVehicles', 'Yes')
            ->assertJsonPath('proposer.otherVehicleType', '1VE')
            ->assertJsonPath('proposer.hasAdditionalDrivers', 'No')
            ->assertJsonPath('proposerHasClaims', 'No')
            ->assertJsonPath('proposerHasConvictions', 'No')
            ->assertJsonPath('proposerMedicalConditions', 'No')
            ->assertJsonPath('proposerPolicyCancelled', 'No')
            ->assertJsonPath('driving.ncdYears', 7);
        $this->assertSame('Office Services', $response->json('proposer.industry'));
        $this->assertNotSame('507', $response->json('proposer.industry'));
    }

    private function remember(Quotation $quotation, array $values): void
    {
        $quotation->customer?->forceFill([
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'date_of_birth' => '1990-04-02',
        ])->save();
        $version = $quotation->latestVersion;
        $this->assertInstanceOf(QuoteVersion::class, $version);
        $version->forceFill([
            'proposal_data' => ['motor_risk' => ['values' => $values, 'selections' => [], 'additional_drivers' => []]],
        ])->save();
    }

    private function token(User $user, string $brandId): string
    {
        $plain = 'token-'.bin2hex(random_bytes(8));
        IonadExtensionToken::query()->create([
            'user_id' => $user->id,
            'brand_id' => $brandId,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->addHour(),
        ]);

        return $plain;
    }

    /**
     * @return array{0: User, 1: Quotation}
     */
    private function quotation(string $code, string $source): array
    {
        $brand = Brand::query()->where('code', $code)->firstOrFail();
        $agent = $this->staff('sales-agent', $brand);
        $product = Product::query()->where('code', 'private_car')->firstOrFail();

        $this->actingAs($agent)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => $source.'.'.$code.'@example.com',
        ])->assertRedirect();

        $customer = $brand->customers()->where('email', $source.'.'.$code.'@example.com')->firstOrFail();
        $this->actingAs($agent)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        $quotation = Quotation::query()->where('customer_id', $customer->id)->firstOrFail();
        $quotation->forceFill(['source' => $source])->save();

        return [$agent, $quotation->fresh(['latestVersion', 'customer', 'product'])];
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

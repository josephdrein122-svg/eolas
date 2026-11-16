<?php

namespace Tests\Feature;

use App\Enums\QuoteStatus;
use App\Enums\RecordStatus;
use App\Enums\UnderwriterSubmissionStatus;
use App\Integrations\Nvt\PrivateCarNvtMapper;
use App\Integrations\Nvt\PrivateCarNvtReadiness;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\UnderwriterOrganisation;
use App\Models\UnderwriterSubmission;
use App\Models\User;
use App\Services\Rating\RatingManager;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class Got2InsureQuoteTest extends TestCase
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

    public function test_got_2_insure_is_a_separate_private_car_broker(): void
    {
        $got2 = Brand::query()->where('code', 'G2I')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();

        $this->assertTrue($got2->products()->where('products.code', 'private_car')->wherePivot('is_active', true)->exists());
        $this->assertTrue($riviera->products()->where('products.code', 'private_car')->wherePivot('is_active', true)->exists());
        $this->assertSame('online', $got2->settings()->where('key', 'private_car_workflow')->firstOrFail()->value['mode']);
        $this->assertSame('G2I', $got2->settings()->where('key', 'quotation_reference_prefix')->firstOrFail()->value['prefix']);

        $this->get(route('quote.home'))
            ->assertOk()
            ->assertDontSee('Got 2 Insure')
            ->assertDontSee('brand/got-2-insure.png', false);

        $this->get(route('quote.g2i.home'))
            ->assertOk()
            ->assertSee('Got 2 Insure')
            ->assertSee('Private car insurance')
            ->assertSee('Get a car insurance quote')
            ->assertSee('Insurer rating is not connected')
            ->assertSee('brand/got-2-insure.png', false)
            ->assertDontSee('brand/eolas-logo.jpg', false);

        $this->get(route('quote.product', 'private_car'))->assertNotFound();

        $this->assertTrue($allSport->products()->where('products.code', 'private_car')->exists());
    }

    public function test_an_online_private_car_quotation_is_saved_without_a_premium_and_can_be_requoted(): void
    {
        $this->get(route('quote.g2i.private-car'))
            ->assertOk()
            ->assertSee('Vehicle')
            ->assertSee('no premium is calculated');

        $start = $this->post(route('quote.g2i.private-car.store'), [
            'registration' => 'AB12CDE',
            'make' => 'Ford',
            'model' => 'Focus',
        ]);
        $start->assertRedirect();
        $token = basename((string) $start->headers->get('Location'));

        $this->post(route('quote.resume.update', $token), [
            'first_name' => 'Casey',
            'last_name' => 'Example',
            'email' => 'casey.example@example.com',
            'date_of_birth' => '1990-04-12',
            'postcode' => 'BN1 1AA',
            'address_line_1' => '1 Test Street',
            'city' => 'Brighton',
        ])->assertRedirect();

        $this->post(route('quote.resume.update', $token), [
            'licence_type' => 'F',
            'convictions' => 'yes',
            'claims' => 'no',
        ])->assertRedirect();

        $this->post(route('quote.resume.update', $token), [
            'cover_type' => '1',
            'inception_date' => now()->addWeek()->toDateString(),
            'disclosures' => '',
        ])->assertRedirect();

        $quotation = Quotation::withoutGlobalScopes()->where('reference', 'like', 'QTE-G2I-%')->firstOrFail();

        $this->assertSame('G2I', $quotation->brand->code);
        $this->assertSame(QuoteStatus::Referred, $quotation->status);
        $this->assertNull($quotation->latestVersion?->total);
        $this->assertSame('private_car', $quotation->latestVersion?->proposal_data['motor_risk']['product']);
        $this->assertSame('AB12CDE', $quotation->latestVersion?->proposal_data['motor_risk']['values']['registration']);
        $this->assertNull($quotation->latestVersion?->proposal_data['motor_risk']['nvt_product']);
        $this->assertTrue(Activity::withoutGlobalScopes()->where('subject_id', $quotation->id)->where('event', 'quote.referred')->exists());
        $this->assertTrue(Activity::withoutGlobalScopes()->where('subject_id', $quotation->id)->where('event', 'quote.started')->exists());

        $this->get(route('quote.resume', $token))
            ->assertOk()
            ->assertSee('An agent needs to look')
            ->assertDontSee('£');

        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $outsider = $this->staff('sales-agent', $riviera);
        $this->actingAs($outsider)->get(route('quotations.show', $quotation))->assertNotFound();

        $agent = $this->staff('sales-agent', $quotation->brand);
        $this->actingAs($agent)->put(route('quotations.private-car.update', $quotation), [
            'intent' => 'version',
            'risk' => [
                'registration' => 'AB12CDE',
                'make' => 'Ford',
                'model' => 'Fiesta',
                'convictions' => 'no',
                'claims' => 'no',
                'cover_type' => '1',
            ],
        ])->assertRedirect();

        $quotation->refresh();
        $first = $quotation->versions()->where('version_number', 1)->firstOrFail();
        $second = $quotation->versions()->where('version_number', 2)->firstOrFail();

        $this->assertSame('Focus', $first->proposal_data['motor_risk']['values']['model']);
        $this->assertSame('Fiesta', $second->proposal_data['motor_risk']['values']['model']);
        $this->assertSame(QuoteStatus::Draft, $quotation->status);
        $this->assertTrue(Activity::withoutGlobalScopes()->where('subject_id', $quotation->id)->where('event', 'quote.requoted')->exists());

        $this->actingAs($agent)->post(route('quotations.submissions.store', $quotation), [
            'contact_ids' => [(string) Str::ulid()],
        ])->assertNotFound();
    }

    public function test_a_clean_online_quotation_stays_draft_and_an_expired_one_is_abandoned_once(): void
    {
        $start = $this->post(route('quote.g2i.private-car.store'), [
            'registration' => 'CD34EFG',
            'make' => 'Volkswagen',
            'model' => 'Golf',
        ]);
        $token = basename((string) $start->headers->get('Location'));

        $this->post(route('quote.resume.update', $token), [
            'first_name' => 'Drew',
            'last_name' => 'Example',
            'email' => 'drew.example@example.com',
            'date_of_birth' => '1988-01-20',
            'postcode' => 'PO1 3HH',
            'address_line_1' => '2 Test Street',
            'city' => 'Portsmouth',
        ])->assertRedirect();
        $this->post(route('quote.resume.update', $token), [
            'licence_type' => 'F',
            'convictions' => 'no',
            'claims' => 'no',
        ])->assertRedirect();
        $this->post(route('quote.resume.update', $token), [
            'cover_type' => '1',
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        $quotation = Quotation::withoutGlobalScopes()->where('reference', 'like', 'QTE-G2I-%')->whereHas('customer', fn ($query) => $query->where('email', 'drew.example@example.com'))->firstOrFail();

        $this->assertSame(QuoteStatus::Draft, $quotation->status);
        $this->assertNull($quotation->latestVersion?->gross_premium);
        $this->assertSame('not_sent', $quotation->latestVersion?->proposal_data['open_gi'] ?? null);
        $this->assertTrue(Activity::withoutGlobalScopes()->where('subject_id', $quotation->id)->where('event', 'quote.awaiting_rating')->exists());

        $quotation->resume_expires_at = now()->subMinute();
        $quotation->save();

        $this->get(route('quote.resume', $token))->assertStatus(410);
        $this->get(route('quote.resume', $token))->assertStatus(410);

        $this->assertSame(QuoteStatus::Expired, $quotation->fresh()->status);
        $this->assertSame(1, Activity::withoutGlobalScopes()->where('subject_id', $quotation->id)->where('event', 'quote.abandoned')->count());
    }

    public function test_an_all_sport_requote_keeps_the_underwriter_submission(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $product = Product::query()->where('code', 'private_car')->firstOrFail();

        $this->actingAs($agent)->post(route('customers.store'), [
            'type' => 'individual',
            'first_name' => 'All',
            'last_name' => 'Sport',
            'email' => 'all.sport.requote@example.com',
        ])->assertRedirect();

        $customer = $allSport->customers()->where('email', 'all.sport.requote@example.com')->firstOrFail();

        $this->actingAs($agent)->post(route('quotations.store'), [
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        $quotation = Quotation::query()->where('customer_id', $customer->id)->firstOrFail();
        $version = $quotation->latestVersion;
        $proposal = is_array($version->proposal_data) ? $version->proposal_data : [];
        $proposal['motor_risk'] = [
            'product' => 'private_car',
            'values' => ['make' => 'Audi', 'model' => 'A4'],
            'additional_drivers' => [],
            'nvt_product' => null,
        ];
        $version->proposal_data = $proposal;
        $version->save();

        $organisation = UnderwriterOrganisation::query()->create([
            'brand_id' => $allSport->id,
            'name' => 'Directory Underwriter',
            'kind' => 'mga',
            'information_source' => 'Directory record',
            'status' => RecordStatus::Active,
        ]);
        $submission = UnderwriterSubmission::query()->create([
            'brand_id' => $allSport->id,
            'quotation_id' => $quotation->id,
            'underwriter_organisation_id' => $organisation->id,
            'status' => UnderwriterSubmissionStatus::Draft,
            'subject' => 'Quotation request',
            'body' => 'Please consider this risk.',
            'presentation' => [],
            'missing' => [],
        ]);

        $this->actingAs($agent)->put(route('quotations.private-car.update', $quotation), [
            'intent' => 'version',
            'risk' => ['make' => 'Audi', 'model' => 'A3', 'convictions' => 'no', 'claims' => 'no'],
        ])->assertRedirect();

        $this->assertSame(2, $quotation->fresh()->versions()->count());
        $this->assertTrue($quotation->underwriterSubmissions()->whereKey($submission->id)->exists());
        $this->assertSame('A4', $quotation->versions()->where('version_number', 1)->firstOrFail()->proposal_data['motor_risk']['values']['model']);

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('Submissions')
            ->assertDontSee('Got 2 Insure online quotation');

        try {
            app(RatingManager::class)->for('private_car');
            $this->fail('Private Car rating was available.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Taxi NVT', $exception->getMessage());
        }
    }

    public function test_an_agent_can_compare_a_revision_and_issue_a_continuation_link(): void
    {
        $start = $this->post(route('quote.g2i.private-car.store'), [
            'registration' => 'EF56GHI',
            'make' => 'Ford',
            'model' => 'Focus',
        ]);
        $token = basename((string) $start->headers->get('Location'));
        $this->post(route('quote.resume.update', $token), [
            'first_name' => 'Casey',
            'last_name' => 'Queue',
            'email' => 'casey.queue@example.com',
            'date_of_birth' => '1990-04-12',
            'postcode' => 'BN1 1AA',
            'address_line_1' => '1 Test Street',
            'city' => 'Brighton',
        ])->assertRedirect();
        $this->post(route('quote.resume.update', $token), [
            'licence_type' => 'F',
            'convictions' => 'yes',
            'claims' => 'no',
        ])->assertRedirect();
        $this->post(route('quote.resume.update', $token), [
            'cover_type' => '1',
            'inception_date' => now()->addWeek()->toDateString(),
        ])->assertRedirect();

        $quotation = Quotation::withoutGlobalScopes()->whereHas('customer', fn ($query) => $query->where('email', 'casey.queue@example.com'))->firstOrFail();
        $previousHash = $quotation->resume_token_hash;
        $agent = $this->staff('sales-agent', $quotation->brand);
        $riviera = $this->staff('sales-agent', Brand::query()->where('code', 'RIV')->firstOrFail());

        $this->actingAs($riviera)->get(route('quotations.intervention'))->assertNotFound();
        $this->actingAs($riviera)->post(route('quotations.continuation', $quotation))->assertNotFound();

        $this->actingAs($agent)->get(route('quotations.intervention'))
            ->assertOk()
            ->assertSee('Needs an agent')
            ->assertSee($quotation->reference)
            ->assertSee('brand/got-2-insure.png', false);

        $this->actingAs($agent)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Needs an agent');

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'history']))
            ->assertOk()
            ->assertSee('Quotation history')
            ->assertSee('only version');

        $this->actingAs($agent)->put(route('quotations.private-car.update', $quotation), [
            'intent' => 'version',
            'risk' => [
                'registration' => 'EF56GHI',
                'make' => 'Ford',
                'model' => 'Fiesta',
                'convictions' => 'no',
                'claims' => 'no',
                'cover_type' => '1',
            ],
        ])->assertRedirect();

        $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'requote']))
            ->assertOk()
            ->assertSee('Version 1 is the original')
            ->assertSee('Focus')
            ->assertSee('Fiesta');

        $issued = $this->actingAs($agent)->post(route('quotations.continuation', $quotation));
        $issued->assertRedirect();
        $url = (string) $issued->getSession()->get('continuation_url');
        $newToken = basename((string) parse_url($url, PHP_URL_PATH));

        $quotation->refresh();
        $this->assertNotSame($previousHash, $quotation->resume_token_hash);
        $this->get(route('quote.resume', $token))->assertNotFound();
        $this->get($url)->assertOk()->assertDontSee('£');

        $activity = Activity::withoutGlobalScopes()->where('subject_id', $quotation->id)->where('event', 'quote.continued')->firstOrFail();
        $this->assertFalse($activity->properties['insurer_called']);
        $this->assertStringNotContainsString($newToken, (string) json_encode($activity->properties));

        $quotation->status = QuoteStatus::Expired;
        $quotation->resume_expires_at = now()->subMinute();
        $quotation->save();

        $restored = $this->actingAs($agent)->post(route('quotations.continuation', $quotation));
        $restoredUrl = (string) $restored->getSession()->get('continuation_url');
        $quotation->refresh();

        $this->assertSame(QuoteStatus::Draft, $quotation->status);
        $this->get($url)->assertNotFound();
        $this->get($restoredUrl)->assertOk();
    }

    public function test_private_car_nvt_mapping_is_not_built(): void
    {
        $this->assertFalse(config('integrations.providers.nvt.private_car.enabled'));
        $this->assertNull(config('integrations.providers.nvt.private_car.product_code'));
        $this->assertNull(config('integrations.providers.nvt.private_car.vehicle_type'));
        $this->assertNull(config('integrations.providers.nvt.private_car.source'));

        $readiness = app(PrivateCarNvtReadiness::class)->forBrand(Brand::query()->where('code', 'G2I')->firstOrFail());
        $this->assertFalse($readiness['ready']);
        $this->assertNull($readiness['product_code']);
        $this->assertSame('not_configured', $readiness['credentials']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Taxi product TX');

        app(PrivateCarNvtMapper::class)->map(['registration' => 'EF56GHI']);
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

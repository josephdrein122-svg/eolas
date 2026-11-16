<?php

namespace Tests\Feature;

use App\Integrations\HostedQuotes\HostedQuotesTransport;
use App\Integrations\Nvt\PrivateCarNvtLists;
use App\Integrations\Nvt\PrivateCarNvtMapper;
use App\Models\Brand;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Motor\MotorJourneyAnswers;
use App\Services\Motor\MotorRiskProfile;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class G2iDriverContinuationTest extends TestCase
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

        $this->app->instance(HostedQuotesTransport::class, new class implements HostedQuotesTransport
        {
            public function call(string $operation, array $parameters): string
            {
                throw new RuntimeException('Open GI was called during a G2I driver save.');
            }
        });
    }

    public function test_g2i_accepts_the_nvt_employer_business_and_continues_to_address(): void
    {
        Http::preventStrayRequests();
        $g2i = Brand::query()->where('code', 'G2I')->firstOrFail();
        $agent = $this->staff($g2i);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => 'g2i.driver@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'g2i.driver@example.com'))->firstOrFail();

        $page = $this->actingAs($agent)->get(route('quotations.show', ['quotation' => $quotation, 'section' => 'driver']));
        $page->assertOk();
        $html = (string) $page->getContent();
        $employment = strpos($html, 'name="risk[employment_status]"');
        $occupation = strpos($html, 'name="risk[occupation]"');
        $business = strpos($html, 'name="risk[employers_business]"');
        $this->assertNotFalse($employment);
        $this->assertNotFalse($occupation);
        $this->assertNotFalse($business);
        $this->assertLessThan($occupation, $employment);
        $this->assertLessThan($business, $occupation);
        $page->assertSee('Have you lived in the UK since birth?')
            ->assertSee('Employer\'s business')
            ->assertDontSee('name="risk[industry]"', false)
            ->assertDontSee('name="risk[residents_since_birth]"', false)
            ->assertDontSee('name="risk[employer_business_type]"', false);

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'driver',
            'intent' => 'continue',
            'journey' => 'guided',
            'next' => 'address',
            'risk' => [
                'employment_status' => 'E',
                'occupation' => '225',
                'industry' => 'office',
                'employers_business' => '507',
                'licence_type' => 'F',
                'licence_date' => '2024-01-01',
                'uk_resident_since_birth' => 'no',
                'uk_resident_since' => '2024-01-01',
                'homeowner' => 'Y',
            ],
        ])->assertRedirect(route('quotations.show', ['quotation' => $quotation, 'journey' => 'guided', 'step' => 'address']));

        $quotation->refresh();
        $values = MotorRiskProfile::fromProposal('private_car', $quotation->latestVersion?->proposal_data ?? [])->values;
        $this->assertSame('507', $values['employers_business']);
        $this->assertSame('225', $values['occupation']);
        $this->assertSame('no', $values['residents_since_birth']);
        $this->assertSame('2024-01-01', $values['resident_date']);
        $this->assertNotSame('office', $values['industry'] ?? null);

        config([
            'integrations.providers.nvt.private_car.product_code' => 'MV',
            'integrations.providers.nvt.private_car.vehicle_type' => 'PC',
            'integrations.providers.nvt.private_car.source' => 'AGENT',
            'integrations.providers.nvt.private_car.activated' => true,
        ]);
        $answers = app(PrivateCarNvtLists::class)->apply($values);
        $this->assertSame('507', $answers['nvt_employment_code']);
        $this->assertSame('225', $answers['nvt_occupation_code']);
        $mapped = app(PrivateCarNvtMapper::class)->map($values);
        $this->assertSame('507', $mapped['request']['Drivers'][0]['Person']['MainEmployment']);
        $this->assertSame('N', $mapped['request']['Drivers'][0]['Person']['ResidentsSinceBirth']);
        $this->assertStringNotContainsString('BusType', json_encode($mapped));
        Http::assertNothingSent();
    }

    public function test_an_unknown_nvt_business_code_is_rejected_on_the_employer_question(): void
    {
        Http::preventStrayRequests();
        $g2i = Brand::query()->where('code', 'G2I')->firstOrFail();
        $agent = $this->staff($g2i);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'email' => 'g2i.invalid@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->whereHas('customer', fn ($query) => $query->where('email', 'g2i.invalid@example.com'))->firstOrFail();

        $this->actingAs($agent)->from(route('quotations.show', ['quotation' => $quotation, 'section' => 'driver']))
            ->put(route('quotations.agent.update', $quotation), [
                'section' => 'driver',
                'intent' => 'continue',
                'risk' => [
                    'employment_status' => 'E',
                    'occupation' => '225',
                    'employers_business' => '99999',
                    'licence_type' => 'F',
                    'licence_date' => '2024-01-01',
                    'uk_resident_since_birth' => 'yes',
                ],
            ])->assertRedirect()
            ->assertSessionHasErrors('risk.employers_business');

        $this->assertSame(
            'That employer\'s business is not on the NVT list for this question.',
            app(MotorJourneyAnswers::class)->completionErrors('driver', [
                'employment_status' => 'E',
                'employers_business' => '99999',
                'licence_date' => '2024-01-01',
                'uk_resident_since_birth' => 'yes',
            ], [], $g2i)['risk.employers_business'],
        );
    }

    public function test_open_gi_still_requires_its_own_employer_business_field(): void
    {
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $errors = app(MotorJourneyAnswers::class)->completionErrors('driver', [
            'employment_status' => 'E',
            'employers_business' => '507',
            'licence_date' => '2024-01-01',
            'uk_resident_since_birth' => 'yes',
        ], [], $allSport);

        $this->assertSame('Choose the employer\'s business.', $errors['risk.employer_business_type']);
        $this->assertArrayNotHasKey('risk.employers_business', $errors);
    }

    private function staff(Brand $brand): User
    {
        $user = User::factory()->create([
            'current_brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $user->brands()->attach($brand->id, ['is_default' => true]);
        $user->roles()->attach(
            Role::query()->where('slug', 'sales-agent')->firstOrFail()->id,
            ['brand_scope' => $brand->id],
        );

        return $user;
    }
}

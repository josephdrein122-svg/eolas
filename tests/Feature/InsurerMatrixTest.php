<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Insurer;
use App\Models\InsurerAppetiteRule;
use App\Models\InsurerMatrixEntry;
use App\Models\LeadSourceGuide;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\UnderwriterOrganisation;
use App\Models\User;
use App\Services\Motor\MotorRiskXml;
use App\Services\Underwriting\InsurerMatrixImporter;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InsurerMatrixTest extends TestCase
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

    public function test_the_workbook_import_stays_inactive_and_does_not_replace_insurers(): void
    {
        $allianz = Insurer::query()->create(['name' => 'Allianz', 'code' => 'ALZ', 'status' => 'active']);
        $north = Insurer::query()->where('code', 'DEMO-N')->firstOrFail();
        $before = Insurer::query()->count();

        $first = app(InsurerMatrixImporter::class)->import();
        $second = app(InsurerMatrixImporter::class)->import();

        $this->assertSame(16, $first['created']);
        $this->assertSame(0, $second['created']);
        $this->assertGreaterThan(0, $second['skipped']);
        $this->assertSame($before, Insurer::query()->count());
        $this->assertSame('Demonstration Insurer North', $north->fresh()->name);
        $this->assertSame(13, LeadSourceGuide::withoutGlobalScopes()->count());

        $entry = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:allianz')->firstOrFail();
        $this->assertSame($allianz->id, $entry->insurer_id);
        $this->assertSame('pending_review', $entry->review_status);
        $this->assertSame('inactive', $entry->status->value);
        $this->assertSame('HBR', $entry->brand->code);
        $this->assertTrue($entry->rules()->where('status', 'active')->doesntExist());
        $this->assertTrue($entry->rules()->where('review_status', 'approved')->doesntExist());

        $somerset = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:somerset-bridge')->firstOrFail();
        $this->assertNull($somerset->insurer_id);
        $this->assertTrue($somerset->rules()->where('category', 'age')->doesntExist());
        $this->assertStringContainsString('can look at 19', json_encode($somerset->details));

        $sabre = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:sabre')->firstOrFail();
        $this->assertTrue($sabre->rules()->where('category', 'occupation')->doesntExist());
        $this->assertStringContainsString('Currently not taking anything sports related', json_encode($sabre->details));

        $ers = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:ers')->firstOrFail();
        $this->assertTrue($ers->rules()->where('category', 'mileage')->doesntExist());
        $this->assertStringContainsString('15kmiles', json_encode($ers->details));

        $prestige = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:first-prestige')->firstOrFail();
        $this->assertSame('First Underwriting', $prestige->insurer_label);
        $this->assertSame('Prestige', $prestige->scheme_label);
        $this->assertNull($prestige->insurer_id);

        $rule = $entry->rules()->where('source_key', 'hbr:private_car:allianz:min-value')->firstOrFail();
        $rule->explanation = 'Manager wording';
        $rule->save();
        app(InsurerMatrixImporter::class)->import();
        $this->assertSame('Manager wording', $rule->fresh()->explanation);
        $this->assertSame(1, InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:allianz')->count());
    }

    public function test_managers_can_edit_the_matrix_and_agents_can_only_view_it(): void
    {
        app(InsurerMatrixImporter::class)->import();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $allSport);
        $agent = $this->staff('sales-agent', $allSport);
        $outsider = $this->staff('sales-agent', $riviera);
        InsurerMatrixEntry::withoutGlobalScopes()->create([
            'brand_id' => $riviera->id,
            'product_code' => 'private_car',
            'name' => 'Riviera Only Scheme',
            'review_status' => 'pending_review',
            'status' => 'inactive',
        ]);
        $entry = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:meteorwrite')->firstOrFail();

        $this->actingAs($agent)->get(route('underwriters.matrix.index'))
            ->assertOk()
            ->assertSee('Allianz')
            ->assertSee('View')
            ->assertSee('Reference data')
            ->assertDontSee('Riviera Only Scheme')
            ->assertDontSee('Add a scheme')
            ->assertDontSee('NET RATED - 12.5%')
            ->assertDontSee('08006783048');
        $this->actingAs($agent)->get(route('underwriters.matrix.index', ['panel' => 'reference']))
            ->assertOk()
            ->assertSee('Sports association')
            ->assertSee('not part of insurer appetite')
            ->assertDontSee('08006783048');
        $this->actingAs($outsider)->get(route('underwriters.matrix.index'))
            ->assertOk()
            ->assertDontSee('Allianz')
            ->assertSee('Riviera Only Scheme');
        $this->actingAs($agent)->get(route('underwriters.matrix.show', $entry))
            ->assertOk()
            ->assertSee('Meteorwrite')
            ->assertDontSee('NET RATED - 12.5%')
            ->assertDontSee('Approve rule');
        $this->actingAs($agent)->post(route('underwriters.matrix.rules.approve', [$entry, $entry->rules()->firstOrFail()]))
            ->assertForbidden();
        $this->actingAs($outsider)->get(route('underwriters.matrix.show', $entry))->assertNotFound();

        $this->actingAs($manager)->get(route('underwriters.matrix.show', $entry))
            ->assertOk()
            ->assertSee('NET RATED - 12.5%')
            ->assertSee('Save overview');
        $this->actingAs($manager)->get(route('underwriters.matrix.show', ['entry' => $entry, 'section' => 'appetite']))
            ->assertOk()
            ->assertSee('Approve rule')
            ->assertSee('Will look at all apart from provisional');
        $this->actingAs($manager)->put(route('underwriters.matrix.update', $entry), [
            'section' => 'overview',
            'name' => 'Meteorwrite',
            'review_status' => 'approved',
            'commission' => 'NET RATED - 12.5%',
            'benefits' => 'Reviewed benefits',
        ])->assertRedirect();
        $this->assertSame('approved', $entry->fresh()->review_status);
        $this->assertSame('inactive', $entry->fresh()->status->value);
        $this->assertSame('Reviewed benefits', $entry->fresh()->benefits);
        $this->actingAs($manager)->put(route('underwriters.matrix.update', $entry), [
            'section' => 'overview',
            'name' => 'Meteorwrite',
            'review_status' => 'approved',
            'status' => 'active',
            'commission' => 'NET RATED - 12.5%',
            'benefits' => 'Reviewed benefits',
        ])->assertRedirect();
        $this->assertSame('active', $entry->fresh()->status->value);

        $rule = $entry->rules()->where('operator', 'minimum')->firstOrFail();
        $this->actingAs($manager)->put(route('underwriters.matrix.rules.update', [$entry, $rule]), [
            'category' => 'age',
            'operator' => 'minimum',
            'value' => '22',
            'outcome' => 'outside_appetite',
            'explanation' => 'Reviewed minimum age of 22.',
            'source_text' => 'Age: 21+',
        ])->assertRedirect();
        $rule->refresh();
        $this->assertSame('22', $rule->value);
        $this->assertSame('pending_review', $rule->review_status);
        $this->assertSame('inactive', $rule->status->value);
        $this->actingAs($manager)->post(route('underwriters.matrix.rules.approve', [$entry, $rule]))->assertRedirect();
        $this->assertSame('active', $rule->fresh()->status->value);
        $this->actingAs($manager)->post(route('underwriters.matrix.rules.deactivate', [$entry, $rule]))->assertRedirect();
        $this->assertSame('inactive', $rule->fresh()->status->value);
        $this->assertTrue($entry->audits()->where('action', 'rule_approved')->exists());
    }

    public function test_approved_rules_warn_without_changing_the_rating(): void
    {
        app(InsurerMatrixImporter::class)->import();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $agent = $this->staff('sales-agent', $allSport);
        $manager = $this->staff('sales-manager', $allSport);
        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Adrian',
            'last_name' => 'Testbridge',
            'email' => 'adrian.appetite@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('brand_id', $allSport->id)->firstOrFail();
        $allianz = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:allianz')->firstOrFail();
        $ers = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:ers')->firstOrFail();
        $sabre = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:sabre')->firstOrFail();

        $this->actingAs($agent)->get(route('quotations.show', $quotation))
            ->assertOk()
            ->assertSee('No insurer appetite schemes are active');

        $this->activate($manager, $allianz, ['min-value', 'international', 'min-age', 'provisional']);
        $this->activate($manager, $ers, ['experience']);
        $this->activate($manager, $sabre, ['min-age']);
        $footballer = $allianz->rules()->where('source_key', 'hbr:private_car:allianz:footballer')->first();
        $this->assertNull($footballer);

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'vehicle',
            'intent' => 'save',
            'risk' => ['vehicle_value' => '1500'],
        ])->assertRedirect();
        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'driver',
            'intent' => 'save',
            'risk' => [
                'date_of_birth' => '2005-01-01',
                'licence_type' => 'full',
                'sporting_profession' => 'Rugby Player',
                'licence_date' => '2020-01-01',
            ],
        ])->assertRedirect();
        $version = $quotation->fresh()->latestVersion;
        $proposal = $version->proposal_data;
        $proposal['motor_risk']['values']['licence_type'] = 'international';
        $version->proposal_data = $proposal;
        $version->save();

        $this->actingAs($agent)->get(route('quotations.show', $quotation->fresh()))
            ->assertOk()
            ->assertSee('Allianz')
            ->assertSee('Outside stated appetite')
            ->assertSee('appetite-flag is-outside', false)
            ->assertSee('Vehicle value £1,500 is below the minimum of £2,000.')
            ->assertSee('International driving licences are not accepted under the configured criteria.')
            ->assertDontSee('Driver age 21 is below the minimum of 19.');

        $this->actingAs($agent)->put(route('quotations.agent.update', $quotation), [
            'section' => 'vehicle',
            'intent' => 'save',
            'risk' => ['vehicle_value' => '5000'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('5000', (string) ($quotation->fresh()->latestVersion->proposal_data['motor_risk']['values']['vehicle_value'] ?? ''));
        $this->actingAs($agent)->get(route('quotations.show', $quotation->fresh()))
            ->assertOk()
            ->assertDontSee('below the minimum of £2,000')
            ->assertSee('International driving licences are not accepted');

        $valueRule = $allianz->rules()->where('source_key', 'hbr:private_car:allianz:min-value')->firstOrFail();
        $this->actingAs($manager)->post(route('underwriters.matrix.rules.deactivate', [$allianz, $valueRule]))->assertRedirect();
        $version = $quotation->fresh()->latestVersion;
        $proposal = $version->proposal_data;
        $proposal['motor_risk']['values']['vehicle_value'] = '1500';
        $proposal['motor_risk']['values']['licence_type'] = 'full';
        $proposal['motor_risk']['values']['date_of_birth'] = '2010-06-01';
        $proposal['motor_risk']['values']['licence_date'] = '2026-08-01';
        $version->proposal_data = $proposal;
        $version->save();

        $this->actingAs($agent)->get(route('quotations.show', $quotation->fresh()))
            ->assertOk()
            ->assertSee('Driver age 16 is below the minimum of 19.')
            ->assertSee('Driving experience of')
            ->assertSee('below the minimum of 12 months')
            ->assertDontSee('below the minimum of £2,000')
            ->assertDontSee('Currently not taking anything sports related');

        $proposal['motor_risk']['values']['date_of_birth'] = '1992-01-01';
        $proposal['motor_risk']['values']['licence_type'] = 'full';
        $proposal['motor_risk']['values']['vehicle_value'] = '20000';
        $proposal['motor_risk']['values']['licence_date'] = '2016-01-01';
        unset($proposal['motor_risk']['values']['licence_held']);
        $version->proposal_data = $proposal;
        $version->save();
        $this->actingAs($agent)->get(route('quotations.show', $quotation->fresh()))
            ->assertOk()
            ->assertSee('No conflicts in the checked rules')
            ->assertSee('It is not an offer of cover.');

        $proposal['motor_risk']['values']['vehicle_value'] = '';
        $proposal['motor_risk']['values']['licence_date'] = '';
        $proposal['motor_risk']['values']['licence_held'] = '6';
        $version->proposal_data = $proposal;
        $version->save();
        $this->actingAs($agent)->get(route('quotations.show', $quotation->fresh()))
            ->assertOk()
            ->assertSee('Appetite not fully checked')
            ->assertDontSee('below the minimum of 12 months');

        $stored = $quotation->fresh()->latestVersion->proposal_data['motor_risk']['values'];
        $rating = app(MotorRiskXml::class)->build($stored);
        $this->assertStringNotContainsString('Allianz', $rating['xml']);
        $this->assertStringNotContainsString('Outside stated appetite', $rating['xml']);
        $this->assertSame(0, $quotation->fresh()->latestVersion->options()->count());
    }

    public function test_an_imported_scheme_links_to_an_existing_insurer_without_a_duplicate(): void
    {
        app(InsurerMatrixImporter::class)->import();
        $before = Insurer::query()->count();
        $entry = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:allianz')->firstOrFail();
        $this->assertNull($entry->insurer_id);
        $wording = $entry->rules()->firstOrFail()->explanation;

        Insurer::query()->create(['name' => 'Eridge', 'code' => 'ERI-1', 'status' => 'active']);
        Insurer::query()->create(['name' => 'Eridge', 'code' => 'ERI-2', 'status' => 'active']);
        $allianz = Insurer::query()->create(['name' => 'Allianz', 'code' => 'ALZ', 'status' => 'active']);
        $second = app(InsurerMatrixImporter::class)->import();

        $this->assertSame(1, $second['linked']);
        $this->assertSame(0, $second['created']);
        $this->assertSame($before + 3, Insurer::query()->count());
        $this->assertSame($allianz->id, $entry->fresh()->insurer_id);
        $this->assertSame($wording, $entry->rules()->firstOrFail()->fresh()->explanation);
        $this->assertNull(InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:eridge')->firstOrFail()->insurer_id);
        $this->assertSame(1, InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:allianz')->count());

        $manager = $this->staff('sales-manager', Brand::query()->where('code', 'HBR')->firstOrFail());
        $sabreInsurer = Insurer::query()->create(['name' => 'Sabre Insurance', 'code' => 'SAB', 'status' => 'active']);
        $sabre = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:sabre')->firstOrFail();
        $this->actingAs($manager)->put(route('underwriters.matrix.update', $sabre), [
            'section' => 'overview',
            'name' => 'Sabre',
            'review_status' => 'pending_review',
            'insurer_id' => $sabreInsurer->id,
        ])->assertRedirect();
        $this->assertSame($sabreInsurer->id, $sabre->fresh()->insurer_id);
        $this->assertSame($before + 4, Insurer::query()->count());
    }

    public function test_activating_a_scheme_does_not_approve_its_appetite_rules(): void
    {
        app(InsurerMatrixImporter::class)->import();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->staff('sales-manager', $allSport);
        $agent = $this->staff('sales-agent', $allSport);
        $entry = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:allianz')->firstOrFail();

        $this->actingAs($manager)->post(route('underwriters.matrix.status', $entry), ['status' => 'active'])->assertRedirect();
        $entry->refresh();
        $this->assertSame('active', $entry->status->value);
        $this->assertSame('pending_review', $entry->review_status);
        $this->assertSame(0, $entry->rules()->where('review_status', 'approved')->count());
        $this->assertSame(0, $entry->rules()->where('status', 'active')->count());

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Adrian',
            'last_name' => 'Testbridge',
            'email' => 'adrian.activation@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('brand_id', $allSport->id)->firstOrFail();
        $version = $quotation->latestVersion;
        $proposal = $version->proposal_data;
        $proposal['motor_risk']['values']['vehicle_value'] = '1500';
        $proposal['motor_risk']['values']['licence_type'] = 'international';
        $version->proposal_data = $proposal;
        $version->save();

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']))
            ->assertOk()
            ->assertSee('Send List')
            ->assertSee('Allianz')
            ->assertSee('Appetite not fully checked')
            ->assertDontSee('Outside stated appetite')
            ->assertDontSee('below the minimum of £2,000');
    }

    public function test_underwriter_forms_list_matrix_insurers_instead_of_demonstration_records(): void
    {
        app(InsurerMatrixImporter::class)->import();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $manager = $this->staff('sales-manager', $allSport);
        $product = Product::query()->where('code', 'private_car')->firstOrFail();
        $before = Insurer::query()->count();

        $this->actingAs($manager)->get(route('underwriters.index'))
            ->assertOk()
            ->assertSee('Allianz')
            ->assertSee('Add organisation')
            ->assertDontSee('Demonstration Insurer North')
            ->assertDontSee('Demonstration Insurer South');
        $entry = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:allianz')->firstOrFail();
        $this->actingAs($manager)->get(route('underwriters.matrix.show', $entry))
            ->assertOk()
            ->assertDontSee('Demonstration Insurer North');

        $this->actingAs($manager)->post(route('underwriters.store'), [
            'name' => 'Allianz desk',
            'kind' => 'insurer',
            'insurer_id' => 'label:Allianz',
            'product_ids' => [$product->id],
            'information_source' => 'Insurer matrix',
            'status' => 'active',
        ])->assertRedirect();

        $linked = Insurer::query()->where('name', 'Allianz')->firstOrFail();
        $organisation = UnderwriterOrganisation::query()->where('name', 'Allianz desk')->firstOrFail();
        $this->assertSame($before + 1, Insurer::query()->count());
        $this->assertSame($linked->id, $organisation->insurer_id);
        $this->assertFalse(str_starts_with((string) $linked->code, 'DEMO-'));

        $this->actingAs($manager)->post(route('underwriters.store'), [
            'name' => 'Allianz second desk',
            'kind' => 'insurer',
            'insurer_id' => 'label:Allianz',
            'product_ids' => [$product->id],
            'information_source' => 'Insurer matrix',
            'status' => 'active',
        ])->assertRedirect();
        $this->assertSame($before + 1, Insurer::query()->count());
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function activate(User $manager, InsurerMatrixEntry $entry, array $keys): void
    {
        $this->actingAs($manager)->post(route('underwriters.matrix.status', $entry), ['status' => 'active'])->assertRedirect();

        foreach ($keys as $key) {
            $rule = InsurerAppetiteRule::withoutGlobalScopes()->where('source_key', $entry->source_key.':'.$key)->firstOrFail();
            $this->actingAs($manager)->post(route('underwriters.matrix.rules.approve', [$entry, $rule]))->assertRedirect();
        }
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

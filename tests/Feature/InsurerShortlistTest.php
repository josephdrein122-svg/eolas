<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\InsurerMatrixEntry;
use App\Models\InsurerShortlistItem;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\User;
use App\Services\Motor\MotorRiskXml;
use App\Services\Underwriting\InsurerMatrixImporter;
use Database\Seeders\AccessCatalogueSeeder;
use Database\Seeders\InsuranceCatalogueSeeder;
use Database\Seeders\OrganisationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InsurerShortlistTest extends TestCase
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

    public function test_an_all_sport_agent_can_move_insurers_without_losing_the_row_or_changing_rating(): void
    {
        app(InsurerMatrixImporter::class)->import();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $manager = $this->staff('sales-manager', $allSport);
        $agent = $this->staff('sales-agent', $allSport);
        $allianz = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:allianz')->firstOrFail();
        $sabre = InsurerMatrixEntry::withoutGlobalScopes()->where('source_key', 'hbr:private_car:sabre')->firstOrFail();
        $this->actingAs($manager)->post(route('underwriters.matrix.status', $allianz), ['status' => 'active'])->assertRedirect();
        $this->actingAs($manager)->post(route('underwriters.matrix.status', $sabre), ['status' => 'active'])->assertRedirect();
        $this->actingAs($manager)->post(route('underwriters.matrix.rules.approve', [
            $allianz,
            $allianz->rules()->where('source_key', 'hbr:private_car:allianz:min-value')->firstOrFail(),
        ]))->assertRedirect();
        $this->actingAs($manager)->post(route('underwriters.matrix.rules.approve', [
            $allianz,
            $allianz->rules()->where('source_key', 'hbr:private_car:allianz:international')->firstOrFail(),
        ]))->assertRedirect();

        $this->actingAs($agent)->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Adrian',
            'last_name' => 'Testbridge',
            'email' => 'adrian.shortlist@example.com',
        ])->assertRedirect();
        $quotation = Quotation::query()->where('brand_id', $allSport->id)->firstOrFail();
        $version = $quotation->latestVersion;
        $proposal = $version->proposal_data;
        $proposal['motor_risk']['values']['vehicle_value'] = '1500';
        $proposal['motor_risk']['values']['licence_type'] = 'international';
        $version->proposal_data = $proposal;
        $version->save();

        $page = $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries']));
        $page->assertOk()
            ->assertSee('Send List')
            ->assertSee('Not Used')
            ->assertSee('Allianz')
            ->assertSee('Sabre')
            ->assertSee('Outside stated appetite')
            ->assertSee('appetite-flag is-outside', false)
            ->assertSee('Vehicle value £1,500 is below the minimum of £2,000.')
            ->assertSee('International driving licences are not accepted under the configured criteria.')
            ->assertSee('personalbrokerbespoke@allianz.co.uk')
            ->assertSee('Prepare email')
            ->assertSee('Remove Allianz from the send list')
            ->assertSee('Appetite not fully checked');
        $this->assertSame(2, InsurerShortlistItem::withoutGlobalScopes()->where('quotation_id', $quotation->id)->count());

        $allianzItem = InsurerShortlistItem::withoutGlobalScopes()
            ->where('quotation_id', $quotation->id)
            ->where('insurer_matrix_entry_id', $allianz->id)
            ->firstOrFail();
        $allianzItem->draft_body = 'A personal note for Allianz only.';
        $allianzItem->draft_status = 'draft';
        $allianzItem->save();

        $this->actingAs($agent)->post(route('quotations.shortlist.move', [$quotation, $allianzItem]), [
            'placement' => 'not_used',
            'removal_reason' => 'Asked for a referral first',
        ])->assertRedirect();

        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries', 'shortlist' => 'send']))
            ->assertOk()
            ->assertSee('Sabre')
            ->assertDontSee('Remove Allianz from the send list');
        $this->actingAs($agent)->get(route('quotations.panel', ['quotation' => $quotation, 'panel' => 'enquiries', 'shortlist' => 'unused']))
            ->assertOk()
            ->assertSee('Allianz')
            ->assertSee('Asked for a referral first')
            ->assertSee('Email draft retained for this insurer.')
            ->assertSee('Outside stated appetite')
            ->assertSee('Restore Allianz to the send list');

        $allianzItem->refresh();
        $this->assertSame('not_used', $allianzItem->placement);
        $this->assertSame('A personal note for Allianz only.', $allianzItem->draft_body);
        $this->assertSame(2, InsurerShortlistItem::withoutGlobalScopes()->where('quotation_id', $quotation->id)->count());

        $this->actingAs($agent)->post(route('quotations.shortlist.move', [$quotation, $allianzItem]), [
            'placement' => 'send_list',
        ])->assertRedirect();
        $this->assertSame('send_list', $allianzItem->fresh()->placement);
        $this->assertSame('A personal note for Allianz only.', $allianzItem->fresh()->draft_body);

        $this->actingAs($this->staff('sales-agent', $riviera))->post(route('quotations.new.store'), [
            'product_id' => Product::query()->where('code', 'private_car')->firstOrFail()->id,
            'first_name' => 'Sam',
            'last_name' => 'Patel',
            'email' => 'sam.shortlist@example.com',
        ])->assertRedirect();
        $other = Quotation::query()->where('brand_id', $riviera->id)->firstOrFail();
        $this->actingAs($this->staff('sales-agent', $riviera))->get(route('quotations.show', $other))
            ->assertOk()
            ->assertDontSee('Send List');
        $this->actingAs($this->staff('sales-agent', $riviera))
            ->post(route('quotations.shortlist.move', [$quotation, $allianzItem]), ['placement' => 'not_used'])
            ->assertNotFound();

        $stored = $quotation->fresh()->latestVersion->proposal_data['motor_risk']['values'];
        $rating = app(MotorRiskXml::class)->build($stored);
        $this->assertStringNotContainsString('Allianz', $rating['xml']);
        $this->assertStringNotContainsString('Send List', $rating['xml']);
        $this->assertSame(0, $quotation->fresh()->latestVersion->options()->count());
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

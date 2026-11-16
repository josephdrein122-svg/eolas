<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\BrandSetting;
use App\Models\LegalEntity;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Seeder;

class OrganisationSeeder extends Seeder
{
    public function run(): void
    {
        $rivieraEntity = LegalEntity::query()->updateOrCreate(
            ['company_number' => '99999901'],
            [
                'name' => 'Riviera Insurance Group Ltd',
                'fca_number' => 'FCA-DEMO-100',
                'address_line_1' => '1 Harbour Parade',
                'city' => 'Brighton',
                'postcode' => 'BN1 1AA',
                'country' => 'GB',
                'status' => 'active',
            ],
        );

        $allSportEntity = LegalEntity::query()->updateOrCreate(
            ['company_number' => '99999902'],
            [
                'name' => 'All Sport Insurance',
                'fca_number' => 'FCA-DEMO-200',
                'address_line_1' => '14 Queen Street',
                'city' => 'Portsmouth',
                'postcode' => 'PO1 3HH',
                'country' => 'GB',
                'status' => 'active',
            ],
        );

        $riviera = Brand::query()->updateOrCreate(
            ['code' => 'RIV'],
            [
                'legal_entity_id' => $rivieraEntity->id,
                'name' => 'Riviera Insurance',
                'slug' => 'riviera-insurance',
                'logo_path' => 'brand/riviera.png',
                'primary_colour' => '#0a5769',
                'email' => 'hello@riviera.example',
                'phone' => '01273 000 100',
                'website' => 'https://example.com/riviera',
                'address_line_1' => '1 Harbour Parade',
                'city' => 'Brighton',
                'postcode' => 'BN1 1AA',
                'country' => 'GB',
                'status' => 'active',
            ],
        );

        $allSport = Brand::query()->updateOrCreate(
            ['code' => 'HBR'],
            [
                'legal_entity_id' => $allSportEntity->id,
                'name' => 'All Sport Insurance',
                'slug' => 'all-sport-insurance',
                'logo_path' => 'brand/all-sport.png',
                'primary_colour' => '#1f4b5a',
                'email' => 'hello@harbour.example',
                'phone' => '023 0000 2000',
                'address_line_1' => '14 Queen Street',
                'city' => 'Portsmouth',
                'postcode' => 'PO1 3HH',
                'country' => 'GB',
                'status' => 'active',
            ],
        );

        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $riviera->id, 'key' => 'document_footer'],
            ['value' => ['text' => 'Riviera Insurance is a demonstration brand.']],
        );
        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $allSport->id, 'key' => 'document_footer'],
            ['value' => ['text' => 'All Sport Insurance is a separate demonstration brand and does not share Riviera customers. Official FCA, address, telephone, email and logo details have not been supplied.']],
        );
        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $allSport->id, 'key' => 'quotation_reference_prefix'],
            ['value' => ['prefix' => 'ASI']],
        );
        $got2Entity = LegalEntity::query()->updateOrCreate(
            ['company_number' => '99999903'],
            [
                'name' => 'Got 2 Insure',
                'fca_number' => null,
                'country' => 'GB',
                'status' => 'active',
            ],
        );
        $got2 = Brand::query()->updateOrCreate(
            ['code' => 'G2I'],
            [
                'legal_entity_id' => $got2Entity->id,
                'name' => 'Got 2 Insure',
                'slug' => 'got-2-insure',
                'logo_path' => 'brand/got-2-insure.png',
                'primary_colour' => '#1d4e89',
                'country' => 'GB',
                'status' => 'active',
            ],
        );
        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $got2->id, 'key' => 'document_footer'],
            ['value' => ['text' => 'Got 2 Insure is a separate demonstration broker. Official FCA, address, telephone, email and logo details have not been supplied.']],
        );
        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $got2->id, 'key' => 'quotation_reference_prefix'],
            ['value' => ['prefix' => 'G2I']],
        );
        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $got2->id, 'key' => 'official_details'],
            ['value' => ['status' => 'unconfirmed', 'text' => 'Official contact details have not been supplied. Nothing on this brand should be treated as a registered address or FCA number.']],
        );
        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $got2->id, 'key' => 'private_car_workflow'],
            ['value' => ['mode' => 'online']],
        );
        Branch::query()->updateOrCreate(
            ['brand_id' => $got2->id, 'code' => 'WEB'],
            ['legal_entity_id' => $got2Entity->id, 'name' => 'Online', 'status' => 'active'],
        );

        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $allSport->id, 'key' => 'private_car_market_journey'],
            ['value' => ['enabled' => true]],
        );
        BrandSetting::query()->updateOrCreate(
            ['brand_id' => $allSport->id, 'key' => 'official_details'],
            ['value' => [
                'status' => 'unconfirmed',
                'text' => 'Official FCA number, address, telephone, email and logo have not been supplied. The contact fields stored on this brand are the previous demonstration placeholders and are not All Sport Insurance\'s official details.',
            ]],
        );

        $brighton = Branch::query()->updateOrCreate(
            ['brand_id' => $riviera->id, 'code' => 'BTN'],
            ['legal_entity_id' => $rivieraEntity->id, 'name' => 'Brighton', 'city' => 'Brighton', 'postcode' => 'BN1 1AA', 'status' => 'active'],
        );
        Branch::query()->updateOrCreate(
            ['brand_id' => $allSport->id, 'code' => 'PME'],
            ['legal_entity_id' => $allSportEntity->id, 'name' => 'Portsmouth', 'city' => 'Portsmouth', 'postcode' => 'PO1 3HH', 'status' => 'active'],
        );

        $sales = Team::query()->updateOrCreate(
            ['brand_id' => $riviera->id, 'code' => 'SALES'],
            ['branch_id' => $brighton->id, 'name' => 'Riviera Sales', 'description' => 'New business'],
        );
        Team::query()->updateOrCreate(
            ['brand_id' => $riviera->id, 'code' => 'RENEW'],
            ['branch_id' => $brighton->id, 'name' => 'Riviera Renewals', 'description' => 'Renewal cycle'],
        );

        $this->user('Alex Morgan', 'alex.morgan@eolas.test', 'Super Administrator', 'super-administrator', [$riviera, $allSport], '*', null);
        $this->user('Rita Shaw', 'rita.shaw@eolas.test', 'Group Administrator', 'group-administrator', [$riviera, $allSport], null, null);
        $this->user('Jordan Lee', 'jordan.lee@eolas.test', 'Branch Manager', 'branch-manager', [$riviera], null, null);
        $this->user('Nia Cole', 'nia.cole@eolas.test', 'Product Manager', 'product-manager', [$riviera], null, $riviera);
        $sam = $this->user('Sam Patel', 'sam.patel@eolas.test', 'Sales Agent', 'sales-agent', [$riviera], null, $riviera);
        $sam->teams()->syncWithoutDetaching([$sales->id]);
        $this->user('Casey Brooks', 'casey.brooks@eolas.test', 'Renewals Agent', 'renewals-agent', [$allSport], null, $allSport);
        $this->user('Priya Nair', 'priya.nair@eolas.test', 'Read Only', 'read-only', [$riviera], null, $riviera);
    }

    /**
     * @param  list<Brand>  $brands
     */
    private function user(string $name, string $email, string $job, string $roleSlug, array $brands, ?string $scope, ?Brand $only): User
    {
        $attributes = [
            'name' => $name,
            'job_title' => $job,
            'status' => 'active',
            'email_verified_at' => now(),
            'current_brand_id' => $brands[0]->id,
        ];

        $user = User::query()->where('email', $email)->first();

        if ($user) {
            $user->fill($attributes)->save();
        } else {
            $user = User::query()->create([
                ...$attributes,
                'email' => $email,
                'password' => (string) config('eolas.demo_password'),
            ]);
        }

        $user->brands()->sync(collect($brands)->mapWithKeys(fn (Brand $brand, int $index): array => [
            $brand->id => ['is_default' => $index === 0],
        ])->all());

        $role = Role::query()->where('slug', $roleSlug)->firstOrFail();
        $user->roles()->wherePivot('role_id', $role->id)->detach();

        if ($scope === '*') {
            $user->roles()->attach($role->id, ['brand_scope' => '*']);
        } else {
            foreach ($only ? [$only] : $brands as $brand) {
                $user->roles()->attach($role->id, ['brand_scope' => $brand->id]);
            }
        }

        return $user;
    }
}

<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\Insurer;
use App\Models\Product;
use App\Models\ProductVersion;
use App\Models\Scheme;
use Illuminate\Database\Seeder;

class InsuranceCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        $products = [
            ['code' => 'taxi', 'name' => 'Taxi', 'category' => 'motor', 'description' => 'Taxi and private hire.'],
            ['code' => 'private_car', 'name' => 'Private Car', 'category' => 'motor', 'description' => 'Private car insurance. Open GI Hosted eQuotes Motor is the intended rating provider, and rating is not authorised.'],
            ['code' => 'courier', 'name' => 'Courier', 'category' => 'motor', 'description' => 'Courier and delivery use.'],
            ['code' => 'gap', 'name' => 'GAP', 'category' => 'motor', 'description' => 'Guaranteed asset protection.'],
            ['code' => 'wedding', 'name' => 'Wedding', 'category' => 'personal', 'description' => 'Wedding insurance.'],
            ['code' => 'cycle', 'name' => 'Cycle', 'category' => 'personal', 'description' => 'Cycle insurance.'],
            ['code' => 'rent', 'name' => 'Rent Guarantee', 'category' => 'property', 'description' => 'Rent guarantee.'],
            ['code' => 'home', 'name' => 'Home', 'category' => 'property', 'description' => 'Home insurance.'],
            ['code' => 'commercial', 'name' => 'Commercial', 'category' => 'commercial', 'description' => 'Commercial combined and liability.'],
        ];

        foreach ($products as $product) {
            $record = Product::query()->updateOrCreate(
                ['code' => $product['code']],
                [...$product, 'status' => 'active'],
            );

            ProductVersion::query()->updateOrCreate(
                ['product_id' => $record->id, 'version' => 1],
                [
                    'status' => 'active',
                    'effective_from' => '2026-01-01',
                    'field_schema' => $this->schema($product['code']),
                ],
            );
        }

        $north = Insurer::query()->updateOrCreate(
            ['code' => 'DEMO-N'],
            ['name' => 'Demonstration Insurer North', 'status' => 'active'],
        );
        $south = Insurer::query()->updateOrCreate(
            ['code' => 'DEMO-S'],
            ['name' => 'Demonstration Insurer South', 'status' => 'active'],
        );

        foreach (['taxi' => $north, 'home' => $south, 'commercial' => $north, 'gap' => $south, 'wedding' => $north] as $code => $insurer) {
            $product = Product::query()->where('code', $code)->firstOrFail();
            Scheme::query()->updateOrCreate(
                ['insurer_id' => $insurer->id, 'code' => strtoupper($code).'-DEMO'],
                ['product_id' => $product->id, 'name' => $product->name.' demonstration scheme', 'status' => 'active'],
            );
        }

        $riviera = Brand::query()->where('code', 'RIV')->firstOrFail();
        $allSport = Brand::query()->where('code', 'HBR')->firstOrFail();
        $got2 = Brand::query()->where('code', 'G2I')->firstOrFail();
        $byCode = Product::query()->get()->keyBy('code');

        $riviera->products()->sync([
            $byCode['taxi']->id => ['is_active' => true],
            $byCode['private_car']->id => ['is_active' => true],
            $byCode['courier']->id => ['is_active' => true],
            $byCode['gap']->id => ['is_active' => true],
            $byCode['wedding']->id => ['is_active' => true],
            $byCode['home']->id => ['is_active' => true],
            $byCode['commercial']->id => ['is_active' => true],
        ]);
        $allSport->products()->sync([
            $byCode['private_car']->id => ['is_active' => true],
            $byCode['wedding']->id => ['is_active' => true],
            $byCode['cycle']->id => ['is_active' => true],
            $byCode['rent']->id => ['is_active' => true],
            $byCode['commercial']->id => ['is_active' => true],
        ]);
        $got2->products()->sync([
            $byCode['private_car']->id => ['is_active' => true],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(string $code): array
    {
        return [
            'product' => $code,
            'fields' => match ($code) {
                'taxi', 'courier' => ['vehicle_registration', 'use', 'drivers'],
                'private_car' => ['registration', 'make', 'model', 'year', 'engine_size', 'fuel', 'vehicle_value', 'occupation', 'industry', 'sporting_profession', 'usage', 'drivers', 'licence', 'convictions', 'claims', 'ncb_years', 'overnight_parking', 'annual_mileage', 'postcode', 'cover_type', 'voluntary_excess', 'inception_date', 'disclosures'],
                'gap' => ['registration', 'make', 'model', 'year', 'purchase_price', 'purchase_date', 'cover_type', 'term_years', 'indemnity_limit'],
                'home', 'rent' => ['risk_address', 'property_type'],
                'wedding' => ['ceremony_date', 'ceremony_venue', 'cover_level', 'partner', 'reception'],
                'cycle' => ['make', 'value'],
                default => ['business_description', 'turnover'],
            },
        ];
    }
}

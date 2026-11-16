<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $productId = DB::table('products')->where('code', 'private_car')->value('id');

        if ($productId === null) {
            $productId = (string) Str::ulid();
            $now = now();

            DB::table('products')->insert([
                'id' => $productId,
                'code' => 'private_car',
                'name' => 'Private Car',
                'category' => 'motor',
                'description' => 'Private car insurance prepared by an agent. No insurer API is connected for this product.',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('product_versions')->insert([
                'id' => (string) Str::ulid(),
                'product_id' => $productId,
                'version' => 1,
                'status' => 'active',
                'effective_from' => '2026-01-01',
                'field_schema' => json_encode([
                    'product' => 'private_car',
                    'model' => 'motor_risk',
                    'nvt_product' => null,
                    'fields' => [
                        'registration', 'make', 'model', 'year', 'engine_size', 'fuel', 'vehicle_value',
                        'occupation', 'industry', 'sporting_profession', 'usage', 'licence_type',
                        'licence_date', 'licence_number', 'convictions', 'claims', 'ncb_years',
                        'overnight_parking', 'annual_mileage', 'postcode', 'address', 'cover_type',
                        'voluntary_excess', 'inception_date', 'additional_drivers', 'disclosures',
                    ],
                ]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $brandId = DB::table('brands')->where('code', 'HBR')->value('id');

        if ($brandId === null) {
            return;
        }

        $attached = DB::table('brand_product')
            ->where('brand_id', $brandId)
            ->where('product_id', $productId)
            ->exists();

        if (! $attached) {
            DB::table('brand_product')->insert([
                'brand_id' => $brandId,
                'product_id' => $productId,
                'is_active' => true,
            ]);
        }
    }

    public function down(): void
    {
        $productId = DB::table('products')->where('code', 'private_car')->value('id');

        if ($productId === null || DB::table('quotations')->where('product_id', $productId)->exists()) {
            return;
        }

        DB::table('brand_product')->where('product_id', $productId)->delete();
        DB::table('product_versions')->where('product_id', $productId)->delete();
        DB::table('products')->where('id', $productId)->delete();
    }
};

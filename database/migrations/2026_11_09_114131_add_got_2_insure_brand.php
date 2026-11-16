<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $entityId = DB::table('legal_entities')->where('company_number', '99999903')->value('id');

        if ($entityId === null) {
            $entityId = (string) Str::ulid();
            DB::table('legal_entities')->insert([
                'id' => $entityId,
                'name' => 'Got 2 Insure',
                'company_number' => '99999903',
                'fca_number' => null,
                'country' => 'GB',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $brandId = DB::table('brands')->where('code', 'G2I')->value('id');

        if ($brandId === null) {
            $brandId = (string) Str::ulid();
            DB::table('brands')->insert([
                'id' => $brandId,
                'legal_entity_id' => $entityId,
                'name' => 'Got 2 Insure',
                'slug' => 'got-2-insure',
                'code' => 'G2I',
                'logo_path' => 'brand/eolas-logo.jpg',
                'primary_colour' => '#1d4e89',
                'country' => 'GB',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $settings = [
            'document_footer' => ['text' => 'Got 2 Insure is a separate demonstration broker. Official FCA, address, telephone, email and logo details have not been supplied.'],
            'quotation_reference_prefix' => ['prefix' => 'G2I'],
            'official_details' => ['status' => 'unconfirmed', 'text' => 'Official contact details have not been supplied. Nothing on this brand should be treated as a registered address or FCA number.'],
            'private_car_workflow' => ['mode' => 'online'],
        ];

        foreach ($settings as $key => $value) {
            $exists = DB::table('brand_settings')->where('brand_id', $brandId)->where('key', $key)->exists();

            if (! $exists) {
                DB::table('brand_settings')->insert([
                    'id' => (string) Str::ulid(),
                    'brand_id' => $brandId,
                    'key' => $key,
                    'value' => json_encode($value),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $branchExists = DB::table('branches')->where('brand_id', $brandId)->where('code', 'WEB')->exists();

        if (! $branchExists) {
            DB::table('branches')->insert([
                'id' => (string) Str::ulid(),
                'brand_id' => $brandId,
                'legal_entity_id' => $entityId,
                'name' => 'Online',
                'code' => 'WEB',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $productId = DB::table('products')->where('code', 'private_car')->value('id');

        if ($productId === null) {
            return;
        }

        $attached = DB::table('brand_product')->where('brand_id', $brandId)->where('product_id', $productId)->exists();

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
        $brandId = DB::table('brands')->where('code', 'G2I')->value('id');

        if ($brandId === null) {
            return;
        }

        if (DB::table('quotations')->where('brand_id', $brandId)->exists()) {
            return;
        }

        DB::table('brand_product')->where('brand_id', $brandId)->delete();
        DB::table('brand_settings')->where('brand_id', $brandId)->delete();
        DB::table('branches')->where('brand_id', $brandId)->delete();
        DB::table('brands')->where('id', $brandId)->delete();
        DB::table('legal_entities')->where('company_number', '99999903')->delete();
    }
};

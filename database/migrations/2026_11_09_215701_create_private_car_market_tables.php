<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('private_car_market_actions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quote_version_id')->nullable()->constrained('quote_versions')->nullOnDelete();
            $table->string('kind', 40);
            $table->string('status', 40);
            $table->string('operation', 80)->nullable();
            $table->string('provider_reference', 120)->nullable();
            $table->string('returned_reference', 120)->nullable();
            $table->json('outcome')->nullable();
            $table->text('error_message')->nullable();
            $table->foreignUlid('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->index(['quotation_id', 'kind', 'status'], 'pc_market_actions_lookup');
        });

        Schema::create('private_car_sale_selections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quote_version_id')->nullable()->constrained('quote_versions')->nullOnDelete();
            $table->foreignUlid('underwriter_response_id')->nullable()->constrained('underwriter_responses')->nullOnDelete();
            $table->string('insurer_name');
            $table->string('scheme')->nullable();
            $table->string('source', 40);
            $table->decimal('insurer_premium', 12, 2)->nullable();
            $table->decimal('ipt', 12, 2)->nullable();
            $table->decimal('broker_fee', 12, 2)->nullable();
            $table->decimal('total_customer_premium', 12, 2)->nullable();
            $table->string('excess')->nullable();
            $table->string('cover')->nullable();
            $table->date('inception_date')->nullable();
            $table->string('payment_status', 40)->default('not_started');
            $table->string('issuance_status', 40)->default('not_issued');
            $table->string('insurer_policy_reference')->nullable();
            $table->foreignUlid('selected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('selected_at')->nullable();
            $table->timestamps();
        });

        Schema::table('underwriter_submissions', function (Blueprint $table) {
            $table->string('delivery_evidence', 40)->default('draft')->after('status');
        });

        $brandId = DB::table('brands')->where('code', 'HBR')->value('id');

        if (is_string($brandId) && $brandId !== '' && ! DB::table('brand_settings')->where('brand_id', $brandId)->where('key', 'private_car_market_journey')->exists()) {
            $now = now();
            DB::table('brand_settings')->insert([
                'id' => (string) Str::ulid(),
                'brand_id' => $brandId,
                'key' => 'private_car_market_journey',
                'value' => json_encode(['enabled' => true]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $brandId = DB::table('brands')->where('code', 'HBR')->value('id');

        if (is_string($brandId) && $brandId !== '') {
            DB::table('brand_settings')->where('brand_id', $brandId)->where('key', 'private_car_market_journey')->delete();
        }

        Schema::table('underwriter_submissions', function (Blueprint $table) {
            $table->dropColumn('delivery_evidence');
        });
        Schema::dropIfExists('private_car_sale_selections');
        Schema::dropIfExists('private_car_market_actions');
    }
};

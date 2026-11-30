<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broker_loss_policies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->boolean('permitted')->default(false);
            $table->decimal('manager_limit', 10, 2)->nullable();
            $table->decimal('director_limit', 10, 2)->nullable();
            $table->decimal('director_required_above', 10, 2)->nullable();
            $table->decimal('monthly_budget', 12, 2)->nullable();
            $table->json('prohibited_products')->nullable();
            $table->json('prohibited_schemes')->nullable();
            $table->boolean('reason_required')->default(true);
            $table->boolean('finance_approval_required')->default(false);
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique('brand_id');
        });

        Schema::table('discount_approvals', function (Blueprint $table) {
            $table->json('funding_breakdown')->nullable()->after('funding_source');
        });
    }

    public function down(): void
    {
        Schema::table('discount_approvals', function (Blueprint $table) {
            $table->dropColumn('funding_breakdown');
        });

        Schema::dropIfExists('broker_loss_policies');
    }
};

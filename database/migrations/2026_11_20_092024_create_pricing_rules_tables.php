<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pricing_rules', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('provider_scheme_id')->nullable()->constrained('provider_schemes')->nullOnDelete();
            $table->string('product_code', 40)->nullable();
            $table->string('name');
            $table->string('rule_type', 40);
            $table->string('status', 16)->default('draft');
            $table->unsignedSmallInteger('priority')->default(100);
            $table->date('effective_from')->nullable();
            $table->date('effective_until')->nullable();
            $table->string('condition_field', 40);
            $table->string('condition_operator', 16);
            $table->string('condition_value', 120);
            $table->string('condition_value_to', 120)->nullable();
            $table->string('action', 16);
            $table->string('calculation_basis', 16)->nullable();
            $table->decimal('adjustment_value', 10, 2)->nullable();
            $table->string('funding_source', 32)->nullable();
            $table->decimal('permitted_limit', 10, 2)->nullable();
            $table->text('rationale')->nullable();
            $table->string('audience', 16)->default('both');
            $table->foreignUlid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['brand_id', 'status']);
        });

        Schema::create('pricing_rule_audits', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('pricing_rule_id')->constrained('pricing_rules')->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 32);
            $table->string('summary');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing_rule_audits');
        Schema::dropIfExists('pricing_rules');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_schemes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->string('provider', 32);
            $table->string('product_code', 64);
            $table->string('insurer_name')->nullable();
            $table->string('scheme_code')->nullable();
            $table->string('scheme_name')->nullable();
            $table->string('provider_key', 64);
            $table->string('discovery_status', 32)->default('discovered');
            $table->string('source_label');
            $table->boolean('exhaustive')->default(false);
            $table->unsignedInteger('seen_count')->default(0);
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'provider_key'], 'provider_schemes_brand_key');
            $table->index(['brand_id', 'provider', 'product_code'], 'provider_schemes_brand_lookup');
        });

        Schema::create('broker_scheme_controls', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('provider_scheme_id')->constrained('provider_schemes', 'id', 'broker_controls_scheme_fk')->cascadeOnDelete();
            $table->boolean('active')->default(true);
            $table->boolean('new_business')->default(true);
            $table->boolean('renewals')->default(true);
            $table->boolean('agent_available')->default(true);
            $table->boolean('customer_available')->default(true);
            $table->boolean('referral_only')->default(false);
            $table->string('adjustment_direction', 16)->default('none');
            $table->string('adjustment_basis', 16)->default('amount');
            $table->decimal('adjustment_value', 10, 2)->default(0);
            $table->text('notes')->nullable();
            $table->date('effective_from')->nullable();
            $table->date('effective_until')->nullable();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('provider_scheme_id', 'broker_controls_scheme_unique');
        });

        Schema::create('broker_scheme_audits', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('provider_scheme_id')->constrained('provider_schemes', 'id', 'broker_audits_scheme_fk')->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 32);
            $table->string('summary');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();

            $table->index(['brand_id', 'created_at'], 'broker_audits_brand_created');
        });

        Schema::create('provider_scheme_syncs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('new_count')->default(0);
            $table->unsignedInteger('changed_count')->default(0);
            $table->unsignedInteger('unchanged_count')->default(0);
            $table->unsignedInteger('scanned_results')->default(0);
            $table->json('summary');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_scheme_syncs');
        Schema::dropIfExists('broker_scheme_audits');
        Schema::dropIfExists('broker_scheme_controls');
        Schema::dropIfExists('provider_schemes');
    }
};

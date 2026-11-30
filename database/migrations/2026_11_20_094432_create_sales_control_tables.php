<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_authorities', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->string('scope', 16);
            $table->string('scope_key');
            $table->foreignUlid('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('role_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->json('product_codes')->nullable();
            $table->boolean('manual_quotes')->default(false);
            $table->boolean('amend_broker_fees')->default(false);
            $table->decimal('max_fixed_discount', 10, 2)->default(0);
            $table->decimal('max_percent_discount', 5, 2)->default(0);
            $table->decimal('max_fee_waiver', 10, 2)->default(0);
            $table->decimal('max_price_increase', 10, 2)->default(0);
            $table->boolean('request_overrides')->default(false);
            $table->boolean('approve_referrals')->default(false);
            $table->boolean('activate_pricing_rules')->default(false);
            $table->boolean('view_commission')->default(false);
            $table->boolean('authorise_quotes')->default(false);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['brand_id', 'scope_key']);
        });

        Schema::create('sales_authority_audits', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('sales_authority_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 32);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();
        });

        Schema::create('discount_approvals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('insurer_quote_option_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('adjustment', 16);
            $table->string('calculation_basis', 16);
            $table->decimal('existing_price', 10, 2);
            $table->decimal('proposed_price', 10, 2);
            $table->decimal('adjustment_amount', 10, 2);
            $table->decimal('insurer_total', 10, 2);
            $table->string('funding_source', 32);
            $table->decimal('authority_limit', 10, 2)->default(0);
            $table->text('reason');
            $table->string('status', 16)->default('pending');
            $table->text('decision_notes')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('rule_version')->nullable();
            $table->boolean('within_authority')->default(false);
            $table->foreignUlid('task_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['brand_id', 'quotation_id', 'status']);
        });

        Schema::create('discount_approval_audits', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('discount_approval_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 32);
            $table->decimal('original_value', 10, 2)->nullable();
            $table->decimal('proposed_value', 10, 2)->nullable();
            $table->string('funding_source', 32)->nullable();
            $table->text('reason')->nullable();
            $table->string('rule_version')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();
        });

        Schema::create('broker_referrals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('insurer_quote_option_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('pricing_rule_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 32);
            $table->string('provider', 40)->nullable();
            $table->string('insurer_name')->nullable();
            $table->string('scheme_code', 80)->nullable();
            $table->text('reason');
            $table->text('evidence')->nullable();
            $table->string('status', 32)->default('open');
            $table->text('decision_notes')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('rule_version')->nullable();
            $table->string('insurer_outcome', 32)->nullable();
            $table->foreignUlid('task_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['brand_id', 'quotation_id', 'status']);
        });

        Schema::create('broker_referral_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('broker_referral_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 32);
            $table->text('notes')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broker_referral_events');
        Schema::dropIfExists('broker_referrals');
        Schema::dropIfExists('discount_approval_audits');
        Schema::dropIfExists('discount_approvals');
        Schema::dropIfExists('sales_authority_audits');
        Schema::dropIfExists('sales_authorities');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('quotations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('legal_entity_id')->constrained('legal_entities');
            $table->foreignUlid('customer_id')->constrained();
            $table->foreignUlid('product_id')->constrained();
            $table->foreignUlid('product_version_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reference');
            $table->string('status')->index();
            $table->string('source')->default('manual');
            $table->date('inception_date');
            $table->date('expiry_date')->nullable();
            $table->char('currency', 3)->default('GBP');
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['brand_id', 'reference']);
            $table->index(['brand_id', 'status']);
        });

        Schema::create('quote_versions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('status');
            $table->json('proposal_data');
            $table->decimal('gross_premium', 14, 2)->nullable();
            $table->decimal('ipt', 14, 2)->nullable();
            $table->decimal('fees', 14, 2)->nullable();
            $table->decimal('total', 14, 2)->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['quotation_id', 'version_number']);
        });

        Schema::create('insurer_quote_options', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('quote_version_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('insurer_id')->constrained();
            $table->foreignUlid('scheme_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status');
            $table->decimal('gross_premium', 14, 2)->nullable();
            $table->decimal('ipt', 14, 2)->nullable();
            $table->decimal('fees', 14, 2)->nullable();
            $table->decimal('total', 14, 2)->nullable();
            $table->decimal('excess', 14, 2)->nullable();
            $table->char('currency', 3)->default('GBP');
            $table->json('response_data')->nullable();
            $table->string('external_reference')->nullable();
            $table->timestamp('quoted_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('policies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('legal_entity_id')->constrained('legal_entities');
            $table->foreignUlid('customer_id')->constrained();
            $table->foreignUlid('quotation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('product_id')->constrained();
            $table->foreignUlid('insurer_id')->constrained();
            $table->foreignUlid('scheme_id')->nullable()->constrained()->nullOnDelete();
            $table->string('policy_number');
            $table->string('status')->index();
            $table->date('inception_date');
            $table->date('expiry_date');
            $table->date('renewal_date')->nullable();
            $table->char('currency', 3)->default('GBP');
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['brand_id', 'policy_number']);
            $table->index(['brand_id', 'status', 'renewal_date']);
        });

        Schema::create('policy_versions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('policy_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('transaction_type');
            $table->string('status');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->json('snapshot');
            $table->decimal('gross_premium', 14, 2)->default(0);
            $table->decimal('ipt', 14, 2)->default(0);
            $table->decimal('fees', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['policy_id', 'version_number']);
        });

        Schema::create('policy_transactions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('policy_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('policy_version_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type');
            $table->date('effective_date');
            $table->decimal('gross_premium', 14, 2)->default(0);
            $table->decimal('ipt', 14, 2)->default(0);
            $table->decimal('commission', 14, 2)->default(0);
            $table->decimal('fees', 14, 2)->default(0);
            $table->decimal('net_amount', 14, 2)->default(0);
            $table->string('description')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['policy_id', 'effective_date']);
        });

        Schema::create('renewals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('policy_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('brand_id')->constrained();
            $table->string('status')->index();
            $table->date('renewal_date');
            $table->decimal('quoted_premium', 14, 2)->nullable();
            $table->foreignUlid('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['brand_id', 'status', 'renewal_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('renewals');
        Schema::dropIfExists('policy_transactions');
        Schema::dropIfExists('policy_versions');
        Schema::dropIfExists('policies');
        Schema::dropIfExists('insurer_quote_options');
        Schema::dropIfExists('quote_versions');
        Schema::dropIfExists('quotations');
    }
};

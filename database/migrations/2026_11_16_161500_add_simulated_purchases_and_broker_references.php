<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->string('simulated_broker_reference')->nullable()->after('payment_status');
            $table->string('purchased_broker_reference')->nullable()->after('simulated_broker_reference');
            $table->string('provider_broker_reference')->nullable()->after('purchased_broker_reference');
            $table->string('issued_policy_number')->nullable()->after('provider_broker_reference');
            $table->unique(['brand_id', 'simulated_broker_reference'], 'quotations_brand_handoff_reference_unique');
            $table->unique(['brand_id', 'purchased_broker_reference'], 'quotations_brand_purchase_reference_unique');
        });

        Schema::create('simulated_payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quote_version_id')->nullable()->constrained('quote_versions')->nullOnDelete();
            $table->foreignUlid('insurer_quote_selection_id')->nullable()->constrained('insurer_quote_selections')->nullOnDelete();
            $table->foreignUlid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3);
            $table->string('status');
            $table->string('transaction_reference')->unique();
            $table->string('idempotency_key')->unique();
            $table->boolean('simulated')->default(true);
            $table->json('snapshot')->nullable();
            $table->timestamps();

            $table->index(['quotation_id', 'status']);
        });

        Schema::create('task_notes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('task_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_notes');
        Schema::dropIfExists('simulated_payments');

        Schema::table('quotations', function (Blueprint $table) {
            $table->dropUnique('quotations_brand_handoff_reference_unique');
            $table->dropUnique('quotations_brand_purchase_reference_unique');
            $table->dropColumn([
                'simulated_broker_reference',
                'purchased_broker_reference',
                'provider_broker_reference',
                'issued_policy_number',
            ]);
        });
    }
};

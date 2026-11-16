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
        Schema::create('ingestion_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider');
            $table->string('event_type');
            $table->string('external_event_id');
            $table->string('status')->index();
            $table->string('reconciliation_status')->nullable()->index();
            $table->string('source_website')->nullable();
            $table->string('sales_channel')->nullable();
            $table->json('payload');
            $table->string('error_message')->nullable();
            $table->string('brooms_status')->nullable();
            $table->foreignUlid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('quotation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('policy_id')->nullable()->constrained('policies')->nullOnDelete();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'external_event_id'], 'ingestion_event_identity');
            $table->index(['provider', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ingestion_events');
    }
};

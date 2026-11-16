<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->string('workflow_state')->nullable()->after('status');
        });

        Schema::create('insurer_quote_selections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quote_version_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('insurer_quote_option_id')->nullable()->constrained()->nullOnDelete();
            $table->string('insurer_name');
            $table->decimal('annual_premium', 14, 2);
            $table->decimal('excess', 14, 2)->nullable();
            $table->json('snapshot');
            $table->foreignUlid('selected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('selected_at');
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->index(['quotation_id', 'superseded_at']);
        });

        Schema::create('quote_handoffs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quote_version_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('insurer_quote_selection_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind');
            $table->string('mode');
            $table->string('status');
            $table->string('quote_reference')->nullable();
            $table->string('insurer_sequence')->nullable();
            $table->json('snapshot');
            $table->foreignUlid('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->index(['quotation_id', 'superseded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_handoffs');
        Schema::dropIfExists('insurer_quote_selections');
        Schema::table('quotations', function (Blueprint $table) {
            $table->dropColumn('workflow_state');
        });
    }
};

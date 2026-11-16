<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_market_quotes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quote_version_id')->nullable()->constrained('quote_versions')->nullOnDelete();
            $table->foreignUlid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('slot');
            $table->string('insurer_name');
            $table->decimal('annual_premium', 12, 2);
            $table->decimal('compulsory_excess', 12, 2)->nullable();
            $table->decimal('voluntary_excess', 12, 2)->nullable();
            $table->decimal('total_excess', 12, 2)->nullable();
            $table->string('cover_type')->nullable();
            $table->string('quote_reference')->nullable();
            $table->date('quoted_on')->nullable();
            $table->date('valid_until')->nullable();
            $table->text('exclusions')->nullable();
            $table->text('notes')->nullable();
            $table->string('source')->default('compare_the_market');
            $table->foreignUlid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['quotation_id', 'slot'], 'external_market_quote_slot');
            $table->index(['brand_id', 'quoted_on'], 'external_market_quote_brand_date');
        });

        Schema::create('underwriter_documents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('underwriter_submission_id')->constrained('underwriter_submissions', 'id', 'uw_doc_sub_fk')->cascadeOnDelete();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('original_name');
            $table->string('disk')->default('local');
            $table->string('path');
            $table->string('mime')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->timestamps();
        });

        Schema::table('underwriter_responses', function (Blueprint $table) {
            $table->decimal('total_excess', 12, 2)->nullable()->after('voluntary_excess');
            $table->decimal('premium_before_ipt', 12, 2)->nullable()->after('premium');
        });
    }

    public function down(): void
    {
        Schema::table('underwriter_responses', function (Blueprint $table) {
            $table->dropColumn(['total_excess', 'premium_before_ipt']);
        });

        Schema::dropIfExists('underwriter_documents');
        Schema::dropIfExists('external_market_quotes');
    }
};

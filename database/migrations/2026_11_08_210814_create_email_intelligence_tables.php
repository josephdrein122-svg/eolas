<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imported_emails', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->string('external_message_id');
            $table->string('thread_id')->nullable()->index();
            $table->string('direction');
            $table->string('sender_name')->nullable();
            $table->string('sender_email');
            $table->json('recipients');
            $table->string('subject');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->text('body');
            $table->json('attachments');
            $table->string('import_source');
            $table->string('import_status')->default('imported')->index();
            $table->foreignUlid('quotation_id')->nullable()->constrained('quotations')->nullOnDelete();
            $table->foreignUlid('suggested_quotation_id')->nullable()->constrained('quotations')->nullOnDelete();
            $table->foreignUlid('underwriter_organisation_id')->nullable()->constrained('underwriter_organisations')->nullOnDelete();
            $table->boolean('contains_instruction')->default(false);
            $table->foreignUlid('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('retain_until')->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'import_source', 'external_message_id'], 'imported_email_identity');
            $table->index(['brand_id', 'import_status'], 'imported_email_status');
        });

        Schema::create('imported_email_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('imported_email_id')->constrained()->cascadeOnDelete();
            $table->string('event');
            $table->text('description');
            $table->foreignUlid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('email_classifications', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('imported_email_id')->constrained()->cascadeOnDelete();
            $table->string('category');
            $table->string('validation_status')->default('suggested');
            $table->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['imported_email_id', 'category'], 'email_class_identity');
        });

        Schema::create('email_extractions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('imported_email_id')->constrained()->cascadeOnDelete();
            $table->string('field');
            $table->text('value')->nullable();
            $table->text('source_excerpt')->nullable();
            $table->string('attachment_name')->nullable();
            $table->string('validation_status')->default('suggested');
            $table->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['imported_email_id', 'field'], 'email_extract_identity');
        });

        Schema::create('historical_market_quotes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->string('thread_id')->nullable();
            $table->string('evidence_key');
            $table->foreignUlid('quotation_id')->nullable()->constrained('quotations')->nullOnDelete();
            $table->string('product_code')->nullable();
            $table->json('risk');
            $table->string('placement_outcome')->default('unknown');
            $table->timestamps();

            $table->unique(['brand_id', 'evidence_key'], 'hm_quote_evidence');
        });

        Schema::create('historical_market_responses', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->ulid('historical_market_quote_id');
            $table->foreign('historical_market_quote_id', 'hm_resp_quote_fk')->references('id')->on('historical_market_quotes')->cascadeOnDelete();
            $table->ulid('imported_email_id');
            $table->foreign('imported_email_id', 'hm_resp_email_fk')->references('id')->on('imported_emails')->cascadeOnDelete();
            $table->ulid('underwriter_organisation_id')->nullable();
            $table->foreign('underwriter_organisation_id', 'hm_resp_org_fk')->references('id')->on('underwriter_organisations')->nullOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('outcome');
            $table->string('insurer_name')->nullable();
            $table->string('underwriter_name')->nullable();
            $table->decimal('premium', 12, 2)->nullable();
            $table->decimal('ipt', 12, 2)->nullable();
            $table->decimal('insurer_fee', 12, 2)->nullable();
            $table->decimal('broker_fee', 12, 2)->nullable();
            $table->decimal('compulsory_excess', 12, 2)->nullable();
            $table->decimal('voluntary_excess', 12, 2)->nullable();
            $table->string('cover_type')->nullable();
            $table->text('conditions')->nullable();
            $table->text('exclusions')->nullable();
            $table->string('underwriter_reference')->nullable();
            $table->date('quoted_on')->nullable();
            $table->date('valid_until')->nullable();
            $table->timestamps();

            $table->unique(['historical_market_quote_id', 'sequence'], 'hm_resp_sequence');
            $table->unique('imported_email_id', 'hm_resp_email_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('historical_market_responses');
        Schema::dropIfExists('historical_market_quotes');
        Schema::dropIfExists('email_extractions');
        Schema::dropIfExists('email_classifications');
        Schema::dropIfExists('imported_email_events');
        Schema::dropIfExists('imported_emails');
    }
};

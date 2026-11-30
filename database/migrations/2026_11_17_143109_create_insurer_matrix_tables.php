<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insurer_matrix_entries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('insurer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product_code');
            $table->string('name');
            $table->string('insurer_label')->nullable();
            $table->string('scheme_label')->nullable();
            $table->string('setup_instruction')->nullable();
            $table->text('contact_numbers')->nullable();
            $table->text('contact_emails')->nullable();
            $table->boolean('contacts_restricted')->default(false);
            $table->text('override_notes')->nullable();
            $table->string('processing')->nullable();
            $table->string('commission')->nullable();
            $table->text('benefits')->nullable();
            $table->json('details')->nullable();
            $table->json('review_notes')->nullable();
            $table->string('source_sheet')->nullable();
            $table->string('source_column')->nullable();
            $table->string('source_key')->nullable()->unique();
            $table->string('review_status')->default('pending_review');
            $table->string('status')->default('inactive');
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['brand_id', 'product_code', 'status'], 'insurer_matrix_brand_product_status');
        });

        Schema::create('insurer_appetite_rules', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('insurer_matrix_entry_id')->constrained('insurer_matrix_entries', 'id', 'appetite_rules_entry_fk')->cascadeOnDelete();
            $table->string('product_code');
            $table->string('category');
            $table->string('operator');
            $table->string('value');
            $table->string('outcome');
            $table->text('explanation');
            $table->text('source_text')->nullable();
            $table->json('applies_when')->nullable();
            $table->date('effective_on')->nullable();
            $table->string('source_key')->nullable()->unique();
            $table->string('review_status')->default('pending_review');
            $table->string('status')->default('inactive');
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['insurer_matrix_entry_id', 'status'], 'appetite_rules_entry_status');
        });

        Schema::create('insurer_matrix_notes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->text('body');
            $table->boolean('sensitive')->default(false);
            $table->string('review_status')->default('pending_review');
            $table->string('source_key')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('lead_source_guides', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->string('source');
            $table->string('ogi_code');
            $table->text('agent_note')->nullable();
            $table->text('guidance');
            $table->string('review_status')->default('pending_review');
            $table->string('source_key')->nullable()->unique();
            $table->timestamps();

            $table->index(['brand_id', 'ogi_code'], 'lead_source_guides_brand_code');
        });

        Schema::create('insurer_matrix_audits', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('insurer_matrix_entry_id')->nullable()->constrained('insurer_matrix_entries', 'id', 'matrix_audits_entry_fk')->nullOnDelete();
            $table->foreignUlid('insurer_appetite_rule_id')->nullable()->constrained('insurer_appetite_rules', 'id', 'matrix_audits_rule_fk')->nullOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action');
            $table->string('summary');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();

            $table->index(['insurer_matrix_entry_id', 'created_at'], 'matrix_audits_entry_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insurer_matrix_audits');
        Schema::dropIfExists('lead_source_guides');
        Schema::dropIfExists('insurer_matrix_notes');
        Schema::dropIfExists('insurer_appetite_rules');
        Schema::dropIfExists('insurer_matrix_entries');
    }
};

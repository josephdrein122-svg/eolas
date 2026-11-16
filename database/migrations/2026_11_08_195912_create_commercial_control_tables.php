<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insurer_availabilities', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('product_id')->constrained();
            $table->foreignUlid('insurer_id')->constrained();
            $table->foreignUlid('scheme_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('new_business_enabled');
            $table->boolean('servicing_retained')->default(true);
            $table->string('reason');
            $table->date('effective_from');
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['brand_id', 'product_id', 'insurer_id']);
        });

        Schema::create('insurer_agreements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('product_id')->constrained();
            $table->foreignUlid('insurer_id')->constrained();
            $table->foreignUlid('scheme_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('authority_source');
            $table->string('insurer_contact')->nullable();
            $table->string('reference')->nullable();
            $table->string('channel')->nullable();
            $table->string('transaction_type')->nullable();
            $table->text('rate_summary')->nullable();
            $table->string('execution_state')->default('recorded_not_executable');
            $table->boolean('applies_to_premium')->default(false);
            $table->string('status')->default('draft');
            $table->date('effective_from')->nullable();
            $table->date('effective_until')->nullable();
            $table->date('review_date')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignUlid('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['brand_id', 'product_id', 'status']);
        });

        Schema::create('insurer_instructions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('product_id')->constrained();
            $table->foreignUlid('insurer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('scheme_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('supersedes_id')->nullable()->constrained('insurer_instructions')->nullOnDelete();
            $table->string('category');
            $table->string('title');
            $table->text('body');
            $table->boolean('pinned')->default(false);
            $table->boolean('requires_acknowledgement')->default(false);
            $table->string('status')->default('active');
            $table->date('effective_from')->nullable();
            $table->date('effective_until')->nullable();
            $table->date('review_date')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['brand_id', 'product_id', 'status']);
        });

        Schema::create('insurer_instruction_acknowledgements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('insurer_instruction_id')->constrained('insurer_instructions', indexName: 'instruction_ack_instruction_fk')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained(indexName: 'instruction_ack_user_fk')->cascadeOnDelete();
            $table->timestamp('acknowledged_at');
            $table->timestamps();

            $table->unique(['insurer_instruction_id', 'user_id'], 'instruction_ack_user_unique');
        });

        Schema::create('configuration_audits', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('subject_type');
            $table->ulid('subject_id');
            $table->string('action');
            $table->string('reason')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();

            $table->index(['product_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('configuration_audits');
        Schema::dropIfExists('insurer_instruction_acknowledgements');
        Schema::dropIfExists('insurer_instructions');
        Schema::dropIfExists('insurer_agreements');
        Schema::dropIfExists('insurer_availabilities');
    }
};

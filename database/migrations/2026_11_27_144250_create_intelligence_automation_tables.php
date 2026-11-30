<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotation_lost_reasons', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reason', 40);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique('quotation_id');
        });

        Schema::create('quote_recoveries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('lost_reason_id')->nullable()->constrained('quotation_lost_reasons')->nullOnDelete();
            $table->foreignUlid('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 40);
            $table->string('status', 40);
            $table->decimal('estimated_revenue', 14, 2)->nullable();
            $table->string('estimate_basis')->nullable();
            $table->text('next_action')->nullable();
            $table->timestamp('last_contact_at')->nullable();
            $table->boolean('requote_required')->default(false);
            $table->string('requote_reason')->nullable();
            $table->text('contact_note')->nullable();
            $table->timestamps();

            $table->unique('quotation_id');
            $table->index(['brand_id', 'status']);
        });

        Schema::create('revenue_insight_states', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->string('fingerprint', 64);
            $table->string('kind', 40);
            $table->string('status', 20);
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'fingerprint']);
        });

        Schema::create('automations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status', 20);
            $table->string('trigger_key', 40);
            $table->json('trigger_config');
            $table->json('conditions');
            $table->json('actions');
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->boolean('starter')->default(false);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->timestamps();

            $table->index(['brand_id', 'status', 'trigger_key']);
        });

        Schema::create('automation_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('automation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('brand_id')->constrained();
            $table->string('subject_type');
            $table->string('subject_id', 26);
            $table->string('trigger_key', 40);
            $table->string('mode', 20);
            $table->string('status', 20);
            $table->boolean('trigger_matched');
            $table->json('condition_results');
            $table->json('action_results');
            $table->text('error')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->unique(['automation_id', 'subject_type', 'subject_id', 'trigger_key'], 'automation_runs_once');
            $table->index(['brand_id', 'occurred_at']);
        });

        Schema::create('cover_statements', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('provider_scheme_document_id')->constrained()->cascadeOnDelete();
            $table->string('feature', 40);
            $table->string('verdict', 20);
            $table->text('statement');
            $table->string('source_label');
            $table->string('review_status', 20);
            $table->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['provider_scheme_document_id', 'review_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cover_statements');
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automations');
        Schema::dropIfExists('revenue_insight_states');
        Schema::dropIfExists('quote_recoveries');
        Schema::dropIfExists('quotation_lost_reasons');
    }
};

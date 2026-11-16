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
        Schema::create('reference_sequences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->unsignedInteger('current')->default(0);
            $table->timestamps();

            $table->unique(['brand_id', 'type']);
        });

        Schema::create('activities', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('subject_type')->nullable();
            $table->ulid('subject_id')->nullable();
            $table->string('event');
            $table->string('description');
            $table->json('properties')->nullable();
            $table->foreignUlid('causer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['brand_id', 'customer_id', 'occurred_at']);
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('tasks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('policy_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('quotation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('priority')->default('normal')->index();
            $table->string('status')->default('open')->index();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['brand_id', 'assigned_user_id', 'status']);
            $table->index(['brand_id', 'due_at']);
        });

        Schema::create('external_references', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->string('referenceable_type');
            $table->ulid('referenceable_id');
            $table->string('system');
            $table->string('external_type');
            $table->string('external_id');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['system', 'external_type', 'external_id'], 'external_reference_unique');
            $table->index(['referenceable_type', 'referenceable_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('external_references');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('activities');
        Schema::dropIfExists('reference_sequences');
    }
};

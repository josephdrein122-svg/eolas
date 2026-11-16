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
        Schema::create('integration_connections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider');
            $table->string('environment');
            $table->boolean('enabled')->default(false);
            $table->string('status')->default('disabled');
            $table->json('settings')->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'provider', 'environment']);
        });

        Schema::create('integration_audit_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('integration_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider');
            $table->string('operation');
            $table->string('status');
            $table->json('request_meta')->nullable();
            $table->json('response_meta')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error_message')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
        });

        Schema::create('ai_conversations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->string('status')->default('open');
            $table->timestamps();
        });

        Schema::create('ai_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ai_conversation_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->text('content');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_proposed_actions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ai_conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('ai_message_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action_type');
            $table->json('payload');
            $table->string('status');
            $table->string('decision_note')->nullable();
            $table->foreignUlid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_audit_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('ai_conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event');
            $table->string('outcome');
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_audit_events');
        Schema::dropIfExists('ai_proposed_actions');
        Schema::dropIfExists('ai_messages');
        Schema::dropIfExists('ai_conversations');
        Schema::dropIfExists('integration_audit_events');
        Schema::dropIfExists('integration_connections');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('microsoft_mailbox_connections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->string('mailbox');
            $table->string('tenant_id');
            $table->string('microsoft_user_id')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('access_token_expires_at')->nullable();
            $table->longText('delta_link')->nullable();
            $table->string('status')->default('disconnected');
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('last_attempted_at')->nullable();
            $table->text('last_error')->nullable();
            $table->foreignUlid('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('disconnected_at')->nullable();
            $table->timestamps();

            $table->unique('brand_id');
        });

        Schema::create('microsoft_oauth_states', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('state', 80)->unique();
            $table->text('code_verifier');
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mailbox_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('microsoft_mailbox_connection_id')->constrained()->cascadeOnDelete();
            $table->string('graph_message_id');
            $table->string('internet_message_id')->nullable();
            $table->string('graph_conversation_id')->nullable();
            $table->text('in_reply_to')->nullable();
            $table->text('references_header')->nullable();
            $table->string('from_name')->nullable();
            $table->string('from_address')->nullable();
            $table->json('to_addresses')->nullable();
            $table->json('cc_addresses')->nullable();
            $table->string('subject')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->longText('body_text')->nullable();
            $table->longText('body_html')->nullable();
            $table->boolean('has_attachments')->default(false);
            $table->string('match_status')->default('unmatched');
            $table->string('match_basis')->nullable();
            $table->text('review_note')->nullable();
            $table->foreignUlid('suggested_quotation_id')->nullable()->constrained('quotations')->nullOnDelete();
            $table->foreignUlid('suggested_insurer_matrix_entry_id')->nullable()->constrained('insurer_matrix_entries')->nullOnDelete();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['microsoft_mailbox_connection_id', 'graph_message_id'], 'mailbox_graph_message');
            $table->unique(['microsoft_mailbox_connection_id', 'internet_message_id'], 'mailbox_internet_message');
            $table->index(['brand_id', 'match_status'], 'mailbox_message_match');
        });

        Schema::create('mailbox_attachments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('mailbox_message_id')->constrained()->cascadeOnDelete();
            $table->string('graph_attachment_id');
            $table->string('name')->nullable();
            $table->string('content_type')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->boolean('is_inline')->default(false);
            $table->timestamps();

            $table->unique(['mailbox_message_id', 'graph_attachment_id'], 'mailbox_attachment_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mailbox_attachments');
        Schema::dropIfExists('mailbox_messages');
        Schema::dropIfExists('microsoft_oauth_states');
        Schema::dropIfExists('microsoft_mailbox_connections');
    }
};

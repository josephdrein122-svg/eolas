<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignUlid('quotation_id')->nullable()->after('customer_id')->constrained()->nullOnDelete();
            $table->foreignUlid('insurer_matrix_entry_id')->nullable()->after('quotation_id')->constrained('insurer_matrix_entries')->nullOnDelete();
        });

        Schema::table('email_messages', function (Blueprint $table) {
            $table->foreignUlid('insurer_shortlist_item_id')->nullable()->after('conversation_id')->constrained()->nullOnDelete();
            $table->foreignUlid('insurer_matrix_entry_id')->nullable()->after('insurer_shortlist_item_id')->constrained('insurer_matrix_entries')->nullOnDelete();
            $table->foreignUlid('initiated_by')->nullable()->after('insurer_matrix_entry_id')->constrained('users')->nullOnDelete();
            $table->string('method')->nullable()->after('status');
            $table->string('provider_message_id')->nullable()->after('method');
            $table->text('error')->nullable()->after('provider_message_id');
            $table->json('document_ids')->nullable()->after('error');
            $table->json('document_snapshot')->nullable()->after('document_ids');
            $table->string('content_hash', 64)->nullable()->after('document_snapshot');
            $table->timestamp('handed_off_at')->nullable()->after('sent_at');
            $table->timestamp('failed_at')->nullable()->after('handed_off_at');
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->foreignUlid('insurer_matrix_entry_id')->nullable()->after('quotation_id')->constrained('insurer_matrix_entries')->nullOnDelete();
            $table->foreignUlid('insurer_scheme_document_id')->nullable()->after('insurer_matrix_entry_id')->constrained('insurer_scheme_documents')->nullOnDelete();
            $table->string('source_version')->nullable()->after('insurer_scheme_document_id');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropForeign(['insurer_matrix_entry_id']);
            $table->dropForeign(['insurer_scheme_document_id']);
            $table->dropColumn(['insurer_matrix_entry_id', 'insurer_scheme_document_id', 'source_version']);
        });

        Schema::table('email_messages', function (Blueprint $table) {
            $table->dropForeign(['insurer_shortlist_item_id']);
            $table->dropForeign(['insurer_matrix_entry_id']);
            $table->dropForeign(['initiated_by']);
            $table->dropColumn([
                'insurer_shortlist_item_id',
                'insurer_matrix_entry_id',
                'initiated_by',
                'method',
                'provider_message_id',
                'error',
                'document_ids',
                'document_snapshot',
                'content_hash',
                'handed_off_at',
                'failed_at',
            ]);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropForeign(['quotation_id']);
            $table->dropForeign(['insurer_matrix_entry_id']);
            $table->dropColumn(['quotation_id', 'insurer_matrix_entry_id']);
        });
    }
};

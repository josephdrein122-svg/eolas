<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mailbox_messages', function (Blueprint $table) {
            $table->foreignUlid('quotation_id')->nullable()->after('suggested_insurer_matrix_entry_id')->constrained()->nullOnDelete();
            $table->foreignUlid('insurer_matrix_entry_id')->nullable()->after('quotation_id')->constrained()->nullOnDelete();
            $table->foreignUlid('underwriter_submission_id')->nullable()->after('insurer_matrix_entry_id')->constrained()->nullOnDelete();
            $table->foreignUlid('insurer_shortlist_item_id')->nullable()->after('underwriter_submission_id')->constrained()->nullOnDelete();
            $table->foreignUlid('email_message_id')->nullable()->after('insurer_shortlist_item_id')->constrained()->nullOnDelete();
            $table->foreignUlid('task_id')->nullable()->after('email_message_id')->constrained()->nullOnDelete();
            $table->foreignUlid('linked_by')->nullable()->after('task_id')->constrained('users')->nullOnDelete();
            $table->timestamp('linked_at')->nullable()->after('linked_by');
            $table->text('manual_reason')->nullable()->after('linked_at');
        });

        Schema::table('mailbox_attachments', function (Blueprint $table) {
            $table->foreignUlid('document_id')->nullable()->after('is_inline')->constrained()->nullOnDelete();
            $table->text('download_error')->nullable()->after('document_id');
            $table->timestamp('downloaded_at')->nullable()->after('download_error');
        });
    }

    public function down(): void
    {
        Schema::table('mailbox_attachments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('document_id');
            $table->dropColumn(['download_error', 'downloaded_at']);
        });

        Schema::table('mailbox_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('quotation_id');
            $table->dropConstrainedForeignId('insurer_matrix_entry_id');
            $table->dropConstrainedForeignId('underwriter_submission_id');
            $table->dropConstrainedForeignId('insurer_shortlist_item_id');
            $table->dropConstrainedForeignId('email_message_id');
            $table->dropConstrainedForeignId('task_id');
            $table->dropConstrainedForeignId('linked_by');
            $table->dropColumn(['linked_at', 'manual_reason']);
        });
    }
};

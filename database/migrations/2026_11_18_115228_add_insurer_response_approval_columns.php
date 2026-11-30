<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurer_response_extractions', function (Blueprint $table) {
            $table->json('original_options')->nullable()->after('options');
            $table->string('decision')->nullable()->after('firmness');
            $table->text('review_notes')->nullable()->after('warnings');
            $table->text('verification_evidence')->nullable()->after('review_notes');
            $table->text('decision_note')->nullable()->after('verification_evidence');
            $table->foreignUlid('decided_by')->nullable()->after('edited_at')->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable()->after('decided_by');
        });

        Schema::table('underwriter_responses', function (Blueprint $table) {
            $table->foreignUlid('mailbox_message_id')->nullable()->after('underwriter_submission_id')->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('option_key')->nullable()->after('mailbox_message_id');
            $table->string('verification')->nullable()->after('option_key');
            $table->boolean('ipt_included')->default(false)->after('ipt');
            $table->unique(['mailbox_message_id', 'option_key'], 'underwriter_response_mailbox_option_unique');
        });
    }

    public function down(): void
    {
        Schema::table('underwriter_responses', function (Blueprint $table) {
            $table->dropUnique('underwriter_response_mailbox_option_unique');
            $table->dropConstrainedForeignId('mailbox_message_id');
            $table->dropColumn(['option_key', 'verification', 'ipt_included']);
        });

        Schema::table('insurer_response_extractions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['original_options', 'decision', 'review_notes', 'verification_evidence', 'decision_note', 'decided_at']);
        });
    }
};

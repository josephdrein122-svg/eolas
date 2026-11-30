<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurer_shortlist_items', function (Blueprint $table) {
            $table->text('draft_cc')->nullable()->after('draft_to');
            $table->foreignUlid('draft_prepared_by')->nullable()->after('draft_status')->constrained('users')->nullOnDelete();
            $table->timestamp('draft_prepared_at')->nullable()->after('draft_prepared_by');
            $table->timestamp('draft_edited_at')->nullable()->after('draft_prepared_at');
            $table->string('draft_risk_hash', 64)->nullable()->after('draft_edited_at');
            $table->json('draft_document_ids')->nullable()->after('draft_risk_hash');
        });
    }

    public function down(): void
    {
        Schema::table('insurer_shortlist_items', function (Blueprint $table) {
            $table->dropForeign(['draft_prepared_by']);
            $table->dropColumn([
                'draft_cc',
                'draft_prepared_by',
                'draft_prepared_at',
                'draft_edited_at',
                'draft_risk_hash',
                'draft_document_ids',
            ]);
        });
    }
};

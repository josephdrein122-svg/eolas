<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('esign_access_tokens', function (Blueprint $table) {
            $table->string('verification_channel', 32)->default('local_test')->after('code_hash');
            $table->timestamp('code_expires_at')->nullable()->after('expires_at');
        });

        Schema::table('email_messages', function (Blueprint $table) {
            $table->foreignUlid('esign_pack_id')->nullable()->after('insurer_matrix_entry_id')->constrained('esign_packs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('email_messages', function (Blueprint $table) {
            $table->dropForeign(['esign_pack_id']);
            $table->dropColumn('esign_pack_id');
        });

        Schema::table('esign_access_tokens', function (Blueprint $table) {
            $table->dropColumn(['verification_channel', 'code_expires_at']);
        });
    }
};

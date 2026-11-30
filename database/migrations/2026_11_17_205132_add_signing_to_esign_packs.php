<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('esign_packs', function (Blueprint $table) {
            $table->timestamp('signed_at')->nullable();
            $table->string('signatory_name')->nullable();
            $table->string('correction_reason')->nullable();
            $table->foreignUlid('signature_document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->foreignUlid('signed_document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->json('evidence')->nullable();
        });

        Schema::create('esign_access_tokens', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('esign_pack_id')->constrained('esign_packs')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('code_hash', 64);
            $table->json('document_hashes');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('esign_pack_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esign_access_tokens');

        Schema::table('esign_packs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('signature_document_id');
            $table->dropConstrainedForeignId('signed_document_id');
            $table->dropColumn(['signed_at', 'signatory_name', 'correction_reason', 'evidence']);
        });
    }
};

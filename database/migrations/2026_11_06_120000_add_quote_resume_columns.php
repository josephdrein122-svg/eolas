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
        Schema::table('quotations', function (Blueprint $table) {
            $table->string('resume_token_hash', 64)->nullable()->unique();
            $table->timestamp('resume_expires_at')->nullable();
            $table->string('current_step', 40)->nullable();
        });

        Schema::table('quotations', function (Blueprint $table) {
            $table->dropForeign(['customer_id']);
        });

        Schema::table('quotations', function (Blueprint $table) {
            $table->ulid('customer_id')->nullable()->change();
        });

        Schema::table('quotations', function (Blueprint $table) {
            $table->foreign('customer_id')->references('id')->on('customers');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->dropForeign(['customer_id']);
        });

        Schema::table('quotations', function (Blueprint $table) {
            $table->ulid('customer_id')->nullable(false)->change();
        });

        Schema::table('quotations', function (Blueprint $table) {
            $table->foreign('customer_id')->references('id')->on('customers');
            $table->dropUnique(['resume_token_hash']);
            $table->dropColumn(['resume_token_hash', 'resume_expires_at', 'current_step']);
        });
    }
};

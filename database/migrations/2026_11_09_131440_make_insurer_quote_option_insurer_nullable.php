<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurer_quote_options', function (Blueprint $table) {
            $table->dropForeign(['insurer_id']);
        });

        Schema::table('insurer_quote_options', function (Blueprint $table) {
            $table->foreignUlid('insurer_id')->nullable()->change();
        });

        Schema::table('insurer_quote_options', function (Blueprint $table) {
            $table->foreign('insurer_id')->references('id')->on('insurers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('insurer_quote_options', function (Blueprint $table) {
            $table->dropForeign(['insurer_id']);
        });

        Schema::table('insurer_quote_options', function (Blueprint $table) {
            $table->foreignUlid('insurer_id')->nullable(false)->change();
        });

        Schema::table('insurer_quote_options', function (Blueprint $table) {
            $table->foreign('insurer_id')->references('id')->on('insurers');
        });
    }
};

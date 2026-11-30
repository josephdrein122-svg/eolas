<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('external_market_quotes', function (Blueprint $table) {
            $table->string('custom_insurer_name')->nullable()->after('insurer_name');
        });
    }

    public function down(): void
    {
        Schema::table('external_market_quotes', function (Blueprint $table) {
            $table->dropColumn('custom_insurer_name');
        });
    }
};

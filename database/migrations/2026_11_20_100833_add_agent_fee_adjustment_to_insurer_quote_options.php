<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurer_quote_options', function (Blueprint $table) {
            $table->decimal('agent_fee_adjustment', 10, 2)->nullable()->after('broker_fee');
        });
    }

    public function down(): void
    {
        Schema::table('insurer_quote_options', function (Blueprint $table) {
            $table->dropColumn('agent_fee_adjustment');
        });
    }
};

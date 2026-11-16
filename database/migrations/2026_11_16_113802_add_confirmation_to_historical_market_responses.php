<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('historical_market_responses', function (Blueprint $table) {
            $table->string('confirmation')->default('provisional')->after('include_in_intelligence');
            $table->json('source_evidence')->nullable()->after('confirmation');
        });

        DB::table('historical_market_responses')
            ->whereIn('imported_email_id', function ($query): void {
                $query->select('id')->from('imported_emails')->where('import_status', 'verified');
            })
            ->update(['confirmation' => 'verified']);
    }

    public function down(): void
    {
        Schema::table('historical_market_responses', function (Blueprint $table) {
            $table->dropColumn(['confirmation', 'source_evidence']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurer_quote_options', function (Blueprint $table) {
            $table->string('outcome')->nullable()->index();
            $table->string('provider')->nullable();
            $table->string('result_source')->nullable();
            $table->string('reason_code')->nullable();
            $table->text('reason_text')->nullable();
            $table->string('cover_type')->nullable();
            $table->decimal('compulsory_excess', 14, 2)->nullable();
            $table->decimal('voluntary_excess', 14, 2)->nullable();
            $table->decimal('broker_fee', 14, 2)->nullable();
            $table->json('conditions')->nullable();
            $table->json('endorsements')->nullable();
            $table->json('exclusions')->nullable();
            $table->json('referral')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('insurer_quote_options', function (Blueprint $table) {
            $table->dropIndex(['outcome']);
            $table->dropColumn([
                'outcome', 'provider', 'result_source', 'reason_code', 'reason_text', 'cover_type',
                'compulsory_excess', 'voluntary_excess', 'broker_fee', 'conditions', 'endorsements',
                'exclusions', 'referral',
            ]);
        });
    }
};

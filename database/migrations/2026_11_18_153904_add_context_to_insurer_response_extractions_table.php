<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurer_response_extractions', function (Blueprint $table) {
            $table->string('basis')->nullable()->after('firmness');
            $table->boolean('historical')->default(false)->after('basis');
            $table->text('explanation')->nullable()->after('warnings');
            $table->text('figure_source')->nullable()->after('explanation');
            $table->text('acceptance_source')->nullable()->after('figure_source');
        });
    }

    public function down(): void
    {
        Schema::table('insurer_response_extractions', function (Blueprint $table) {
            $table->dropColumn(['basis', 'historical', 'explanation', 'figure_source', 'acceptance_source']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_gi_comprehensive_previews', function (Blueprint $table) {
            $table->string('mapping_revision')->nullable()->after('submitted');
        });
    }

    public function down(): void
    {
        Schema::table('open_gi_comprehensive_previews', function (Blueprint $table) {
            $table->dropColumn('mapping_revision');
        });
    }
};

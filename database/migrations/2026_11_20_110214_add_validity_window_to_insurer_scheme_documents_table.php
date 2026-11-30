<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurer_scheme_documents', function (Blueprint $table) {
            $table->date('effective_until')->nullable()->after('effective_on');
            $table->text('excerpt')->nullable()->after('effective_until');
        });
    }

    public function down(): void
    {
        Schema::table('insurer_scheme_documents', function (Blueprint $table) {
            $table->dropColumn(['effective_until', 'excerpt']);
        });
    }
};

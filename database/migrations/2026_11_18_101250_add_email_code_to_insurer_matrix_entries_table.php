<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurer_matrix_entries', function (Blueprint $table) {
            $table->string('email_code', 3)->nullable()->after('scheme_label');
            $table->unique(['brand_id', 'email_code'], 'insurer_matrix_brand_email_code');
        });
    }

    public function down(): void
    {
        Schema::table('insurer_matrix_entries', function (Blueprint $table) {
            $table->dropUnique('insurer_matrix_brand_email_code');
            $table->dropColumn('email_code');
        });
    }
};

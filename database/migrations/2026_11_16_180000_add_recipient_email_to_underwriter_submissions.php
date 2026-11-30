<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('underwriter_submissions', function (Blueprint $table) {
            $table->string('recipient_email')->nullable()->after('underwriter_contact_id');
        });
    }

    public function down(): void
    {
        Schema::table('underwriter_submissions', function (Blueprint $table) {
            $table->dropColumn('recipient_email');
        });
    }
};

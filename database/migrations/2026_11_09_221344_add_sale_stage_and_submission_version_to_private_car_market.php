<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('private_car_sale_selections', function (Blueprint $table) {
            $table->string('stage', 40)->default('selected')->after('source');
        });

        Schema::table('underwriter_submissions', function (Blueprint $table) {
            $table->foreignUlid('quote_version_id')->nullable()->after('quotation_id')->constrained('quote_versions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('underwriter_submissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('quote_version_id');
        });

        Schema::table('private_car_sale_selections', function (Blueprint $table) {
            $table->dropColumn('stage');
        });
    }
};

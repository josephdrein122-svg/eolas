<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policies', function (Blueprint $table) {
            $table->boolean('simulated')->default(false)->after('status');
            $table->foreignUlid('simulated_payment_id')->nullable()->unique()->after('simulated')->constrained('simulated_payments')->nullOnDelete();
            $table->foreignUlid('insurer_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('policies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('simulated_payment_id');
            $table->dropColumn('simulated');
            $table->foreignUlid('insurer_id')->nullable(false)->change();
        });
    }
};

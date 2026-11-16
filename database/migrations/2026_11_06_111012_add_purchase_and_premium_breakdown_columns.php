<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->string('purchase_status')->nullable()->after('source');
            $table->string('payment_status')->nullable()->after('purchase_status');
            $table->string('sales_channel')->nullable()->after('payment_status');
            $table->string('source_website')->nullable()->after('sales_channel');
            $table->index(['brand_id', 'payment_status']);
        });

        Schema::table('quote_versions', function (Blueprint $table) {
            $table->decimal('net_premium', 14, 2)->nullable()->after('gross_premium');
            $table->decimal('commission', 14, 2)->nullable()->after('ipt');
            $table->decimal('broker_fee', 14, 2)->nullable()->after('fees');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->dropIndex(['brand_id', 'payment_status']);
            $table->dropColumn(['purchase_status', 'payment_status', 'sales_channel', 'source_website']);
        });

        Schema::table('quote_versions', function (Blueprint $table) {
            $table->dropColumn(['net_premium', 'commission', 'broker_fee']);
        });
    }
};

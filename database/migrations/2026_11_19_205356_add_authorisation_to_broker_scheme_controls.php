<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broker_scheme_controls', function (Blueprint $table) {
            $table->string('adjustment_status', 16)->default('draft')->after('adjustment_value');
            $table->string('funding_source', 32)->nullable()->after('adjustment_status');
            $table->decimal('permitted_limit', 10, 2)->nullable()->after('funding_source');
            $table->foreignUlid('approved_by')->nullable()->after('updated_by')->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
        });
    }

    public function down(): void
    {
        Schema::table('broker_scheme_controls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['adjustment_status', 'funding_source', 'permitted_limit', 'approved_at']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('motor_quote_authorisations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quote_version_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('authorised_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('mode');
            $table->string('status');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('motor_quote_authorisations');
    }
};

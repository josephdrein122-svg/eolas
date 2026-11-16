<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('motor_quote_attempts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quote_version_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('attempt_number');
            $table->string('status');
            $table->string('http_status')->nullable();
            $table->string('result')->nullable();
            $table->timestamps();

            $table->unique(['quote_version_id', 'attempt_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('motor_quote_attempts');
    }
};

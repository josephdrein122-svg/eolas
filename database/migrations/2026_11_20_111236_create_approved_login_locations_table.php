<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approved_login_locations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('location_name');
            $table->string('public_ip', 45);
            $table->string('status')->default('active');
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('public_ip');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approved_login_locations');
    }
};

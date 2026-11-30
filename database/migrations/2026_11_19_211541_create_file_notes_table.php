<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_notes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('notable_type');
            $table->ulid('notable_id');
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->index(['notable_type', 'notable_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_notes');
    }
};

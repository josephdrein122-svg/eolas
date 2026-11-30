<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_scheme_documents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('provider_scheme_id')->constrained()->cascadeOnDelete();
            $table->string('category');
            $table->string('name');
            $table->date('effective_on')->nullable();
            $table->date('effective_until')->nullable();
            $table->text('excerpt')->nullable();
            $table->string('status')->default('active');
            $table->foreignUlid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('original_name');
            $table->string('disk')->default('local');
            $table->string('path');
            $table->string('mime')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->timestamps();

            $table->index(['provider_scheme_id', 'status', 'category'], 'provider_scheme_documents_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_scheme_documents');
    }
};

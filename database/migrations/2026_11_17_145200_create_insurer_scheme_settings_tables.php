<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insurer_quote_recipients', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('insurer_matrix_entry_id')->constrained('insurer_matrix_entries', 'id', 'quote_recipients_entry_fk')->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->string('email');
            $table->string('status')->default('active');
            $table->timestamps();

            $table->index(['insurer_matrix_entry_id', 'status'], 'quote_recipients_entry_status');
        });

        Schema::create('insurer_scheme_documents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('insurer_matrix_entry_id')->constrained('insurer_matrix_entries', 'id', 'scheme_documents_entry_fk')->cascadeOnDelete();
            $table->string('product_code')->nullable();
            $table->string('category');
            $table->string('name');
            $table->string('version')->nullable();
            $table->date('effective_on')->nullable();
            $table->string('status')->default('active');
            $table->foreignUlid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('original_name');
            $table->string('disk')->default('local');
            $table->string('path');
            $table->string('mime')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->timestamps();

            $table->index(['insurer_matrix_entry_id', 'status', 'category'], 'scheme_documents_entry_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insurer_scheme_documents');
        Schema::dropIfExists('insurer_quote_recipients');
    }
};

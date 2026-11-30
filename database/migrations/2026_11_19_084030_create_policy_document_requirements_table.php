<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policy_document_requirements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('policy_id')->constrained('policies')->cascadeOnDelete();
            $table->foreignUlid('quotation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('task_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('document_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind');
            $table->string('driver_key');
            $table->string('driver_name');
            $table->string('label');
            $table->date('due_on');
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->unique(['policy_id', 'kind', 'driver_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_document_requirements');
    }
};

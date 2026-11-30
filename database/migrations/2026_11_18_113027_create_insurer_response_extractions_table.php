<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insurer_response_extractions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('mailbox_message_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignUlid('quotation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('underwriter_submission_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status')->default('pending_review');
            $table->boolean('unverified_sender')->default(false);
            $table->string('response_type')->nullable();
            $table->string('firmness')->nullable();
            $table->json('options');
            $table->json('warnings');
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->foreignUlid('extracted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insurer_response_extractions');
    }
};

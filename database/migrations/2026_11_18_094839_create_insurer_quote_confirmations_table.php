<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insurer_quote_confirmations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignUlid('insurer_matrix_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('insurer_quote_option_id')->nullable()->constrained()->nullOnDelete();
            $table->string('insurer_name');
            $table->string('insurer_reference')->nullable();
            $table->decimal('insurer_premium', 12, 2);
            $table->decimal('ipt', 12, 2)->default(0);
            $table->decimal('insurer_fees', 12, 2)->default(0);
            $table->decimal('customer_premium', 12, 2);
            $table->date('cover_start_date');
            $table->decimal('excess', 12, 2)->nullable();
            $table->text('terms');
            $table->foreignUlid('document_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insurer_quote_confirmations');
    }
};

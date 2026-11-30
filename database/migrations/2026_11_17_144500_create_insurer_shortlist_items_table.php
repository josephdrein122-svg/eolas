<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insurer_shortlist_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('insurer_matrix_entry_id')->constrained('insurer_matrix_entries', 'id', 'shortlist_entry_fk')->cascadeOnDelete();
            $table->string('placement')->default('send_list');
            $table->string('removal_reason')->nullable();
            $table->text('draft_to')->nullable();
            $table->string('draft_subject')->nullable();
            $table->text('draft_body')->nullable();
            $table->string('draft_status')->nullable();
            $table->timestamps();

            $table->unique(['quotation_id', 'insurer_matrix_entry_id'], 'shortlist_quotation_entry_unique');
            $table->index(['quotation_id', 'placement'], 'shortlist_quotation_placement');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insurer_shortlist_items');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('open_gi_comprehensive_previews', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quote_version_id')->nullable()->constrained('quote_versions')->nullOnDelete();
            $table->foreignUlid('insurer_quote_selection_id')->nullable();
            $table->foreign('insurer_quote_selection_id', 'ogi_comp_preview_selection_fk')->references('id')->on('insurer_quote_selections')->nullOnDelete();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('insurer_name')->nullable();
            $table->timestamp('selection_selected_at')->nullable();
            $table->longText('xml');
            $table->json('submitted');
            $table->timestamps();

            $table->index(['quotation_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_gi_comprehensive_previews');
    }
};

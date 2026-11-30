<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('open_gi_field_checks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('open_gi_transfer_id')->constrained()->cascadeOnDelete();
            $table->string('frame');
            $table->string('field');
            $table->text('submitted_value');
            $table->string('enumeration')->nullable();
            $table->string('api_state');
            $table->timestamp('verified_at')->nullable();
            $table->foreignUlid('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['open_gi_transfer_id', 'frame', 'field']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_gi_field_checks');
    }
};

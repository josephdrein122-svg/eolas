<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('open_gi_transfers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('quote_version_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind');
            $table->string('state');
            $table->string('broker_reference')->nullable();
            $table->longText('request_xml');
            $table->longText('response_xml')->nullable();
            $table->text('message')->nullable();
            $table->foreignUlid('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['quotation_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_gi_transfers');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('open_gi_prospect_tests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('submission_token')->unique();
            $table->string('state');
            $table->string('customer_name');
            $table->string('result')->nullable();
            $table->string('broker_reference')->nullable();
            $table->string('policy_reference')->nullable();
            $table->text('message')->nullable();
            $table->longText('request_xml');
            $table->longText('response_xml')->nullable();
            $table->json('errors')->nullable();
            $table->foreignUlid('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_gi_prospect_tests');
    }
};

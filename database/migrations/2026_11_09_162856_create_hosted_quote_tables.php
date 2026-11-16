<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosted_quote_configurations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('ogi_product', 32);
            $table->string('eolas_product_code', 40)->nullable();
            $table->string('environment', 16);
            $table->string('country', 8)->default('UK');
            $table->boolean('requestor_configured')->default(false);
            $table->boolean('broker_reference_configured')->default(false);
            $table->boolean('enabled')->default(false);
            $table->boolean('rating_authorised')->default(false);
            $table->timestamp('last_successful_test_at')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'ogi_product', 'environment'], 'hosted_quote_configurations_unique');
        });

        Schema::create('hosted_quote_lists', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('environment', 16);
            $table->string('ogi_product', 32);
            $table->string('country', 8);
            $table->string('requestor_fingerprint', 64);
            $table->string('list_name', 80);
            $table->string('field_path', 160)->default('');
            $table->string('checksum')->nullable();
            $table->string('fetch_status');
            $table->string('source');
            $table->timestamp('refreshed_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(
                ['brand_id', 'environment', 'ogi_product', 'country', 'requestor_fingerprint', 'list_name', 'field_path'],
                'hosted_quote_lists_unique',
            );
        });

        Schema::create('hosted_quote_values', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hosted_quote_list_id')->constrained('hosted_quote_lists')->cascadeOnDelete();
            $table->string('abi_code', 40)->default('');
            $table->string('abi_description')->nullable();
            $table->string('vt', 40)->default('');
            $table->string('vt_code', 40)->default('');
            $table->string('vt_description')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->json('raw')->nullable();
            $table->timestamps();

            $table->unique(['hosted_quote_list_id', 'abi_code', 'vt_code'], 'hosted_quote_values_unique');
        });

        Schema::create('hosted_quote_schemes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('environment', 16);
            $table->string('ogi_product', 32);
            $table->string('country', 8);
            $table->string('requestor_fingerprint', 64);
            $table->string('scheme_reference', 40);
            $table->string('vt')->nullable();
            $table->string('description')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('last_verified_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(
                ['brand_id', 'environment', 'ogi_product', 'country', 'requestor_fingerprint', 'scheme_reference'],
                'hosted_quote_schemes_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosted_quote_schemes');
        Schema::dropIfExists('hosted_quote_values');
        Schema::dropIfExists('hosted_quote_lists');
        Schema::dropIfExists('hosted_quote_configurations');
    }
};

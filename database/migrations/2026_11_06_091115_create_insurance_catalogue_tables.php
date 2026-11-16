<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('category');
            $table->text('description')->nullable();
            $table->string('status')->default('active')->index();
            $table->timestamps();
        });

        Schema::create('brand_product', function (Blueprint $table) {
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('product_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_active')->default(true);

            $table->primary(['brand_id', 'product_id']);
        });

        Schema::create('product_versions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('status')->default('active');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->json('field_schema');
            $table->timestamps();

            $table->unique(['product_id', 'version']);
        });

        Schema::create('insurers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->string('code')->unique();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('schemes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('insurer_id')->constrained();
            $table->foreignUlid('product_id')->constrained();
            $table->string('name');
            $table->string('code');
            $table->string('status')->default('active');
            $table->timestamps();

            $table->unique(['insurer_id', 'code']);
        });

        Schema::create('vehicles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('customer_id')->constrained();
            $table->string('registration')->nullable()->index();
            $table->string('make')->nullable();
            $table->string('model')->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->string('fuel')->nullable();
            $table->decimal('value', 14, 2)->nullable();
            $table->string('use')->nullable();
            $table->json('data')->nullable();
            $table->string('status')->default('active');
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['brand_id', 'customer_id']);
        });

        Schema::create('properties', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('customer_id')->constrained();
            $table->string('line_1');
            $table->string('line_2')->nullable();
            $table->string('city')->nullable();
            $table->string('county')->nullable();
            $table->string('postcode')->nullable()->index();
            $table->string('country', 2)->default('GB');
            $table->string('property_type')->nullable();
            $table->decimal('rebuild_value', 14, 2)->nullable();
            $table->json('data')->nullable();
            $table->string('status')->default('active');
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['brand_id', 'customer_id']);
        });

        Schema::create('insured_risks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('customer_id')->constrained();
            $table->string('type');
            $table->string('label');
            $table->foreignUlid('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('property_id')->nullable()->constrained()->nullOnDelete();
            $table->json('data')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();

            $table->index(['brand_id', 'customer_id', 'type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('insured_risks');
        Schema::dropIfExists('properties');
        Schema::dropIfExists('vehicles');
        Schema::dropIfExists('schemes');
        Schema::dropIfExists('insurers');
        Schema::dropIfExists('product_versions');
        Schema::dropIfExists('brand_product');
        Schema::dropIfExists('products');
    }
};

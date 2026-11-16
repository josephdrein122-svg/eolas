<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('underwriter_organisations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('insurer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('kind');
            $table->text('risk_appetite')->nullable();
            $table->text('occupations')->nullable();
            $table->text('vehicle_categories')->nullable();
            $table->text('geographical_restrictions')->nullable();
            $table->text('referral_conditions')->nullable();
            $table->text('preferred_presentation')->nullable();
            $table->string('typical_response_time')->nullable();
            $table->text('special_arrangements')->nullable();
            $table->string('information_source');
            $table->date('information_confirmed_on')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();

            $table->index(['brand_id', 'status'], 'uw_organisations_brand_status');
        });

        Schema::create('underwriter_contacts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('underwriter_organisation_id')->constrained('underwriter_organisations', 'id', 'uw_contacts_org_fk');
            $table->string('name');
            $table->string('email');
            $table->string('telephone')->nullable();
            $table->string('information_source');
            $table->date('information_confirmed_on')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();

            $table->index(['brand_id', 'underwriter_organisation_id'], 'uw_contacts_brand_org');
        });

        Schema::create('underwriter_organisation_product', function (Blueprint $table) {
            $table->foreignUlid('underwriter_organisation_id')->constrained('underwriter_organisations', 'id', 'uw_org_product_org_fk')->cascadeOnDelete();
            $table->foreignUlid('product_id')->constrained(indexName: 'uw_org_product_product_fk')->cascadeOnDelete();

            $table->primary(['underwriter_organisation_id', 'product_id'], 'uw_org_product_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('underwriter_organisation_product');
        Schema::dropIfExists('underwriter_contacts');
        Schema::dropIfExists('underwriter_organisations');
    }
};

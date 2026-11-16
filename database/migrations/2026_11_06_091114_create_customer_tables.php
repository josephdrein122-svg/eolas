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
        Schema::create('customers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('legal_entity_id')->constrained('legal_entities');
            $table->string('type');
            $table->string('reference');
            $table->string('status')->default('active');
            $table->string('title')->nullable();
            $table->string('first_name')->nullable();
            $table->string('middle_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('organisation_name')->nullable();
            $table->string('trading_name')->nullable();
            $table->string('company_number')->nullable();
            $table->string('display_name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('mobile')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('preferred_contact')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['brand_id', 'reference']);
            $table->index(['brand_id', 'status']);
            $table->index(['brand_id', 'type']);
            $table->index('email');
            $table->index('company_number');
            $table->index('display_name');
        });

        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_id')->constrained()->cascadeOnDelete();
            $table->string('type')->default('correspondence');
            $table->string('line_1');
            $table->string('line_2')->nullable();
            $table->string('line_3')->nullable();
            $table->string('city')->nullable();
            $table->string('county')->nullable();
            $table->string('postcode')->nullable()->index();
            $table->string('country', 2)->default('GB');
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('customer_relationships', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organisation_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignUlid('individual_id')->constrained('customers')->cascadeOnDelete();
            $table->string('relationship_type');
            $table->string('job_title')->nullable();
            $table->boolean('is_primary_contact')->default(false);
            $table->date('started_on')->nullable();
            $table->date('ended_on')->nullable();
            $table->timestamps();

            $table->unique(['organisation_id', 'individual_id', 'relationship_type'], 'customer_relationship_unique');
        });

        Schema::create('customer_notes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->boolean('pinned')->default(false);
            $table->timestamps();
        });

        Schema::create('customer_match_candidates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('matched_customer_id')->constrained('customers')->cascadeOnDelete();
            $table->unsignedTinyInteger('score');
            $table->json('reasons');
            $table->string('status')->default('open');
            $table->foreignUlid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['customer_id', 'matched_customer_id'], 'customer_match_unique');
        });

        Schema::create('customer_communication_preferences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_id')->constrained()->cascadeOnDelete();
            $table->string('channel');
            $table->boolean('opted_in')->default(false);
            $table->string('lawful_basis')->nullable();
            $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['customer_id', 'channel']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_communication_preferences');
        Schema::dropIfExists('customer_match_candidates');
        Schema::dropIfExists('customer_notes');
        Schema::dropIfExists('customer_relationships');
        Schema::dropIfExists('customer_addresses');
        Schema::dropIfExists('customers');
    }
};

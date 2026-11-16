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
        Schema::create('legal_entities', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->string('company_number')->nullable()->index();
            $table->string('fca_number')->nullable();
            $table->string('address_line_1')->nullable();
            $table->string('address_line_2')->nullable();
            $table->string('city')->nullable();
            $table->string('county')->nullable();
            $table->string('postcode')->nullable();
            $table->string('country', 2)->default('GB');
            $table->string('status')->default('active')->index();
            $table->timestamps();
        });

        Schema::create('brands', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('legal_entity_id')->constrained('legal_entities');
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('code', 12)->unique();
            $table->string('logo_path')->nullable();
            $table->string('primary_colour', 7)->default('#0a5769');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('website')->nullable();
            $table->string('address_line_1')->nullable();
            $table->string('address_line_2')->nullable();
            $table->string('city')->nullable();
            $table->string('county')->nullable();
            $table->string('postcode')->nullable();
            $table->string('country', 2)->default('GB');
            $table->string('status')->default('active')->index();
            $table->timestamps();
        });

        Schema::create('brand_settings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('key');
            $table->json('value');
            $table->timestamps();

            $table->unique(['brand_id', 'key']);
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('legal_entity_id')->constrained('legal_entities');
            $table->string('name');
            $table->string('code', 20);
            $table->string('address_line_1')->nullable();
            $table->string('city')->nullable();
            $table->string('postcode')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();

            $table->unique(['brand_id', 'code']);
        });

        Schema::create('teams', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('code', 20);
            $table->string('description')->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'code']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignUlid('current_brand_id')->nullable()->after('status')->constrained('brands')->nullOnDelete();
        });

        Schema::create('brand_user', function (Blueprint $table) {
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->primary(['brand_id', 'user_id']);
        });

        Schema::create('team_user', function (Blueprint $table) {
            $table->foreignUlid('team_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['team_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('team_user');
        Schema::dropIfExists('brand_user');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('current_brand_id');
        });
        Schema::dropIfExists('teams');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('brand_settings');
        Schema::dropIfExists('brands');
        Schema::dropIfExists('legal_entities');
    }
};

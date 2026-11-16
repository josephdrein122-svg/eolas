<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_rules', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->ulid('family_id');
            $table->unsignedInteger('version')->default(1);
            $table->foreignUlid('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('insurer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('scheme_id')->nullable()->constrained()->nullOnDelete();
            $table->ulid('supersedes_id')->nullable();
            $table->string('kind');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('authority');
            $table->string('channel')->nullable();
            $table->string('transaction_type')->nullable();
            $table->string('risk_category')->nullable();
            $table->string('calculation_basis');
            $table->decimal('value', 14, 2)->nullable();
            $table->decimal('maximum_amount', 14, 2)->nullable();
            $table->string('postcode_scope')->nullable();
            $table->string('postcode_pattern')->nullable();
            $table->string('outcome')->nullable();
            $table->string('eligibility_operator')->nullable();
            $table->string('eligibility_value')->nullable();
            $table->string('eligibility_value_to')->nullable();
            $table->string('application_method');
            $table->boolean('applies_to_quote')->default(false);
            $table->boolean('allows_override')->default(false);
            $table->boolean('needs_compliance')->default(false);
            $table->unsignedSmallInteger('priority')->default(0);
            $table->string('status')->default('draft');
            $table->text('approval_evidence')->nullable();
            $table->text('authority_evidence')->nullable();
            $table->string('reason')->nullable();
            $table->date('effective_from')->nullable();
            $table->date('effective_until')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->foreignUlid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignUlid('compliance_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('compliance_approved_at')->nullable();
            $table->foreignUlid('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index('family_id', 'commercial_rules_family');
            $table->index(['brand_id', 'status'], 'commercial_rules_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_rules');
    }
};

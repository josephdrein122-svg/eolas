<?php

use App\Services\Organisation\DemonstrationRecord;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('underwriter_appetites', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('underwriter_organisation_id')->constrained('underwriter_organisations', 'id', 'uw_appetite_org_fk')->cascadeOnDelete();
            $table->foreignUlid('product_id')->constrained(indexName: 'uw_appetite_product_fk')->cascadeOnDelete();
            $table->text('risk_appetite')->nullable();
            $table->text('sporting_occupations')->nullable();
            $table->text('vehicle_categories')->nullable();
            $table->text('geographical_rules')->nullable();
            $table->text('special_instructions')->nullable();
            $table->string('preferred_submission_method')->nullable();
            $table->date('last_verified_on')->nullable();
            $table->timestamps();

            $table->unique(['underwriter_organisation_id', 'product_id'], 'uw_appetite_product_unique');
        });

        Schema::create('underwriter_submissions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('underwriter_organisation_id')->constrained('underwriter_organisations', 'id', 'uw_sub_org_fk');
            $table->foreignUlid('underwriter_contact_id')->nullable()->constrained('underwriter_contacts', 'id', 'uw_sub_contact_fk')->nullOnDelete();
            $table->foreignUlid('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('task_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('draft');
            $table->date('submitted_on')->nullable();
            $table->date('follow_up_on')->nullable();
            $table->string('subject');
            $table->text('body');
            $table->json('presentation');
            $table->json('missing');
            $table->timestamps();

            $table->index(['brand_id', 'status'], 'uw_submissions_brand_status');
            $table->index(['quotation_id', 'status'], 'uw_submissions_quote_status');
        });

        Schema::create('underwriter_responses', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('underwriter_submission_id')->constrained('underwriter_submissions', 'id', 'uw_resp_sub_fk')->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->string('status');
            $table->string('insurer_name')->nullable();
            $table->string('underwriter_name')->nullable();
            $table->decimal('premium', 12, 2)->nullable();
            $table->decimal('ipt', 12, 2)->nullable();
            $table->decimal('insurer_fee', 12, 2)->nullable();
            $table->decimal('broker_fee', 12, 2)->nullable();
            $table->decimal('compulsory_excess', 12, 2)->nullable();
            $table->decimal('voluntary_excess', 12, 2)->nullable();
            $table->string('cover_type')->nullable();
            $table->text('conditions')->nullable();
            $table->text('exclusions')->nullable();
            $table->date('valid_until')->nullable();
            $table->string('underwriter_reference')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUlid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['underwriter_submission_id', 'sequence'], 'uw_resp_sequence_unique');
        });

        Schema::create('quotation_summaries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('quotation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('underwriter_response_id')->constrained('underwriter_responses', 'id', 'quote_summary_response_fk');
            $table->text('explanation');
            $table->foreignUlid('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $brandId = DB::table('brands')->where('code', 'HBR')->value('id');

        if (is_string($brandId)) {
            $exists = DB::table('brand_settings')->where('brand_id', $brandId)->where('key', 'quotation_reference_prefix')->exists();

            if (! $exists) {
                $now = now();
                DB::table('brand_settings')->insert([
                    'id' => (string) Str::ulid(),
                    'brand_id' => $brandId,
                    'key' => 'quotation_reference_prefix',
                    'value' => json_encode(['prefix' => 'ASI']),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        (new DemonstrationRecord)->markWorkspaceCheck();
    }

    public function down(): void
    {
        Schema::dropIfExists('quotation_summaries');
        Schema::dropIfExists('underwriter_responses');
        Schema::dropIfExists('underwriter_submissions');
        Schema::dropIfExists('underwriter_appetites');
    }
};

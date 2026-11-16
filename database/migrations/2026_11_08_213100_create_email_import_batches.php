<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('historical_market_responses', function (Blueprint $table) {
            $table->boolean('include_in_intelligence')->default(true);
        });

        DB::table('historical_market_responses')
            ->whereIn('imported_email_id', function ($query): void {
                $query->select('id')->from('imported_emails')->where('import_source', 'sample');
            })
            ->update(['include_in_intelligence' => false]);

        Schema::create('email_import_batches', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('queued');
            $table->string('product_code')->nullable();
            $table->string('stored_path')->nullable();
            $table->unsignedInteger('uploaded')->default(0);
            $table->unsignedInteger('processed')->default(0);
            $table->unsignedInteger('classified')->default(0);
            $table->unsignedInteger('needs_review')->default(0);
            $table->unsignedInteger('duplicates')->default(0);
            $table->unsignedInteger('unsupported')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->unsignedInteger('verified_records')->default(0);
            $table->json('notes')->nullable();
            $table->timestamps();

            $table->index(['brand_id', 'status'], 'email_batches_brand_status');
        });

        Schema::create('retention_actions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained();
            $table->foreignUlid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action');
            $table->unsignedInteger('record_count')->default(0);
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retention_actions');
        Schema::dropIfExists('email_import_batches');
        Schema::table('historical_market_responses', function (Blueprint $table) {
            $table->dropColumn('include_in_intelligence');
        });
    }
};

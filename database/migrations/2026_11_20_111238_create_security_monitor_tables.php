<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('action', 64);
            $table->string('result', 32)->default('ALLOWED');
            $table->string('severity', 16)->default('INFO');
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->string('endpoint', 512)->nullable();
            $table->string('reason', 512)->nullable();
            $table->timestamps();

            $table->index(['action', 'created_at']);
            $table->index(['ip_address', 'created_at']);
            $table->index(['email', 'created_at']);
        });

        Schema::create('security_alerts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('alert_type', 64);
            $table->string('severity', 16);
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status', 32)->default('OPEN');
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->unsignedInteger('matching_event_count')->default(1);
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'severity']);
            $table->index(['alert_type', 'ip_address']);
        });

        Schema::create('security_blocks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('ip_address', 45);
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reason');
            $table->timestamp('blocked_until')->nullable();
            $table->boolean('active')->default(true);
            $table->string('blocked_by', 16)->default('automatic');
            $table->timestamps();

            $table->index(['ip_address', 'active']);
        });

        Schema::create('security_rules', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('rule_key', 64)->unique();
            $table->boolean('enabled')->default(true);
            $table->string('severity', 16);
            $table->unsignedInteger('window_seconds');
            $table->unsignedInteger('threshold_count');
            $table->unsignedInteger('threshold_secondary')->nullable();
            $table->string('automated_action', 32);
            $table->string('title');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        $now = now();

        foreach ([
            ['failed_login_ip', true, 'HIGH', 600, 10, null, 'TEMPORARY_BLOCK', 'Repeated failed logins from IP', 'Multiple failed sign-in attempts from the same IP within the detection window.'],
            ['account_password_attack', true, 'HIGH', 900, 5, 3, 'ALERT_ONLY', 'Password attack on account', 'Failed sign-in attempts against one account from different IP addresses.'],
        ] as $rule) {
            DB::table('security_rules')->insert([
                'id' => (string) Str::ulid(),
                'rule_key' => $rule[0],
                'enabled' => $rule[1],
                'severity' => $rule[2],
                'window_seconds' => $rule[3],
                'threshold_count' => $rule[4],
                'threshold_secondary' => $rule[5],
                'automated_action' => $rule[6],
                'title' => $rule[7],
                'description' => $rule[8],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('security_rules');
        Schema::dropIfExists('security_blocks');
        Schema::dropIfExists('security_alerts');
        Schema::dropIfExists('security_events');
    }
};

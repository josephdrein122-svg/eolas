<?php

use App\Services\Organisation\BrokerIdentityCorrection;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(BrokerIdentityCorrection::class)->apply();
    }

    public function down(): void
    {
        app(BrokerIdentityCorrection::class)->reverse();
    }
};

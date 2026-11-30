<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('microsoft_mailbox_connections', function (Blueprint $table) {
            $table->text('granted_scopes')->nullable()->after('refresh_token');
        });
    }

    public function down(): void
    {
        Schema::table('microsoft_mailbox_connections', function (Blueprint $table) {
            $table->dropColumn('granted_scopes');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('motor_quote_attempts', function (Blueprint $table) {
            $table->string('environment')->nullable()->after('result');
            $table->string('endpoint')->nullable()->after('environment');
            $table->string('product')->nullable()->after('endpoint');
            $table->string('select_list')->nullable()->after('product');
            $table->longText('request_xml')->nullable()->after('select_list');
            $table->longText('risk_xml')->nullable()->after('request_xml');
            $table->longText('response_xml')->nullable()->after('risk_xml');
            $table->longText('soap_request')->nullable()->after('response_xml');
            $table->longText('soap_response')->nullable()->after('soap_request');
        });
    }

    public function down(): void
    {
        Schema::table('motor_quote_attempts', function (Blueprint $table) {
            $table->dropColumn([
                'environment',
                'endpoint',
                'product',
                'select_list',
                'request_xml',
                'risk_xml',
                'response_xml',
                'soap_request',
                'soap_response',
            ]);
        });
    }
};

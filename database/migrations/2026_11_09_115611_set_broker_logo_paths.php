<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $logos = [
            'RIV' => 'brand/riviera.png',
            'HBR' => 'brand/all-sport.png',
            'G2I' => 'brand/got-2-insure.png',
        ];

        foreach ($logos as $code => $path) {
            DB::table('brands')->where('code', $code)->update([
                'logo_path' => $path,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('brands')->whereIn('code', ['RIV', 'HBR', 'G2I'])->update([
            'logo_path' => 'brand/eolas-logo.jpg',
            'updated_at' => now(),
        ]);
    }
};

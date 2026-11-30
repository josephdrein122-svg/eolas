<?php

use App\Models\ApprovedLoginLocation;
use App\Services\Security\ClientAddress;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $superAdministrators = DB::table('role_user')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('roles.slug', 'super-administrator')
            ->pluck('role_user.user_id');

        DB::table('users')->update(['requires_approved_location' => true]);

        if ($superAdministrators->isNotEmpty()) {
            DB::table('users')->whereIn('id', $superAdministrators)->update(['requires_approved_location' => false]);
        }

        $ip = app(ClientAddress::class)->outboundPublic();

        if ($ip === '' || ApprovedLoginLocation::query()->where('public_ip', $ip)->exists()) {
            return;
        }

        ApprovedLoginLocation::query()->create([
            'location_name' => 'Current network',
            'public_ip' => $ip,
            'status' => 'active',
        ]);
    }

    public function down(): void
    {
        DB::table('users')->update(['requires_approved_location' => false]);
        ApprovedLoginLocation::query()->where('location_name', 'Current network')->delete();
    }
};

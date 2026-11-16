<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Support\AccessCatalogue;
use Illuminate\Database\Seeder;

class AccessCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        $permissionIds = [];

        foreach (AccessCatalogue::permissions() as $slug => $permission) {
            $record = Permission::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $permission['name'],
                    'group_name' => $permission['group'],
                    'description' => $permission['description'],
                ],
            );
            $permissionIds[$slug] = $record->id;
        }

        foreach (AccessCatalogue::roles() as $slug => $role) {
            $record = Role::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $role['name'],
                    'description' => $role['description'],
                    'is_system' => true,
                ],
            );

            $slugs = $role['permissions'] === '*'
                ? array_keys($permissionIds)
                : $role['permissions'];

            $record->permissions()->sync(array_map(fn (string $permission): string => $permissionIds[$permission], $slugs));
        }
    }
}

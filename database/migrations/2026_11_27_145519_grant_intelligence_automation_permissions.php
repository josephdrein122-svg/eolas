<?php

use App\Models\Permission;
use App\Models\Role;
use App\Support\AccessCatalogue;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['automations.manage', 'ai.use'] as $slug) {
            $meta = AccessCatalogue::permissions()[$slug];
            Permission::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $meta['name'],
                    'group_name' => $meta['group'],
                    'description' => $meta['description'],
                ],
            );
        }

        foreach (AccessCatalogue::roles() as $slug => $role) {
            if (! is_array($role['permissions'])) {
                continue;
            }

            $record = Role::query()->where('slug', $slug)->first();

            if ($record === null) {
                continue;
            }

            $slugs = array_values(array_intersect(['automations.manage', 'ai.use'], $role['permissions']));

            if ($slugs === []) {
                continue;
            }

            $ids = Permission::query()->whereIn('slug', $slugs)->pluck('id');
            $record->permissions()->syncWithoutDetaching($ids);
        }
    }

    public function down(): void
    {
        $automation = Permission::query()->where('slug', 'automations.manage')->first();

        if ($automation !== null) {
            $automation->roles()->detach();
            $automation->delete();
        }
    }
};

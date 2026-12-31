<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        foreach (\App\Models\User::ROLES as $slug) {
            $role = ['slug' => $slug, 'name' => str_replace('_', ' ', ucfirst($slug)), 'level' => \App\Support\Roles\RoleLevel::forSlug($slug)];
            Role::query()->updateOrCreate(
                ['slug' => $role['slug']],
                [
                    'name' => $role['name'],
                    'level' => $role['level'],
                    'is_staff' => $role['level'] >= Role::STAFF_LEVEL_THRESHOLD,
                ]
            );
        }
    }
}

<?php

use App\Models\Role;
use App\Models\User;
use App\Support\Roles\RoleLevel;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');
uses(RefreshDatabase::class)->in('Feature', 'Unit');

beforeEach(function (): void {
    // Laravel 10/11 has withoutVite() on TestCase through InteractsWithViews
    if (method_exists($this, 'withoutVite')) {
        $this->withoutVite();
    }

    // Seed roles if the table exists (SQLite in-memory can vary by suite)
    if (Schema::hasTable('roles')) {
        $this->seed(RoleSeeder::class);

        // Ensure the level field matches our mapping (if that column exists in the schema)
        foreach (Role::all() as $role) {
            $mappedLevel = RoleLevel::forSlug($role->slug);

            if ($mappedLevel !== null && $role->level !== $mappedLevel) {
                $role->level = $mappedLevel;
                $role->save();
            }
        }
    }
});

/**
 * Test helper expected by RoleAccessTest.
 */
function createUserWithRole(string $slug): User
{
    return User::factory()->create(['role' => $slug, 'email_verified_at' => now()]);
}

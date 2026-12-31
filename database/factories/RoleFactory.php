<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    protected $model = Role::class;

    public function definition(): array
    {
        $slug = $this->faker->unique()->randomElement(\App\Models\User::ROLES);
        $level = \App\Support\Roles\RoleLevel::forSlug($slug);

        return [
            'slug' => $slug,
            'name' => ucfirst($slug),
            'level' => $level,
            'is_staff' => $level >= Role::STAFF_LEVEL_THRESHOLD,
        ];
    }

    public function withSlug(string $slug): self
    {
        return $this->state(fn () => [
            'slug' => $slug,
            'name' => ucfirst($slug),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class UserFactory extends Factory
{
    protected $model = User::class;

    public function definition(): array
    {
        // Avoid Faker "name" entirely to prevent Unknown format "name" errors
        $unique = Str::uuid()->toString();

        return [
            'name' => 'Test User '.$unique,
            'email' => 'user_'.$unique.'@example.test',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'remember_token' => Str::random(10),

            // Normalized role attribute
            'role' => User::ROLE_USER,

            'is_banned' => false,
            'is_disabled' => false,
            'passkey' => substr(hash('sha256', $unique), 0, 32),

        ];
    }

    public function staff(): self
    {
        return $this->state(['role' => User::ROLE_MODERATOR]);
    }

    public function banned(): self
    {
        return $this->state(fn (): array => [
            'is_banned' => true,
            'is_disabled' => false,
        ]);
    }

    public function disabled(): self
    {
        return $this->state(fn (): array => [
            'is_banned' => false,
            'is_disabled' => true,
        ]);
    }
}

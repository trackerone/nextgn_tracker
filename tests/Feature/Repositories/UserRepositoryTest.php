<?php

declare(strict_types=1);

namespace Tests\Feature\Repositories;

use App\Contracts\UserRepositoryInterface;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserRepositoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    public function test_promote_to_role_assigns_target_role(): void
    {
        $repository = $this->app->make(UserRepositoryInterface::class);
        $userRole = Role::query()->where('slug', 'user')->firstOrFail();
        $user = User::factory()->create(['role_id' => $userRole->getKey()]);

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $repository->promoteToRole($user, 'moderator', 'Review');

        $this->assertSame(User::ROLE_MODERATOR, $user->fresh()->role);
        $this->assertSame($userRole->getKey(), $user->fresh()->role_id);
    }

    public function test_promote_to_role_is_noop_when_role_missing(): void
    {
        $repository = $this->app->make(UserRepositoryInterface::class);
        $userRole = Role::query()->where('slug', 'power_user')->firstOrFail();
        $user = User::factory()->create(['role_id' => $userRole->getKey()]);

        $repository->promoteToRole($user, 'missing-role', 'Review');

        $this->assertSame($userRole->getKey(), $user->fresh()->role_id);
        $this->assertSame(User::ROLE_USER, $user->fresh()->role);
    }

    public function test_repository_cannot_bypass_role_hierarchy(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $target = User::factory()->create();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->app->make(UserRepositoryInterface::class)->promoteToRole($target, 'admin', 'Review');
    }

    public function test_all_staff_returns_only_staff_sorted_by_name(): void
    {
        $repository = $this->app->make(UserRepositoryInterface::class);
        $modRole = Role::query()->where('slug', 'moderator')->firstOrFail();
        $adminRole = Role::query()->where('slug', 'admin')->firstOrFail();
        $memberRole = Role::query()->where('slug', 'user')->firstOrFail();

        $staffAlpha = User::factory()->create([
            'name' => 'Aaron Staff',
            'role_id' => $modRole->getKey(),
            'role' => $modRole->slug,
        ]);

        $staffBeta = User::factory()->create([
            'name' => 'Zara Staff',
            'role_id' => $adminRole->getKey(),
            'role' => $adminRole->slug,
        ]);

        User::factory()->create([
            'name' => 'Casual Member',
            'role_id' => $memberRole->getKey(),
            'role' => $memberRole->slug,
        ]);

        $staff = $repository->allStaff();

        $this->assertSame([
            $staffAlpha->getKey(),
            $staffBeta->getKey(),
        ], $staff->pluck('id')->all());
    }
}

<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

use function Pest\Laravel\artisan;

beforeEach(function (): void {
    $this->seed(RoleSeeder::class);
});

it('promotes a user to the target role', function (): void {
    $initialRoleId = Role::query()->where('slug', 'newbie')->value('id');
    $targetRole = Role::query()->where('slug', 'admin')->firstOrFail();

    $user = User::factory()->create([
        'name' => 'Promo Tester',
        'email' => 'promo@example.com',
    ]);
    $user->forceFill([
        'role_id' => $initialRoleId,
        'role' => User::ROLE_USER,
    ])->save();

    $actor = User::factory()->create(['role' => 'sysop']);
    artisan('user:promote', [
        '--reason' => 'Staff appointment',
        'email' => $user->email,
        'roleSlug' => $targetRole->slug,
    ])->expectsQuestion('Operator email', $actor->email)
        ->expectsQuestion('Password', 'password')
        ->expectsOutput("User '{$user->email}' promoted to role '{$targetRole->name}' ({$targetRole->slug}).")
        ->assertSuccessful();

    expect($user->fresh()->role_id)->toBe($initialRoleId);
    expect($user->fresh()->role)->toBe($targetRole->slug);
    $log = AuditLog::where('action', 'user.role_changed')->firstOrFail();
    expect($log->user_id)->toBe($actor->id)->and($log->metadata['audit_reason'])->toBe('Staff appointment');
});

it('fails when the target role is missing', function (): void {
    $initialRoleId = Role::query()->where('slug', 'user')->value('id');

    $user = User::factory()->create([
        'name' => 'Missing Role Tester',
        'email' => 'missing-role@example.com',
    ]);
    $user->forceFill([
        'role_id' => $initialRoleId,
        'role' => User::ROLE_USER,
    ])->save();

    artisan('user:promote', [
        'email' => $user->email,
        'roleSlug' => 'non-existent-role',
    ])->expectsOutput("Role with slug 'non-existent-role' was not found.")
        ->assertExitCode(SymfonyCommand::FAILURE);

    expect($user->fresh()->role_id)->toBe($initialRoleId);
    expect($user->fresh()->role)->toBe(User::ROLE_USER);
});

it('refuses unaudited console changes', function (): void {
    $target = User::factory()->create();
    artisan('user:promote', ['email' => $target->email, 'roleSlug' => 'admin'])->assertFailed();
    expect($target->refresh()->role)->toBe('user');
});

it('enforces operator authentication and rank on the console', function (string $role, string $password): void {
    $actor = User::factory()->create(['role' => $role]);
    $target = User::factory()->create();
    artisan('user:promote', ['email' => $target->email, 'roleSlug' => 'admin', '--reason' => 'Review'])
        ->expectsQuestion('Operator email', $actor->email)
        ->expectsQuestion('Password', $password)
        ->assertFailed();
    expect($target->refresh()->role)->toBe('user');
})->with([['admin', 'password'], ['sysop', 'wrong']]);

it('requires configured two-factor protection for console role changes', function (): void {
    config(['security.admin_two_factor.required' => true]);
    $actor = User::factory()->create(['role' => 'sysop']);
    $target = User::factory()->create();
    artisan('user:promote', ['email' => $target->email, 'roleSlug' => 'admin', '--reason' => 'Review'])
        ->expectsQuestion('Operator email', $actor->email)
        ->expectsQuestion('Password', 'password')
        ->assertFailed();
    expect($target->refresh()->role)->toBe('user');
});

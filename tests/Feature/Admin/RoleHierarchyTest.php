<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserPermissionOverride;
use App\Services\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('limits admin role changes on both sides of the hierarchy', function (string $from, string $to): void {
    $actor = User::factory()->create(['role' => 'admin']);
    $target = User::factory()->create(['role' => $from]);
    $this->actingAs($actor)->patch(route('admin.users.role.update', $target), [
        'role' => $to, 'audit_reason' => 'Review',
    ])->assertForbidden();
    expect($target->refresh()->role)->toBe($from);
})->with([['admin', 'user'], ['user', 'admin']]);

it('requires a lower rank for account sanctions', function (string $operation): void {
    $actor = User::factory()->create(['role' => 'admin']);
    UserPermissionOverride::create(['user_id' => $actor->id, 'permission' => 'users.access', 'allowed' => true]);
    $peer = User::factory()->create(['role' => 'admin']);
    foreach ([$peer, $actor] as $target) {
        $this->actingAs($actor)->post(route('sysop.access'), [
            'kind' => 'user', 'operation' => $operation, 'id' => $target->id, 'reason' => 'Review',
        ])->assertForbidden();
    }
})->with(['ban', 'disable']);

it('revokes excess grants but retains denials and records the reason on demotion', function (): void {
    $actor = User::factory()->create(['role' => 'sysop']);
    $target = User::factory()->create(['role' => 'moderator']);
    foreach (['system.settings' => true, 'forum.access' => false] as $key => $allowed) {
        UserPermissionOverride::create(['user_id' => $target->id, 'permission' => $key, 'allowed' => $allowed]);
    }
    $this->actingAs($actor)->patch(route('admin.users.role.update', $target), [
        'role' => 'user', 'audit_reason' => 'Review',
    ])->assertRedirect();
    expect(PermissionService::allow($target->refresh(), 'system.settings'))->toBeFalse()
        ->and(PermissionService::allow($target, 'forum.access'))->toBeFalse();
    $log = AuditLog::where('action', 'user.role_changed')->firstOrFail();
    expect($log->metadata['revoked_permissions'])->toContain('system.settings')
        ->and($log->metadata['audit_reason'])->toBe('Review');
});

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

it('limits individual changes to owned non-reserved keys on lower accounts', function (): void {
    $actor = User::factory()->create(['role' => 'admin']);
    $member = User::factory()->create();
    $peer = User::factory()->create(['role' => 'admin']);
    $sysop = User::factory()->create(['role' => 'sysop']);
    $payload = ['feature' => 'forum', 'state' => 'deny', 'audit_reason' => 'Case review'];
    $this->actingAs($actor);
    foreach ([$actor, $peer, $sysop] as $protected) {
        $this->post(route('admin.users.permission.update', $protected), $payload)->assertForbidden();
    }
    $url = route('admin.users.permission.update', $member);
    UserPermissionOverride::create(['user_id' => $actor->id, 'permission' => 'forum.post', 'allowed' => false]);
    UserPermissionOverride::create(['user_id' => $actor->id, 'permission' => 'users.access', 'allowed' => true]);
    foreach (['users_assign_role', 'users_manage', 'users_access', 'system_settings', 'admin_access', 'forum_post'] as $key) {
        $this->post($url, ['feature' => $key, 'state' => 'allow'] + $payload)->assertForbidden();
    }
    $this->post($url, ['audit_reason' => ' '] + $payload)->assertSessionHasErrors('audit_reason');
    $this->post($url, $payload)->assertRedirect();
    expect(PermissionService::allow($member, 'forum.access'))->toBeFalse();
    foreach (['allow', 'inherit'] as $state) {
        $this->post($url, ['state' => $state] + $payload)->assertRedirect();
        expect(PermissionService::allow($member, 'forum.access'))->toBeTrue();
    }
    $this->actingAs($sysop)->post($url, ['feature' => 'users_access', 'state' => 'allow'] + $payload)->assertRedirect();
    expect(PermissionService::allow($member, 'users.access'))->toBeTrue()
        ->and(AuditLog::where('action', 'sysop.permissions.user_updated')->count())->toBe(4);
});

it('renders only permitted account controls', function (): void {
    $member = User::factory()->create(['role' => 'newbie', 'promotion_blocked' => true]);
    $admin = User::factory()->create(['role' => 'admin']);
    $url = route('users.show', $member->publicProfileRouteKey());
    $this->actingAs($admin)->get($url)->assertOk()->assertSee('Change role')
        ->assertSee('value="moderator"', false)->assertDontSee('value="admin"', false)
        ->assertDontSee('value="users_access"', false)->assertDontSee('Remove block');
    $this->actingAs(User::factory()->create(['role' => 'sysop']))->get($url)
        ->assertOk()->assertSee('Remove block')->assertSee('value="sysop"', false);
    $this->actingAs(User::factory()->create())->get($url)->assertOk()->assertDontSee('Change role');
});

it('denies a delegated role key alone and allows lower rank sanctions with users.access', function (): void {
    $actor = User::factory()->create(['role' => 'moderator']);
    $member = User::factory()->create();
    foreach (['users.assign_role', 'users.access'] as $key) {
        UserPermissionOverride::create(['user_id' => $actor->id, 'permission' => $key, 'allowed' => true]);
    }
    $this->actingAs($actor)->patch(route('admin.users.role.update', $member), [
        'role' => 'admin', 'audit_reason' => 'Review',
    ])->assertForbidden();
    $this->post(route('sysop.access'), [
        'kind' => 'user', 'operation' => 'disable', 'id' => $member->id, 'reason' => 'Review',
    ])->assertRedirect();
    expect($member->refresh()->isDisabled())->toBeTrue();
});

it('matches effective admin access including dependent permissions and refreshes after revocation', function (): void {
    $actor = User::factory()->create(['role' => 'admin']);
    $member = User::factory()->create();
    foreach (['torrent.browse', 'moderation.view', 'users.manage'] as $key) {
        UserPermissionOverride::create(['user_id' => $actor->id, 'permission' => $key, 'allowed' => false]);
        $features = PermissionService::editableFeatures($actor, $member);
        expect(in_array($key, $features, true))->toBeFalse()
            ->and(in_array('rss.access', $features, true))->toBeFalse();
    }
    expect($features)->toBe([]);
    $this->actingAs($actor)->post(route('admin.users.permission.update', $member), [
        'feature' => 'forum', 'state' => 'allow', 'audit_reason' => 'Review',
    ])->assertForbidden();
});

it('keeps admin peers protected even with a rename override', function (): void {
    $actor = User::factory()->create(['role' => 'admin']);
    UserPermissionOverride::create(['user_id' => $actor->id, 'permission' => 'users.rename_admin', 'allowed' => true]);
    $peer = User::factory()->create(['role' => 'admin']);
    $this->actingAs($actor)->patch(route('admin.users.name.update', $peer), [
        'name' => 'New name', 'audit_reason' => 'Review',
    ])->assertForbidden();
});

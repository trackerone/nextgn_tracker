<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Support\Facades\Route;

it('enforces every approved default for all seven roles', function () {
    $matrix = require __DIR__.'/../Fixtures/permission_matrix.php';
    expect($matrix)->toHaveCount(50);
    foreach (['newbie', 'user', 'power_user', 'uploader', 'moderator', 'admin', 'sysop'] as $i => $role) {
        $user = User::factory()->create(['role' => $role]);
        $permissions = PermissionService::permissionsForRole($role);
        expect(array_keys($permissions))->toEqualCanonicalizing(array_keys($matrix));
        foreach ($matrix as $key => $defaults) {
            $this->assertSame($defaults[$i] === '1', $permissions[$key], "$role/$key");
            $this->assertSame($defaults[$i] === '1', PermissionService::allow($user, $key), "$role/$key");
            foreach (['is_banned', 'is_disabled'] as $flag) {
                $user->$flag = true;
                $this->assertFalse(PermissionService::allow($user, $key), "$flag/$role/$key");
                $user->$flag = false;
            }
        }
    }
});

it('requires a permission guard on every protected application route', function () {
    $missing = [];
    $expected = [];
    foreach (config('permission_routes') as $keys => $names) {
        foreach ($names as $name) {
            $this->assertArrayNotHasKey($name, $expected);
            $expected[$name] = 'permission:'.$keys;
        }
    }
    foreach (Route::getRoutes() as $route) {
        if (preg_match('~^livewire-[a-f0-9]+/(js|css)/{component}(\.global)?\.(js|css)$~', $route->uri()) || str_starts_with($route->getActionName(), 'Livewire\\') || in_array($route->uri(), ['/', 'login', 'register', 'logout', 'forgot-password', 'reset-password', 'reset-password/{token}', 'email/verification-notification', 'email/verify/{id}/{hash}', 'two-factor-challenge', 'security/two-factor', 'security/two-factor/confirm', 'security/two-factor/enable', 'sanctum/csrf-cookie', 'health'], true)) {
            continue;
        }
        $name = $route->getName();
        if (in_array($name, ['announce', 'scrape', 'rss.feed', 'rss.presets.feed', 'rss.torrents.download'], true)) {
            $file = in_array($name, ['announce', 'scrape'], true)
                ? app_path('Tracker/Announce/PasskeyUserResolver.php')
                : (new ReflectionClass($route->getControllerClass()))->getFileName();
            $this->assertStringContainsString(in_array($name, ['announce', 'scrape'], true) ? "PermissionService::allow(\$user, 'tracker.access')" : "PermissionService::allow(\$user, 'rss.access')", file_get_contents($file));

            continue;
        }
        if (! isset($expected[$name]) || ! in_array($expected[$name], $route->gatherMiddleware(), true)) {
            $missing[] = $route->uri();
        }
        unset($expected[$name]);
    }
    expect($missing)->toBe([])->and($expected)->toBe([]);
});

it('applies a moderation permission change on the next request and can revoke it', function () {
    $actor = User::factory()->create(['role' => 'sysop']);
    $member = User::factory()->create(['role' => 'user']);
    $this->actingAs($member)->get(route('staff.torrents.moderation.index'))->assertForbidden();
    foreach ([1, 0] as $grant) {
        $this->actingAs($actor)->patch(route('sysop.permissions.roles.update'), [
            'role' => 'user', 'permissions' => ['moderation_view' => $grant], 'audit_reason' => 'Review access',
        ])->assertSessionHasNoErrors();
        $this->actingAs($member)->get(route('staff.torrents.moderation.index'))->assertStatus($grant ? 200 : 403);
    }
});

it('requires the own permission for private uploads even for the owner', function () {
    $member = User::factory()->create(['role' => 'user']);
    $torrent = App\Models\Torrent::factory()->create(['status' => App\Models\Torrent::STATUS_PENDING, 'user_id' => $member->id]);
    $this->assertFalse($member->can('view', $torrent));
    $this->assertFalse($member->can('download', $torrent));
    $this->assertFalse($member->can('update', $torrent));
});

it('denies tracker access on both protocol endpoints after revocation', function () {
    $user = User::factory()->create();
    App\Models\UserPermissionOverride::query()->create(['user_id' => $user->id, 'permission' => 'tracker.access', 'allowed' => false]);
    foreach (['announce', 'scrape'] as $name) {
        $response = $this->get(route($name, ['passkey' => $user->passkey, 'info_hash' => str_repeat('a', 20), 'peer_id' => str_repeat('b', 20), 'port' => 6881, 'uploaded' => 0, 'downloaded' => 0, 'left' => 1, 'compact' => 1]));
        $response->assertOk()->assertSee(__('tracker.invalid_passkey'), false);
    }
});

it('requires admin two factor for delegated administrative access', function () {
    config()->set('security.admin_two_factor.required', true);
    $member = User::factory()->create();
    App\Models\UserPermissionOverride::query()->create(['user_id' => $member->id, 'permission' => 'users.manage', 'allowed' => true]);
    $this->actingAs($member)->get(route('admin.users.index'))->assertRedirect(route('admin-two-factor.setup'));
});

it('does not redirect a delegated credit manager to the locked permission page', function () {
    $member = User::factory()->create();
    App\Models\UserPermissionOverride::query()->create(['user_id' => $member->id, 'permission' => 'admin.credits', 'allowed' => true]);
    $this->actingAs($member)->get(route('sysop.ratio-credits.index'))->assertOk()->assertSee('Starting balances')->assertDontSee('Save individual exception');
    $this->get(route('sysop.permissions.index'))->assertForbidden();
});

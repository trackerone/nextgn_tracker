<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserStat;
use App\Services\PermissionService;
use App\Services\Settings\SiteSettingsRepository;
use App\Services\Tracker\UserRatioBalance;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('starts accounts without an explicit role as newbies without forum access', function (): void {
    $existing = User::factory()->create(['role' => User::ROLE_USER]);
    $user = User::factory()->make();
    unset($user->role);
    $user->save();

    expect($user->refresh()->role)->toBe(User::ROLE_NEWBIE)
        ->and(PermissionService::allow($user, 'forum.access'))->toBeFalse()
        ->and($existing->refresh()->role)->toBe(User::ROLE_USER);
});

it('requires sysop, thresholds and a reason before enabling hourly promotion', function (): void {
    $payload = ['enabled' => 1, 'upload_gb' => 2, 'ratio' => 2, 'audit_reason' => 'Launch'];
    $url = route('sysop.permissions.promotion');
    $this->actingAs(User::factory()->create(['role' => 'admin']))->patch($url, $payload)->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'sysop']));
    $this->patch($url, ['enabled' => 1])->assertSessionHasErrors(['upload_gb', 'ratio', 'audit_reason']);
    $this->get(route('sysop.permissions.index'))->assertOk()->assertSee('Newbie promotion')->assertSee('Minimum upload (GiB)');

    $this->artisan('users:promote-newbies')->assertSuccessful();
    expect(app(SiteSettingsRepository::class)->getJson('roles.newbie_promotion'))->toBe([]);
    $this->patch($url, ['upload_gb' => -1, 'ratio' => -1] + $payload)
        ->assertSessionHasErrors(['upload_gb', 'ratio']);
    $this->patch($url, $payload)->assertSessionHasNoErrors()->assertRedirect();
    expect(AuditLog::where('action', 'promotion.settings')->firstOrFail()->metadata['audit_reason'])->toBe('Launch');
});

it('checks both inclusive traffic thresholds, excludes starting balances and logs once', function (): void {
    $settings = app(SiteSettingsRepository::class);
    $settings->set(UserRatioBalance::DEFAULT_UPLOADED_GIB, 100, 'float');
    $settings->set(UserRatioBalance::DEFAULT_DOWNLOADED_GIB, 1, 'float');
    $cases = [
        [2_147_483_648, 1_073_741_824, [], 'user'],
        [2_147_483_648, 0, [], 'user'],
        [2_147_483_647, 0, [], 'newbie'],
        [2_147_483_648, 1_073_741_825, [], 'newbie'],
        [2_147_483_648, 0, ['is_banned' => true], 'newbie'],
        [2_147_483_648, 0, ['is_disabled' => true], 'newbie'],
        [2_147_483_648, 0, ['role' => 'uploader'], 'uploader'],
    ];
    $users = [];
    foreach ($cases as [$up, $down, $attributes, $expected]) {
        $user = User::factory()->create($attributes + ['role' => 'newbie']);
        app(UserRatioBalance::class)->initializeForRegistration($user);
        UserStat::updateOrCreate(['user_id' => $user->id], ['uploaded_bytes' => $up, 'downloaded_bytes' => $down]);
        $users[] = [$user, $expected];
    }

    $this->artisan('users:promote-newbies')->assertSuccessful();
    expect($users[0][0]->refresh()->role)->toBe('newbie');
    $this->actingAs(User::factory()->create(['role' => 'sysop']));
    $url = route('sysop.permissions.promotion');
    $limits = ['upload_gb' => 2, 'ratio' => 2, 'audit_reason' => 'Review'];
    $this->patch($url, ['enabled' => 1] + $limits)->assertSessionHasNoErrors();
    $this->patch($url, ['enabled' => 0] + $limits)->assertSessionHasNoErrors();
    $this->artisan('users:promote-newbies')->assertSuccessful();
    expect($users[0][0]->refresh()->role)->toBe('newbie');
    $this->patch($url, ['enabled' => 1] + $limits)->assertSessionHasNoErrors();
    $this->artisan('users:promote-newbies')->assertSuccessful();
    $this->artisan('users:promote-newbies')->assertSuccessful();
    foreach ($users as [$user, $expected]) {
        expect($user->refresh()->role)->toBe($expected);
    }
    $logs = AuditLog::where('action', 'user.role_changed')->get();
    expect($logs)->toHaveCount(2);
    foreach ($logs as $log) {
        expect($log->metadata['audit_reason'])->not->toBeEmpty();
    }
});

it('respects manual demotion until explicit sysop release', function (string $role): void {
    $target = User::factory()->create(['role' => 'user']);
    UserStat::updateOrCreate(['user_id' => $target->id], ['uploaded_bytes' => 2_147_483_648, 'downloaded_bytes' => 0]);
    $sysop = User::factory()->create(['role' => 'sysop']);
    $reason = ['audit_reason' => 'Manual review'];
    $this->actingAs($sysop)->patch(route('sysop.permissions.promotion'), [
        'upload_gb' => 1, 'ratio' => 1, 'enabled' => 1,
    ] + $reason)->assertSessionHasNoErrors();
    $this->actingAs(User::factory()->create(['role' => $role]))
        ->patch(route('admin.users.role.update', $target), ['role' => 'newbie'] + $reason)->assertRedirect();
    $this->artisan('users:promote-newbies')->assertSuccessful();
    expect($target->refresh()->role)->toBe('newbie');
    $target->fill(['promotion_blocked' => false])->save();
    expect((bool) $target->refresh()->promotion_blocked)->toBeTrue();
    $url = route('sysop.permissions.release', $target);
    $this->actingAs(User::factory()->create(['role' => 'admin']))->patch($url, $reason)->assertForbidden();
    $this->actingAs($sysop)->get(route('sysop.permissions.index', ['user' => $target->id]))
        ->assertOk()->assertDontSee('Remove block');
    $this->get(route('admin.users.index', ['user' => $target->id]))->assertOk()->assertSee('Remove block');
    $this->patch($url, [])->assertSessionHasErrors('audit_reason');
    $this->patch($url, $reason)->assertRedirect();
    $this->artisan('users:promote-newbies')->assertSuccessful();
    expect($target->refresh()->role)->toBe('user')
        ->and(AuditLog::where('action', 'promotion.released')->firstOrFail()->metadata['audit_reason'])->toBe('Manual review');
})->with(['admin', 'sysop']);

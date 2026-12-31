<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\PermissionService;

it('ignores stale staff flags and related sysop roles', function () {
    $user = User::factory()->create(['role' => 'user', 'is_staff' => true]);
    $user->setRelation('role', (new App\Models\Role)->forceFill(['slug' => 'sysop']));
    expect($user->isStaff())->toBeFalse()
        ->and($user->isSysop())->toBeFalse()
        ->and($user->roleLevel())->toBe(1)
        ->and(PermissionService::roleForUser($user))->toBe('user')
        ->and(User::staff()->whereKey($user)->exists())->toBeFalse();
});

it('does not recognize role aliases', function (string $slug) {
    $user = (new User)->forceFill(['role' => $slug]);
    expect($user->resolveRoleIdentifier())->toBeNull()
        ->and($user->isStaff())->toBeFalse();
})->with(['staff', 'admin1', 'admin2', 'mod1', 'mod2', 'uploader1', 'uploader2', 'uploader3', 'user1', 'user2', 'user3', 'user4']);

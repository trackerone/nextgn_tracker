<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\PermissionService;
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

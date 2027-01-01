<?php

declare(strict_types=1);

use App\Support\Roles\RoleLevel;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

it('enforces role gates and middleware expectations', function (string $slug, int $expectedAdmin, int $expectedMod): void {
    $user = createUserWithRole($slug);

    // Ensure the user is email-verified
    $user->forceFill([
        'email_verified_at' => now(),
    ])->save();

    actingAs($user->refresh());

    get('/admin')->assertStatus($expectedAdmin);
    get(route('staff.torrents.moderation.index'))->assertStatus($expectedMod);
})->with([
    ['newbie',     403, 403],
    ['uploader',  403, 403],
    ['moderator',       403, 200],
    ['admin',     200, 200],
    ['sysop',      200, 200],
]);

it('calculates the correct level for users', function (string $slug, int $expectedLevel): void {
    $user = createUserWithRole($slug);

    expect(RoleLevel::levelForUser($user))->toBe($expectedLevel);
})->with([
    ['sysop',     12],
    ['admin',    10],
    ['moderator',       8],
    ['uploader',  5],
    ['newbie',     0],
]);

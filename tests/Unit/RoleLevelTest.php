<?php

declare(strict_types=1);

use App\Support\Roles\RoleLevel;

it('returns the expected level for known slugs', function (string $slug, int $level): void {
    expect(RoleLevel::forSlug($slug))->toBe($level);
})->with([
    ['sysop', 12],
    ['admin', 10],
    ['moderator', 8],
    ['uploader', 5],
    ['power_user', 2],
    ['user', 1],
    ['newbie', 0],
]);

it('returns the expected slug for known levels', function (int $level, string $slug): void {
    expect(RoleLevel::forLevel($level))->toBe($slug);
})->with([
    [12, 'sysop'],
    [10, 'admin'],
    [8, 'moderator'],
    [5, 'uploader'],
    [2, 'power_user'],
    [1, 'user'],
    [0, 'newbie'],
]);

it('returns null for unknown mappings', function (): void {
    expect(RoleLevel::forSlug('unknown'))->toBeNull()
        ->and(RoleLevel::forLevel(99))->toBeNull();
});

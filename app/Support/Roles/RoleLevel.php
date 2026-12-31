<?php

declare(strict_types=1);

namespace App\Support\Roles;

use App\Models\User;

final class RoleLevel
{
    public const SYSOP_LEVEL = 12;

    public const ADMIN_LEVEL = 10;

    public const MODERATOR_LEVEL = 8;

    public const UPLOADER_LEVEL = 5;

    public const USER_LEVEL = 1;

    public const LOWEST_LEVEL = 0;

    /**
     * @var array<string, int>
     */
    private const SLUG_TO_LEVEL = [
        'newbie' => 0,
        'user' => 1,
        'power_user' => 2,
        'uploader' => 5,
        'moderator' => 8,
        'admin' => 10,
        'sysop' => 12,
    ];

    private function __construct() {}

    public static function forSlug(?string $slug): ?int
    {
        if (! is_string($slug) || trim($slug) === '') {
            return null;
        }

        return self::SLUG_TO_LEVEL[$slug] ?? null;
    }

    public static function forLevel(int $level): ?string
    {
        return array_flip(self::SLUG_TO_LEVEL)[$level] ?? null;
    }

    public static function levelForUser(User $user): int
    {
        return self::forSlug($user->resolveRoleIdentifier()) ?? self::LOWEST_LEVEL;
    }

    public static function atLeast(User $user, int $minimumLevel): bool
    {
        return self::levelForUser($user) >= $minimumLevel;
    }
}

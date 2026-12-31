<?php

declare(strict_types=1);

namespace App\Services\Moderation;

use App\Models\User;

final class TorrentModerationDelegation
{
    /** @var array<string, string> */
    public const TASKS = [
        'view' => 'moderation.view',
        'approve' => 'moderation.approve',
        'reject' => 'moderation.reject',
    ];

    public static function canView(User $user): bool
    {
        return \App\Services\PermissionService::allow($user, self::TASKS['view']);
    }

    public static function canApprove(User $user): bool
    {
        return \App\Services\PermissionService::allow($user, self::TASKS['approve']);
    }

    public static function canReject(User $user): bool
    {
        return \App\Services\PermissionService::allow($user, self::TASKS['reject']);
    }
}

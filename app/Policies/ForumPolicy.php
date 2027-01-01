<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Forum;
use App\Models\User;
use App\Services\PermissionService;

final class ForumPolicy
{
    public function create(User $user): bool
    {
        return PermissionService::allow($user, 'forum.create');
    }

    public function startThread(User $user, Forum $forum): bool
    {
        return $forum->permits($user, true) && $user->hasVerifiedEmail() && PermissionService::allow($user, 'forum.post');
    }
}

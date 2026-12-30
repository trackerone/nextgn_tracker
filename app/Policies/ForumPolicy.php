<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Forum;
use App\Models\User;
use App\Support\Roles\RoleLevel;

final class ForumPolicy
{
    public function create(User $user): bool
    {
        return $user->hasLevelAtLeast(RoleLevel::MODERATOR_LEVEL);
    }

    public function startThread(User $user, Forum $forum): bool
    {
        return $user->hasVerifiedEmail();
    }
}

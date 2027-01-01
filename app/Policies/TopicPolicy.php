<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Topic;
use App\Models\User;
use App\Services\PermissionService;

class TopicPolicy
{
    public function view(?User $user, Topic $topic): bool
    {
        return PermissionService::allow($user, 'forum.access');
    }

    public function create(?User $user): bool
    {
        return $user !== null
            && $user->hasVerifiedEmail()
            && PermissionService::allow($user, 'forum.post');
    }

    public function update(User $user, Topic $topic): bool
    {
        return PermissionService::allow($user, 'forum.moderate')
            || (! $topic->is_locked && $user->getKey() === $topic->user_id
                && PermissionService::allow($user, 'forum.post'));
    }

    public function delete(User $user, Topic $topic): bool
    {
        return PermissionService::allow($user, 'forum.delete_topic');
    }

    public function lock(User $user, Topic $topic): bool
    {
        return PermissionService::allow($user, 'forum.lock_pin');
    }

    public function pin(User $user, Topic $topic): bool
    {
        return PermissionService::allow($user, 'forum.lock_pin');
    }
}

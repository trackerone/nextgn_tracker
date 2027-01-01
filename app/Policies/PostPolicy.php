<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Services\PermissionService;

class PostPolicy
{
    public function create(?User $user): bool
    {
        return $user !== null
            && $user->hasVerifiedEmail()
            && PermissionService::allow($user, 'forum.post');
    }

    public function update(User $user, Post $post): bool
    {
        return PermissionService::allow($user, 'forum.moderate')
            || ($user->getKey() === $post->user_id && PermissionService::allow($user, 'forum.post')
                && $post->topic instanceof Topic && ! $post->topic->is_locked);
    }

    public function delete(User $user, Post $post): bool
    {
        return $this->update($user, $post);
    }

    public function restore(User $user, Post $post): bool
    {
        return PermissionService::allow($user, 'forum.moderate');
    }
}

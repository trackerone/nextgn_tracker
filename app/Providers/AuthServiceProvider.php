<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Post;
use App\Models\Topic;
use App\Models\Torrent;
use App\Models\User;
use App\Policies\ConversationPolicy;
use App\Policies\MessagePolicy;
use App\Policies\PostPolicy;
use App\Policies\TopicPolicy;
use App\Policies\TorrentPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * @var array<class-string, class-string>
     */
    protected $policies = [
        Conversation::class => ConversationPolicy::class,
        Message::class => MessagePolicy::class,
        Topic::class => TopicPolicy::class,
        Torrent::class => TorrentPolicy::class,
        Post::class => PostPolicy::class,
    ];

    public function boot(): void
    {
        $this->registerPolicies();

        Gate::before(static fn (User $user): ?bool => $user->isBanned() || $user->isDisabled() ? false : null);
        foreach (['isAdmin' => 'admin.access', 'isModerator' => 'moderation.view', 'isUploader' => 'torrent.upload', 'isUser' => 'account.access', 'view-logs' => 'admin.logs'] as $ability => $key) {
            Gate::define($ability, static fn (User $user): bool => \App\Services\PermissionService::allow($user, $key));
        }
    }
}

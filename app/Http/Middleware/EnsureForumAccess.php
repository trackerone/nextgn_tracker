<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Forum;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class EnsureForumAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $viewer = $request->user();
        abort_unless($viewer instanceof User, 403);
        if ($request->routeIs('topics.index', 'forums.store')) {
            return $next($request);
        }

        $forum = $request->route('forum');
        $topic = $request->route('topic');
        $post = $request->route('post');
        if ($post instanceof Post) {
            $topic = Topic::query()->findOrFail($post->topic_id);
        }
        // The unscoped creation routes and legacy topics with NULL forum_id belong to General.
        abort_unless($forum instanceof Forum || $topic instanceof Topic || $request->routeIs('topics.create', 'topics.store'), 404);
        $id = $forum instanceof Forum ? $forum->id : ($topic->forum_id ?? null);
        $query = Forum::query()->readableBy($viewer);
        if ($id === null) {
            $query->where('name', 'General');
        } else {
            $query->whereKey($id);
        }

        if ($request->isMethodSafe()) {
            $current = $query->first();
            abort_if($current === null, 404);
            $canWrite = $current->permits($viewer, true);
            if ($request->routeIs('topics.create', 'forums.topics.create', 'posts.edit')) {
                abort_unless($canWrite, 403);
            }
            $request->attributes->set('forum_can_write', $canWrite);

            return $next($request);
        }

        // Recheck the current limits before validation and hold them through the mutation.
        return DB::transaction(static function () use ($query, $viewer, $request, $next): Response {
            $current = $query->lockForUpdate()->first();
            abort_if($current === null, 404);
            abort_unless($current->permits($viewer, true), 403);

            return $next($request);
        });
    }
}

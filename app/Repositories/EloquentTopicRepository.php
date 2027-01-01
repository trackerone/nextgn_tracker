<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\TopicRepositoryInterface;
use App\Models\Forum;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class EloquentTopicRepository implements TopicRepositoryInterface
{
    public function paginate(User $viewer, int $perPage = 50, ?int $forumId = null): LengthAwarePaginator
    {
        $visible = Forum::query()->readableBy($viewer);
        $generalVisible = (clone $visible)->where('name', 'General')->exists();

        return Topic::query()
            ->where(static function ($query) use ($visible, $generalVisible): void {
                $query->whereIn('forum_id', $visible->select('id'));
                if ($generalVisible) {
                    $query->orWhereNull('forum_id');
                }
            })
            ->when($forumId !== null, static fn ($query) => $query->where('forum_id', $forumId))
            ->select(['id', 'forum_id', 'user_id', 'slug', 'title', 'is_locked', 'is_pinned', 'created_at', 'updated_at'])
            ->with([
                'author:id,name,public_slug',
                'latestPost' => static fn ($query) => $query
                    ->select(['posts.id', 'posts.topic_id', 'posts.user_id', 'posts.created_at'])
                    ->with('author:id,name,public_slug'),
            ])
            ->withCount('posts')
            ->orderByDesc('is_pinned')
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    public function findById(int $id): ?Topic
    {
        return Topic::query()->find($id);
    }

    public function create(array $attributes): Topic
    {
        $topic = Topic::query()->create($attributes);

        return $this->loadSummaryRelations($topic);
    }

    public function update(Topic $topic, array $attributes): Topic
    {
        $topic->fill($attributes);
        $topic->save();

        return $this->loadSummaryRelations($topic);
    }

    private function loadSummaryRelations(Topic $topic): Topic
    {
        $topic->load([
            'author:id,name,public_slug',
            'latestPost' => static fn ($query) => $query
                ->select(['posts.id', 'posts.topic_id', 'posts.user_id', 'posts.created_at'])
                ->with('author:id,name,public_slug'),
        ]);
        $topic->loadCount('posts');

        return $topic;
    }
}

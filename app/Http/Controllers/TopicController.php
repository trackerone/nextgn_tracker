<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\PostRepositoryInterface;
use App\Contracts\TopicRepositoryInterface;
use App\Http\Requests\Forum\StoreTopicRequest;
use App\Models\Forum;
use App\Models\Topic;
use App\Services\MarkdownService;
use App\Services\TopicSlugService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TopicController extends Controller
{
    public function __construct(
        private readonly TopicRepositoryInterface $topics,
        private readonly PostRepositoryInterface $posts,
        private readonly TopicSlugService $slugService,
        private readonly MarkdownService $markdownService,
    ) {
        // Dependencies are injected via the constructor.
    }

    public function storeForum(Request $request): Response
    {
        $this->authorize('create', Forum::class);
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:100', 'unique:forums,name']]);
        $forum = Forum::query()->create($data);

        return redirect()->route('forums.show', $forum);
    }

    public function index(Request $request, ?Forum $forum = null): Response
    {
        $topics = $this->topics->paginate(perPage: 20, forumId: $forum?->getKey());

        if (! $request->expectsJson()) {
            return response()->view('forum.index', [
                'topics' => $topics,
                'forum' => $forum,
                'forums' => Forum::query()->orderBy('name')->get()->keyBy('id'),
            ]);
        }

        return response()->json($this->formatTopics($topics));
    }

    public function create(?Forum $forum = null): Response
    {
        if ($forum === null) {
            $this->authorize('create', Topic::class);
        } else {
            $this->authorize('startThread', $forum);
        }

        return response()->view('forum.create', ['forum' => $forum]);
    }

    public function show(Request $request, Topic $topic): Response
    {
        $this->authorize('view', $topic);

        $topic->load(['author:id,name,public_slug']);
        $topic->loadCount('posts');
        $posts = $this->posts->paginateForTopic($topic, perPage: 20);

        if (! $request->expectsJson()) {
            return response()->view('forum.show', ['topic' => $topic, 'posts' => $posts]);
        }

        return response()->json([
            'topic' => $topic,
            'posts' => $posts,
        ]);
    }

    public function store(StoreTopicRequest $request, ?Forum $forum = null): Response
    {
        if ($forum === null) {
            $this->authorize('create', Topic::class);
        } else {
            $this->authorize('startThread', $forum);
        }

        $user = $request->user();
        $data = $request->validated();
        $slug = $this->slugService->generate($data['title']);

        $topic = DB::transaction(function () use ($user, $data, $slug, $forum) {
            $topic = $this->topics->create([
                'user_id' => $user?->getKey(),
                'forum_id' => $forum?->getKey() ?? Forum::query()->where('name', 'General')->value('id'),
                'slug' => $slug,
                'title' => $data['title'],
            ]);

            $html = $this->markdownService->render($data['body_md']);

            $this->posts->createForTopic($topic, [
                'user_id' => $user?->getKey(),
                'body_md' => $data['body_md'],
                'body_html' => $html,
            ]);

            return $topic;
        });

        $topic->load(['author:id,name,public_slug', 'posts.author:id,name,public_slug']);

        if (! $request->expectsJson()) {
            return redirect()->route('topics.show', ['topic' => $topic->slug])->with('status', 'Topic created.');
        }

        return response()->json($topic, Response::HTTP_CREATED);
    }

    public function update(Request $request, Topic $topic): Response
    {
        $this->authorize('update', $topic);

        $validated = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:140'],
        ]);

        $updated = DB::transaction(function () use ($topic, $validated): Topic {
            // A moderator may have locked the topic since route binding.
            $current = Topic::query()->lockForUpdate()->findOrFail($topic->getKey());
            $this->authorize('update', $current);

            return $this->topics->update($current, ['title' => $validated['title']]);
        });

        if (! $request->expectsJson()) {
            return redirect()->route('topics.show', ['topic' => $updated->slug])->with('status', 'Topic updated.');
        }

        return response()->json($updated);
    }

    public function toggleLock(Request $request, Topic $topic): Response
    {
        $this->authorize('lock', $topic);

        $updated = $this->topics->update($topic, [
            'is_locked' => $topic->is_locked ? false : true,
        ]);

        if (! $request->expectsJson()) {
            return redirect()->route('topics.show', ['topic' => $updated->slug])->with('status', 'Topic updated.');
        }

        return response()->json($updated);
    }

    public function togglePin(Request $request, Topic $topic): Response
    {
        $this->authorize('pin', $topic);

        $updated = $this->topics->update($topic, [
            'is_pinned' => $topic->is_pinned ? false : true,
        ]);

        if (! $request->expectsJson()) {
            return redirect()->route('topics.show', ['topic' => $updated->slug])->with('status', 'Topic updated.');
        }

        return response()->json($updated);
    }

    public function destroy(Request $request, Topic $topic): Response
    {
        $this->authorize('delete', $topic);

        if ($topic->posts()->exists()) {
            if (! $request->expectsJson()) {
                return redirect()->route('topics.show', ['topic' => $topic->slug])->withErrors(['forum' => 'Topic must be empty before deletion.']);
            }

            return response()->json([
                'message' => 'Topic must be empty before deletion.',
            ], Response::HTTP_FORBIDDEN);
        }

        $topic->delete();

        if (! $request->expectsJson()) {
            return redirect()->route('topics.index')->with('status', 'Empty topic deleted.');
        }

        return response()->json([], Response::HTTP_NO_CONTENT);
    }

    /**
     * Format the topics paginator for a JSON response.
     */
    private function formatTopics(LengthAwarePaginator $paginator): array
    {
        return [
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }
}

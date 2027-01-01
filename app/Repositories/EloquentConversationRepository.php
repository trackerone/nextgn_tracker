<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\ConversationRepositoryInterface;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class EloquentConversationRepository implements ConversationRepositoryInterface
{
    public function paginateForUser(User $user, int $perPage = 50): LengthAwarePaginator
    {
        return Conversation::query()
            ->select(['id', 'user_a_id', 'user_b_id', 'last_message_at', 'created_at', 'updated_at'])
            ->visibleTo($user)
            ->with([
                'userA:id,name,public_slug',
                'userB:id,name,public_slug',
                'lastMessage' => static fn ($query) => $query
                    ->select([
                        'messages.id',
                        'messages.conversation_id',
                        'messages.sender_id',
                        'messages.body_md',
                        'messages.body_html',
                        'messages.read_at',
                        'messages.created_at',
                        'messages.updated_at',
                    ])
                    ->with('sender:id,name,public_slug'),
            ])
            ->withCount(['messages as unread_count' => static fn ($query) => $query->whereNull('read_at')->where('sender_id', '!=', $user->id)])
            ->orderByDesc('last_message_at')
            ->orderByDesc('updated_at')
            ->paginate($perPage);
    }

    public function startConversation(User $sender, User $recipient, array $attributes = []): Conversation
    {
        return DB::transaction(function () use ($sender, $recipient, $attributes): Conversation {
            $firstId = min((int) $sender->getKey(), (int) $recipient->getKey());
            $secondId = max((int) $sender->getKey(), (int) $recipient->getKey());

            $conversation = Conversation::query()
                ->where('user_a_id', $firstId)
                ->where('user_b_id', $secondId)
                ->lockForUpdate()
                ->first();

            if ($conversation === null) {
                $conversation = Conversation::query()->create(array_merge($attributes, [
                    'user_a_id' => $firstId,
                    'user_b_id' => $secondId,
                ]));
            }

            return $conversation->fresh([
                'userA:id,name,public_slug',
                'userB:id,name,public_slug',
                'lastMessage.sender:id,name,public_slug',
            ]);
        });
    }
}

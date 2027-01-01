<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\MessageRepositoryInterface;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class EloquentMessageRepository implements MessageRepositoryInterface
{
    public function sendMessage(Conversation $conversation, array $attributes): Message
    {
        return DB::transaction(function () use ($conversation, $attributes): Message {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $users = User::query()->whereIn('id', [$conversation->user_a_id, $conversation->user_b_id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $sender = $users->get((int) $attributes['sender_id']);
            abort_unless($sender instanceof User, 403);
            $recipient = $users->get($conversation->otherParticipantId((int) $sender->id));
            abort_unless($recipient instanceof User && Conversation::canDeliver($sender, $recipient, $conversation), 403);
            if ($recipient->role === User::ROLE_NEWBIE) {
                $conversation->setAttribute('staff_contact_id', $sender->id);
            }

            /** @var Message $message */
            $message = $conversation->messages()->create($attributes);

            $conversation->forceFill([
                'last_message_at' => $message->created_at,
            ])->save();

            /** @var Message $fresh */
            $fresh = $message->fresh(['sender:id,name,public_slug']);

            return $fresh;
        });
    }
}

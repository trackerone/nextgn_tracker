<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Notifications\PrivateMessageDigestNotification;
use App\Services\Operations\RuntimeJobGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendPrivateMessageDigestCommand extends Command
{
    protected $signature = 'pm:digest {frequency=daily : Frequency of the digest (daily or weekly)}';

    protected $description = 'Send a digest of unread private messages to users.';

    public function handle(RuntimeJobGate $runtimeJobGate): int
    {
        $frequency = (string) $this->argument('frequency');

        if (! $runtimeJobGate->canRun('notification.digest', ['frequency' => $frequency])) {
            $this->info('Notification digest skipped: runtime toggle is disabled.');

            return self::SUCCESS;
        }

        if (! in_array($frequency, ['daily', 'weekly'], true)) {
            $this->error('Frequency must be daily or weekly.');

            return self::FAILURE;
        }

        $since = $frequency === 'weekly' ? now()->subWeek() : now()->subDay();

        $sent = 0;
        $cursor = 0;
        $through = now();

        do {
            // Lock each bounded batch until the database queue and markers commit together.
            $count = DB::transaction(static function () use ($since, $through, $frequency, &$cursor, &$sent): int {
                $messages = Message::query()
                    ->where('id', '>', $cursor)
                    ->whereNull('digest_queued_at')
                    ->whereNull('read_at')
                    ->whereBetween('created_at', [$since, $through])
                    ->with(['conversation', 'sender'])
                    ->orderBy('id')->limit(200)->lockForUpdate()->get();
                if ($messages->isEmpty()) {
                    return 0;
                }

                $cursor = (int) $messages->max('id');
                $grouped = $messages->groupBy(static function (Message $message): int {
                    /** @var Conversation $conversation */
                    $conversation = $message->conversation;

                    return $conversation->otherParticipantId((int) $message->sender_id);
                });
                $users = User::query()->whereIn('id', $grouped->keys())
                    ->where('is_banned', false)->where('is_disabled', false)->get()->keyBy('id');

                foreach ($grouped as $recipientId => $items) {
                    $recipient = $users->get((int) $recipientId);
                    if ($recipient === null) {
                        continue;
                    }
                    $visible = Conversation::query()->visibleTo($recipient)
                        ->whereIn('id', $items->pluck('conversation_id'))->pluck('id')->all();
                    $items = $items->whereIn('conversation_id', $visible)->values();
                    if ($items->isEmpty()) {
                        continue;
                    }
                    $recipient->notify(new PrivateMessageDigestNotification($items, $frequency));
                    Message::query()->whereKey($items->pluck('id')->all())->toBase()->update(['digest_queued_at' => $through]);
                    $sent++;
                }

                return $messages->count();
            });
        } while ($count === 200);

        $this->info($sent === 0 ? 'No unread messages found.' : 'Digest notifications dispatched: '.$sent);

        return self::SUCCESS;
    }
}

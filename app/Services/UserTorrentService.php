<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Torrent;
use App\Models\User;
use App\Models\UserTorrent;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;

class UserTorrentService
{
    public function updateFromAnnounce(
        User $user,
        Torrent $torrent,
        int $uploaded,
        int $downloaded,
        ?string $event,
        CarbonInterface $announcedAt,
    ): UserTorrent {
        $identity = ['user_id' => $user->getKey(), 'torrent_id' => $torrent->getKey()];

        // Probe without a gap lock. The announce transaction serializes this
        // user, but a simultaneous grab can still create the unique pair.
        if (! UserTorrent::query()->where($identity)->exists()) {
            $fresh = new UserTorrent($identity + [
                'uploaded' => max(0, $uploaded),
                'downloaded' => max(0, $downloaded),
                'last_announce_at' => $announcedAt,
            ]);
            $fresh->setCreatedAt($announcedAt)->setUpdatedAt($announcedAt);

            try {
                $fresh->save();
                if ($event !== 'completed') {
                    return $fresh;
                }

                // The caller uses wasChanged to increment completions once.
                $fresh->completed_at = $announcedAt;
                $fresh->save();

                return $fresh;
            } catch (UniqueConstraintViolationException) {
                // A locking read sees the winning row even under REPEATABLE READ.
            }
        }

        $userTorrent = UserTorrent::query()->where($identity)->lockForUpdate()->firstOrFail();

        $userTorrent->fill([
            'uploaded' => max((int) ($userTorrent->uploaded ?? 0), $uploaded),
            'downloaded' => max((int) ($userTorrent->downloaded ?? 0), $downloaded),
            'last_announce_at' => $announcedAt,
        ]);

        if ($event === 'completed' && $userTorrent->completed_at === null) {
            $userTorrent->completed_at = $announcedAt;
        }

        $userTorrent->save();

        return $userTorrent;
    }

    public function recordGrab(User $user, Torrent $torrent, CarbonInterface $grabbedAt): UserTorrent
    {
        $userTorrent = UserTorrent::query()->firstOrNew([
            'user_id' => $user->getKey(),
            'torrent_id' => $torrent->getKey(),
        ]);

        if ($userTorrent->first_grab_at === null) {
            $userTorrent->first_grab_at = $grabbedAt;
        }

        $userTorrent->last_grab_at = $grabbedAt;
        $userTorrent->save();

        return $userTorrent;
    }
}

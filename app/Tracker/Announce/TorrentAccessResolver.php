<?php

declare(strict_types=1);

namespace App\Tracker\Announce;

use App\Contracts\TorrentRepositoryInterface;
use App\Models\Torrent;
use App\Models\User;
use Illuminate\Http\Request;

final class TorrentAccessResolver
{
    public function __construct(
        private readonly TorrentRepositoryInterface $torrents,
        private readonly AnnounceSecurityLogger $securityLogger,
        private readonly TwentyByteParamDecoder $decoder,
    ) {}

    public function resolve(Request $request, User $user, string $infoHashRaw): Torrent|AnnounceResult
    {
        $infoHash = $this->decoder->decode($infoHashRaw);
        if ($infoHash === null) {
            return AnnounceResult::failure(__('tracker.hash_length'));
        }

        $infoHashHex = bin2hex($infoHash);

        $torrent = $this->torrents->findByInfoHash(strtoupper($infoHashHex));

        if (! $torrent instanceof Torrent) {
            return AnnounceResult::failure(__('tracker.invalid_hash'));
        }

        if ($torrent->isBanned() && ! \App\Services\PermissionService::allow($user, 'torrent.banned_announce')) {
            $this->securityLogger->log(
                request: $request,
                user: $user,
                eventType: 'tracker.torrent_banned',
                severity: 'high',
                message: 'Announce attempted on banned torrent',
                context: ['torrent_id' => $torrent->getKey()],
            );

            return AnnounceResult::failure(__('tracker.banned_torrent'));
        }

        if ((! $torrent->isApproved() || ! $torrent->is_visible) && ! \App\Services\PermissionService::allow($user, 'torrent.hidden')) {
            return AnnounceResult::failure(__('tracker.unapproved'));
        }

        return $torrent;
    }

    public function canAccess(User $user, Torrent $torrent): bool
    {
        return (! $torrent->isBanned() || \App\Services\PermissionService::allow($user, 'torrent.banned_announce'))
            && ($torrent->isApproved() || \App\Services\PermissionService::allow($user, 'torrent.hidden'));
    }
}

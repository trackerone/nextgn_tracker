<?php

declare(strict_types=1);

namespace App\Tracker\Announce;

use App\Models\Peer;
use App\Models\Torrent;
use App\Services\Settings\TrackerRuntimeSettings;

final class AnnounceResponseBuilder
{
    public function __construct(private readonly TrackerRuntimeSettings $settings) {}

    public function successWithPeers(
        Torrent $torrent,
        string $excludingPeerId,
        int $numwant,
        string $requesterIp,
        bool $requesterIsSeeder,
        bool $compact = true,
    ): AnnounceResult {
        if ($numwant <= 0) {
            return $this->successWithoutPeers($torrent, $compact);
        }

        $ipv6 = str_contains($requesterIp, ':');
        $swarm = Peer::query()->where('torrent_id', $torrent->getKey());
        $query = (clone $swarm)
            ->where('peer_id', '!=', $excludingPeerId)
            ->where('last_announce_at', '>', now()->subMinutes(max(1, $this->settings->ghostTimeout())))
            ->where('ip', $ipv6 ? 'like' : 'not like', '%:%')
            ->whereBetween('port', [1, 65535]);

        if ($requesterIsSeeder) {
            $query->where('is_seeder', false);
        }

        $payload = $this->successWithoutPeers($torrent, $compact)->payload;
        $buffer = '';
        $peers = [];
        // Seek from a random position in the torrent index, then wrap once.
        $bounds = $swarm->toBase()->selectRaw('MIN(id) AS lo, MAX(id) AS hi')->first();
        if ($bounds === null || $bounds->lo === null) {
            return AnnounceResult::success($payload);
        }

        $pivot = random_int((int) $bounds->lo, (int) $bounds->hi);
        $query->orderBy('id');
        $selected = (clone $query)->where('id', '>=', $pivot)->limit($numwant)->get(['ip', 'port']);
        $remaining = $numwant - $selected->count();
        if ($remaining > 0 && $pivot > (int) $bounds->lo) {
            $selected = $selected->concat($query->where('id', '<', $pivot)->limit($remaining)->get(['ip', 'port']));
        }

        foreach ($selected->shuffle() as $peer) {
            $address = inet_pton((string) $peer->ip);
            if ($address === false || strlen($address) !== ($ipv6 ? 16 : 4)) {
                continue;
            }

            if ($compact) {
                $buffer .= $address.pack('n', (int) $peer->port);
            } else {
                $peers[] = ['ip' => $peer->ip, 'port' => (int) $peer->port];
            }
        }

        $payload[$compact && $ipv6 ? 'peers6' : 'peers'] = $compact ? $buffer : $peers;

        return AnnounceResult::success($payload);
    }

    public function successWithoutPeers(Torrent $torrent, bool $compact = true): AnnounceResult
    {
        return AnnounceResult::success([
            'complete' => (int) $torrent->seeders,
            'incomplete' => (int) $torrent->leechers,
            'interval' => $this->settings->announceInterval(),
            'peers' => $compact ? '' : [],
        ]);
    }
}

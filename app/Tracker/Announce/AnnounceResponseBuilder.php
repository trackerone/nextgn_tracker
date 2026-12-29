<?php

declare(strict_types=1);

namespace App\Tracker\Announce;

use App\Models\Peer;
use App\Models\Torrent;
use App\Services\Settings\TrackerRuntimeSettings;
use Illuminate\Database\MySqlConnection;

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
        if ($swarm->getConnection() instanceof MySqlConnection) {
            $swarm->forceIndex('peers_swarm_seek_idx');
        }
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
        $first = (clone $swarm)->orderBy('id')->value('id');
        $last = $swarm->orderByDesc('id')->value('id');
        if ($first === null || $last === null || $first > $last) {
            return AnnounceResult::success($payload);
        }

        $pivot = random_int((int) $first, (int) $last);
        $query->orderBy('id');
        $selected = (clone $query)->where('id', '>=', $pivot)->limit($numwant)->get(['ip', 'port']);
        $remaining = $numwant - $selected->count();
        if ($remaining > 0 && $pivot > (int) $first) {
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

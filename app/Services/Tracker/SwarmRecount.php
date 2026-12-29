<?php

declare(strict_types=1);

namespace App\Services\Tracker;

use App\Models\Peer;
use App\Models\Torrent;
use App\Services\Settings\TrackerRuntimeSettings;
use Illuminate\Database\MySqlConnection;

final class SwarmRecount
{
    public function __construct(private readonly TrackerRuntimeSettings $settings) {}

    /**
     * @param  list<Torrent>  $torrents
     */
    public function refresh(array $torrents): void
    {
        if ($torrents === []) {
            return;
        }

        $timeout = max(1, $this->settings->ghostTimeout());
        $now = now()->startOfSecond();
        $cutoff = $now->copy()->subMinutes($timeout);
        $ids = array_map(static fn (Torrent $torrent): int => (int) $torrent->getKey(), $torrents);
        $query = Peer::query()->whereIn('torrent_id', $ids)->where('last_announce_at', '>', $cutoff);
        if ($query->getConnection() instanceof MySqlConnection) {
            $query->forceIndex('peers_torrent_seeder_last_announce_idx');
        }

        $counts = $query->selectRaw('torrent_id, is_seeder, COUNT(*) AS total')
            ->groupBy('torrent_id', 'is_seeder')
            ->toBase()
            ->get();

        $totals = [];
        foreach ($counts as $row) {
            $totals[$row->torrent_id][$row->is_seeder ? 'seeders' : 'leechers'] = (int) $row->total;
        }

        foreach ($torrents as $torrent) {
            $id = $torrent->getKey();
            $torrent->forceFill([
                'seeders' => $totals[$id]['seeders'] ?? 0,
                'leechers' => $totals[$id]['leechers'] ?? 0,
                'swarm_cutoff' => $cutoff->getTimestamp(),
                'swarm_recounted_at' => $now->getTimestamp(),
                'swarm_timeout' => $timeout,
            ])->save();
        }
    }
}

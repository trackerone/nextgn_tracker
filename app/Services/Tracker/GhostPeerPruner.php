<?php

declare(strict_types=1);

namespace App\Services\Tracker;

use App\Contracts\TorrentRepositoryInterface;
use App\Models\Peer;
use App\Models\Torrent;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class GhostPeerPruner
{
    public function __construct(private readonly TorrentRepositoryInterface $torrents) {}

    /**
     * @return array{matched: int, deleted: int, affected_torrents: int}
     */
    public function prune(CarbonInterface $cutoff, bool $dryRun = false): array
    {
        $stale = Peer::query()->where('last_announce_at', '<=', $cutoff);
        if ($dryRun) {
            return [
                'matched' => (clone $stale)->count(),
                'deleted' => 0,
                'affected_torrents' => $stale->distinct()->count('torrent_id'),
            ];
        }

        $affected = [];
        $deleted = 0;
        do {
            $batch = DB::transaction(function () use ($stale): array {
                $rows = (clone $stale)->orderBy('last_announce_at')->orderBy('id')
                    ->limit(1000)->lockForUpdate()->get(['id', 'torrent_id']);
                if ($rows->isEmpty()) {
                    return [];
                }

                (clone $stale)->whereKey($rows->modelKeys())->delete();
                $ids = $rows->pluck('torrent_id')->unique()->all();
                foreach (Torrent::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get() as $torrent) {
                    $this->torrents->refreshPeerStats($torrent);
                }

                return ['count' => $rows->count(), 'ids' => $ids];
            }, 3);
            foreach ($batch['ids'] ?? [] as $id) {
                $affected[$id] = true;
            }
            $deleted += $batch['count'] ?? 0;
        } while (($batch['count'] ?? 0) === 1000);

        return ['matched' => $deleted, 'deleted' => $deleted, 'affected_torrents' => count($affected)];
    }
}

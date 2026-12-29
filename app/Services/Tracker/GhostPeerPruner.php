<?php

declare(strict_types=1);

namespace App\Services\Tracker;

use App\Models\Peer;
use App\Models\Torrent;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class GhostPeerPruner
{
    public function __construct(private readonly SwarmRecount $recount) {}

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
        $covered = [];
        $deleted = 0;
        do {
            $batch = DB::transaction(function () use ($stale, $covered, $cutoff): array {
                $rows = (clone $stale)->orderBy('last_announce_at')->orderBy('id')
                    ->limit(1000)->lockForUpdate()->get(['id', 'torrent_id']);
                if ($rows->isEmpty()) {
                    return [];
                }

                (clone $stale)->whereKey($rows->modelKeys())->delete();
                $ids = $rows->pluck('torrent_id')->unique()->all();
                // The first recount already excludes later batches of expired peers.
                // Only mark a swarm covered after its transaction has committed.
                $pending = array_diff_key(array_fill_keys($ids, true), $covered);
                $fresh = [];
                if ($pending !== []) {
                    $torrents = Torrent::query()->whereKey(array_keys($pending))->orderBy('id')->lockForUpdate()->get();
                    $this->recount->refresh(array_values($torrents->all()));
                    foreach ($torrents as $torrent) {
                        if ((int) $torrent->getAttribute('swarm_cutoff') >= $cutoff->getTimestamp()) {
                            $fresh[] = $torrent->getKey();
                        }
                    }
                }

                return ['count' => $rows->count(), 'ids' => $ids, 'covered' => $fresh];
            }, 3);
            foreach ($batch['ids'] ?? [] as $id) {
                $affected[$id] = true;
            }
            foreach ($batch['covered'] ?? [] as $id) {
                $covered[$id] = true;
            }
            $deleted += $batch['count'] ?? 0;
        } while (($batch['count'] ?? 0) === 1000);

        return ['matched' => $deleted, 'deleted' => $deleted, 'affected_torrents' => count($affected)];
    }
}

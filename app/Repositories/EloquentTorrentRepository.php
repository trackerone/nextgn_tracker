<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\TorrentRepositoryInterface;
use App\Models\Peer;
use App\Models\Torrent;
use App\Models\User;
use App\Services\Settings\TrackerRuntimeSettings;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class EloquentTorrentRepository implements TorrentRepositoryInterface
{
    public function __construct(private readonly TrackerRuntimeSettings $settings) {}

    public function paginateVisible(int $perPage = 50): LengthAwarePaginator
    {
        return Torrent::query()
            ->visible()
            ->latest()
            ->paginate($perPage);
    }

    public function findBySlug(string $slug): ?Torrent
    {
        return Torrent::query()
            ->where('slug', $slug)
            ->first();
    }

    public function findByInfoHash(string $infoHash): ?Torrent
    {
        return Torrent::query()
            ->where('info_hash', Str::upper($infoHash))
            ->first();
    }

    public function createForUser(User $user, array $attributes): Torrent
    {
        $payload = ['user_id' => $user->getKey()] + $attributes;

        return Torrent::query()->create($payload);
    }

    public function incrementStats(Torrent $torrent, array $stats): void
    {
        $allowedKeys = ['seeders', 'leechers', 'completed'];
        $updates = [];

        foreach ($stats as $key => $value) {
            if (! in_array($key, $allowedKeys, true)) {
                continue;
            }

            $increment = (int) $value;

            if ($increment === 0) {
                continue;
            }

            $updates[$key] = max(0, (int) $torrent->{$key} + $increment);
        }

        if ($updates === []) {
            return;
        }

        $torrent->forceFill($updates);
        $torrent->save();
    }

    public function refreshPeerStats(Torrent $torrent): void
    {
        $timeout = max(1, $this->settings->ghostTimeout());
        $now = now()->startOfSecond();
        $cutoff = $now->copy()->subMinutes($timeout);
        $counts = Peer::query()
            ->where('torrent_id', $torrent->getKey())
            ->where('last_announce_at', '>', $cutoff)
            ->selectRaw('is_seeder, COUNT(*) AS total')
            ->groupBy('is_seeder')
            ->toBase()
            ->get();

        $totals = ['seeders' => 0, 'leechers' => 0];
        foreach ($counts as $row) {
            $totals[$row->is_seeder ? 'seeders' : 'leechers'] = (int) $row->total;
        }

        $torrent->forceFill($totals + [
            'swarm_cutoff' => $cutoff->getTimestamp(),
            'swarm_recounted_at' => $now->getTimestamp(),
            'swarm_timeout' => $timeout,
        ])->save();
    }
}

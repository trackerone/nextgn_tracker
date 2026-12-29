<?php

declare(strict_types=1);

namespace App\Services\Tracker;

use App\Models\Torrent;
use App\Models\TorrentUserStat;
use App\Models\User;

final class SharedAnnounceBudget
{
    private const RATE = 268_435_456;

    private const WINDOW_LIMIT = 549_755_813_888;

    /** Called under the user lock, after the peer-specific integrity checks. */
    public function apply(User $user, Torrent $torrent, AnnounceIntegrityEvaluation $input): AnnounceIntegrityEvaluation
    {
        $key = ['user_id' => $user->getKey(), 'torrent_id' => $torrent->getKey()];
        $stats = TorrentUserStat::query()->firstOrCreate($key);
        $now = now()->getTimestamp();
        $raw = $stats->getAttribute('announce_budget');
        $state = is_string($raw) ? json_decode($raw, true, flags: JSON_THROW_ON_ERROR) : null;
        $last = $state['at'] ?? ($now - ($input->elapsedSeconds ?? 0));
        $refill = min(2048, max(0, $now - $last)) * self::RATE;
        if ($state === null && $input->elapsedSeconds === null) {
            $last = $now + 1;
            $refill = self::RATE;
        }
        $history = $state['history'] ?? [];
        foreach ($history as $time => $entry) {
            if ($time <= $now - 1800) {
                unset($history[$time]);
            }
        }

        $reasons = $input->reasons;
        $credit = [];
        $remaining = [];
        foreach (['upload' => $input->uploadedDelta, 'download' => $input->downloadedDelta] as $direction => $delta) {
            $available = min(self::WINDOW_LIMIT, ($state['remaining'][$direction] ?? 0) + $refill);
            $limit = min(
                $available,
                self::WINDOW_LIMIT - array_sum(array_column($history, $direction)),
                min(2048, $input->elapsedSeconds ?? 0) * self::RATE,
            );
            $credit[$direction] = $delta > $limit ? 0 : $delta;
            if ($delta > $limit) {
                $reasons[] = $direction.'ed_implausible';
            }
            $remaining[$direction] = $available - $credit[$direction];
        }

        if (array_sum($credit) > 0) {
            foreach ($credit as $direction => $bytes) {
                $history[$now][$direction] = ($history[$now][$direction] ?? 0) + $bytes;
            }
        }

        $stats->setAttribute('announce_budget', json_encode([
            'at' => max($now, $last), 'remaining' => $remaining, 'history' => $history,
        ], JSON_THROW_ON_ERROR));
        $stats->save();

        return new AnnounceIntegrityEvaluation(
            $credit['upload'], $credit['download'], $input->isCompletionTransition,
            $reasons, $input->elapsedSeconds, $input->maxUploadedDelta, $input->maxDownloadedDelta,
        );
    }
}

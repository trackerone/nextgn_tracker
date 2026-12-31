<?php

declare(strict_types=1);

namespace App\Tracker\Announce;

use App\Contracts\TorrentRepositoryInterface;
use App\Models\Peer;
use App\Models\Torrent;
use App\Models\User;
use App\Services\Hnr\HnrService;
use App\Services\Settings\TrackerRuntimeSettings;
use App\Services\Tracker\AnnounceCreditPolicy;
use App\Services\Tracker\AnnounceIntegrityEvaluation;
use App\Services\Tracker\DownloadEligibilityPolicy;
use App\Services\Tracker\SharedAnnounceBudget;
use App\Services\Tracker\UserRatioStatsRecorder;
use App\Services\UserTorrentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class PeerEventProcessor
{
    public function __construct(
        private readonly TrackerRuntimeSettings $settings,
        private readonly UserTorrentService $userTorrents,
        private readonly TorrentRepositoryInterface $torrents,
        private readonly AnnounceSecurityLogger $securityLogger,
        private readonly AnnounceResponseBuilder $responseBuilder,
        private readonly TwentyByteParamDecoder $decoder,
        private readonly UserRatioStatsRecorder $ratioStatsRecorder,
        private readonly AnnounceCreditPolicy $creditPolicy,
        private readonly SharedAnnounceBudget $budget,
        private readonly HnrService $hnr,
        private readonly DownloadEligibilityPolicy $downloadEligibility,
    ) {}

    public function process(Request $request, User $user, Torrent $torrent, AnnounceRequestData $data): AnnounceResult
    {
        $peerId = $this->decoder->decode($data->peerId);
        if ($peerId === null) {
            return AnnounceResult::failure(__('tracker.invalid_peer_id'));
        }

        $hnrRestricted = $data->event !== 'stopped' && $this->hnr->restricted($user);
        $hnrRecovery = $hnrRestricted && $this->hnr->recovering($user, $torrent);
        if ($data->left > 0 && $hnrRestricted && ! $hnrRecovery) {
            return AnnounceResult::failure(__('tracker.hnr_restricted'));
        }

        $ip = (string) ($data->ip ?? $request->ip() ?? '0.0.0.0');
        $process = function () use ($request, $user, $torrent, $data, $peerId, $ip, $hnrRecovery): array {
            // Serialize initial announces on a row that exists even before the peer does.
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail(['id']);
            $cutoff = now()->subMinutes(max(1, $this->settings->ghostTimeout()));
            // Fetch the exact identity (even if stale) and at most four other
            // live slots for this user. Never count or load the entire swarm.
            $slots = Peer::query()
                ->where('torrent_id', $torrent->getKey())
                ->where('user_id', $user->getKey())
                ->where(function (Builder $query) use ($peerId, $cutoff, $data): void {
                    $query->where('peer_id', $peerId);
                    if ($data->event !== 'stopped') {
                        $query->orWhere('last_announce_at', '>', $cutoff);
                    }
                })
                ->orderByRaw('CASE WHEN peer_id = ? THEN 0 ELSE 1 END', [$peerId])
                ->limit(5)
                ->lockForUpdate()
                ->get();
            $oldPeer = $slots->first(static fn (Peer $peer): bool => $peer->peer_id === $peerId);
            $live = $oldPeer?->last_announce_at?->gt($cutoff) === true;
            if ($data->event !== 'stopped' && $data->left > 0 && (! $live || $oldPeer->is_seeder)
                && ! \App\Services\PermissionService::allow($user, 'ratio.exempt') && ! $hnrRecovery
                && ! $this->downloadEligibility->checkRatio($user, $torrent)['allowed']) {
                return ['ratio_denied' => true];
            }

            if ($data->event !== 'stopped' && ! $live) {
                if ($slots->count() - (int) ($oldPeer !== null) >= 4) {
                    return ['peer_limit' => true];
                }
            }

            $integrity = $this->creditPolicy->evaluate($oldPeer, $data, $torrent);
            $integrity = $this->budget->apply($user, $torrent, $integrity);
            $this->hnr->record($user, $torrent, $data, $integrity, $oldPeer);

            if ($data->event === null && $this->shouldShortCircuitDuplicateAnnounce($ip, $data, $oldPeer)) {
                $this->securityLogger->log(
                    request: $request,
                    user: $user,
                    eventType: 'tracker.rate_limited',
                    severity: 'medium',
                    message: 'Rate limit violation during announce',
                    context: ['torrent_id' => $torrent->getKey()],
                );

                $oldPeer?->forceFill(['last_announce_at' => now()])->save();

                return ['short_circuit' => true];
            }

            $previous = $oldPeer;
            if ($oldPeer instanceof Peer) {
                $previous = clone $oldPeer;
            }

            $this->persistPeerState($ip, $user, $torrent, $data, $peerId, $oldPeer);

            // Acquire any required torrent lock before child inserts take shared FK locks.
            $counted = $this->updateCounts($torrent, $previous, $data);

            if ($this->persistUserTorrentState($user, $torrent, $data)) {
                $torrent->increment('completed');
            }

            $this->ratioStatsRecorder->record($user, $torrent, $integrity);

            return [
                'torrent' => $counted,
                'short_circuit' => false,
                'integrity' => $integrity,
                'old_peer' => $previous,
            ];
        };

        try {
            $result = DB::transaction($process, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $identityConflict = str_contains($exception->getMessage(), 'peers_torrent_id_user_id_peer_id_unique')
                || str_contains($exception->getMessage(), 'peers.torrent_id, peers.user_id, peers.peer_id');

            if (! $identityConflict) {
                throw $exception;
            }

            // Re-read the winner and recompute credit after a full rollback.
            $result = DB::transaction($process);
        }

        if (isset($result['ratio_denied'])) {
            return AnnounceResult::failure(__('tracker.ratio_too_low'));
        }

        if (isset($result['peer_limit'])) {
            return AnnounceResult::failure('Too many active peers for this torrent.');
        }

        if (($result['short_circuit'] ?? false) === true) {
            return $this->responseBuilder->successWithoutPeers($torrent, $data->compact);
        }

        /** @var AnnounceIntegrityEvaluation $integrity */
        $integrity = $result['integrity'];
        /** @var Peer|null $oldPeer */
        $oldPeer = $result['old_peer'];

        $this->logIntegrityEvents($request, $user, $torrent, $peerId, $oldPeer, $data, $integrity);

        return $this->responseBuilder->successWithPeers(
            $result['torrent'],
            $peerId,
            $data->event === 'stopped' ? 0 : $data->numwant,
            $ip,
            $data->left === 0 || $data->event === 'paused',
            $data->compact,
        );
    }

    private function updateCounts(Torrent $torrent, ?Peer $previous, AnnounceRequestData $data): Torrent
    {
        $timeout = max(1, $this->settings->ghostTimeout());
        $now = now()->startOfSecond();
        $cutoff = $now->copy()->subMinutes($timeout);
        $empty = $data->event === 'stopped' || $data->numwant <= 0;
        $after = $data->event === 'stopped' ? null : $data->left === 0;
        $last = $previous?->last_announce_at?->getTimestamp();

        // A live peer staying in the same role needs no exclusive torrent lock.
        if (
            $last !== null && $last > $cutoff->getTimestamp() && $previous->is_seeder === $after
            && $this->canAdvance($torrent, $timeout, $now->getTimestamp())
            && ($empty || ! $this->expiredSince($torrent, $cutoff)->exists())
        ) {
            return $torrent;
        }

        $locked = Torrent::query()->whereKey($torrent->getKey())->lockForUpdate()->firstOrFail();
        $valid = $this->canAdvance($locked, $timeout, $now->getTimestamp());
        if (! $valid && ! $empty) {
            $this->torrents->refreshPeerStats($locked);

            return $locked;
        }

        // The announcing row has already moved or been deleted. Account for it
        // relative to the previous snapshot, separately from all other expiries.
        $from = $valid ? (int) $locked->getAttribute('swarm_cutoff') : $cutoff->getTimestamp();
        $before = $last !== null && $last > $from ? (bool) $previous->is_seeder : null;
        $expired = ['seeders' => 0, 'leechers' => 0];
        if (! $empty) {
            foreach ($this->expiredSince($locked, $cutoff)->selectRaw('is_seeder, COUNT(*) AS total')->groupBy('is_seeder')->toBase()->get() as $row) {
                $expired[$row->is_seeder ? 'seeders' : 'leechers'] = (int) $row->total;
            }
            $locked->setAttribute('swarm_cutoff', $cutoff->getTimestamp());
        } elseif (! $valid) {
            $locked->setAttribute('swarm_cutoff', null);
        }

        foreach (['seeders' => true, 'leechers' => false] as $column => $seeder) {
            $delta = (int) ($after === $seeder) - (int) ($before === $seeder);
            $current = (int) $locked->getAttribute($column);
            $locked->setAttribute($column, max(0, $current + $delta - $expired[$column]));
        }
        if ($locked->isDirty()) {
            $locked->save();
        }

        return $locked;
    }

    private function canAdvance(Torrent $torrent, int $timeout, int $now): bool
    {
        $snapshot = $torrent->getAttribute('swarm_cutoff');

        return $snapshot !== null && (int) $snapshot <= $now - $timeout * 60
            && (int) $torrent->getAttribute('swarm_timeout') === $timeout
            && (int) $torrent->getAttribute('swarm_recounted_at') > $now - 900;
    }

    /** @return Builder<Peer> */
    private function expiredSince(Torrent $torrent, Carbon $cutoff): Builder
    {
        return Peer::query()->where('torrent_id', $torrent->getKey())
            ->where('last_announce_at', '>', Carbon::createFromTimestamp((int) $torrent->getAttribute('swarm_cutoff'), $cutoff->getTimezone()))
            ->where('last_announce_at', '<=', $cutoff);
    }

    private function persistPeerState(string $ip, User $user, Torrent $torrent, AnnounceRequestData $data, string $peerId, ?Peer $existingPeer): void
    {
        $now = now();
        if ($data->event === 'stopped') {
            Peer::query()
                ->where('torrent_id', $torrent->getKey())
                ->where('user_id', $user->getKey())
                ->where('peer_id', $peerId)
                ->delete();

            return;
        }

        $existingUploaded = $existingPeer instanceof Peer ? (int) $existingPeer->uploaded : 0;
        $existingDownloaded = $existingPeer instanceof Peer ? (int) $existingPeer->downloaded : 0;

        $peer = $existingPeer ?? new Peer([
            'torrent_id' => $torrent->getKey(),
            'user_id' => $user->getKey(),
            'peer_id' => $peerId,
        ]);

        $peer->user_id = $user->getKey();
        $peer->ip = $ip;
        $peer->port = $data->port;
        $peer->uploaded = max($existingUploaded, $data->uploaded);
        $peer->downloaded = max($existingDownloaded, $data->downloaded);
        $peer->left = $data->left;
        $peer->is_seeder = $data->left === 0;
        $peer->last_announce_at = $now;
        $peer->save();
    }

    private function persistUserTorrentState(User $user, Torrent $torrent, AnnounceRequestData $data): bool
    {
        $now = now();

        $userTorrent = $this->userTorrents->updateFromAnnounce(
            $user,
            $torrent,
            $data->uploaded,
            $data->downloaded,
            $data->event,
            $now,
        );

        return $data->event === 'completed' && $userTorrent->wasChanged('completed_at');
    }

    private function shouldShortCircuitDuplicateAnnounce(string $ip, AnnounceRequestData $data, ?Peer $peer): bool
    {
        $minimum = max(0, (int) config('tracker.announce_min_interval_seconds'));
        if ($peer?->last_announce_at === null || $peer->last_announce_at->getTimestamp() + $minimum <= now()->getTimestamp()) {
            return false;
        }

        return (int) $peer->port === $data->port
            && (int) $peer->uploaded === $data->uploaded
            && (int) $peer->downloaded === $data->downloaded
            && (int) $peer->left === $data->left
            && (string) $peer->ip === $ip;
    }

    private function logIntegrityEvents(
        Request $request,
        User $user,
        Torrent $torrent,
        string $peerId,
        ?Peer $oldPeer,
        AnnounceRequestData $newState,
        AnnounceIntegrityEvaluation $integrity,
    ): void {
        if (! $integrity->isSuspicious()) {
            return;
        }

        $context = [
            'user_id' => $user->getKey(),
            'torrent_id' => $torrent->getKey(),
            'peer_id' => bin2hex($peerId),
            'old_uploaded' => $oldPeer instanceof Peer ? (int) $oldPeer->uploaded : null,
            'new_uploaded' => $newState->uploaded,
            'old_downloaded' => $oldPeer instanceof Peer ? (int) $oldPeer->downloaded : null,
            'new_downloaded' => $newState->downloaded,
            'old_left' => $oldPeer instanceof Peer ? (int) $oldPeer->left : null,
            'new_left' => $newState->left,
            'reasons' => $integrity->reasons,
            'elapsed_seconds' => $integrity->elapsedSeconds,
            'max_uploaded_delta' => $integrity->maxUploadedDelta,
            'max_downloaded_delta' => $integrity->maxDownloadedDelta,
            'credited_uploaded_delta' => $integrity->uploadedDelta,
            'credited_downloaded_delta' => $integrity->downloadedDelta,
        ];

        $this->securityLogger->log(
            request: $request,
            user: $user,
            eventType: 'tracker.announce.suspicious_delta',
            severity: 'medium',
            message: 'Suspicious announce delta detected.',
            context: $context,
        );

        if ($integrity->hasReason('completion_rollback')) {
            $this->securityLogger->log(
                request: $request,
                user: $user,
                eventType: 'tracker.announce.completion_rollback',
                severity: 'medium',
                message: 'Completion rollback detected during announce.',
                context: $context,
            );
        }
    }
}

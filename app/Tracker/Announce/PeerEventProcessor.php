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
use App\Services\Tracker\UserRatioStatsRecorder;
use App\Services\UserTorrentService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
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

        // Existing torrents may continue to seed/stop even when their ratio falls.
        // New leech starts obey the same Sysop-configured policy as .torrent downloads.
        if ($data->event === 'started' && $data->left > 0 && ! $user->isStaff() && ! $hnrRecovery) {
            $eligibility = $this->downloadEligibility->checkRatio($user, $torrent);

            if (! $eligibility['allowed']) {
                return AnnounceResult::failure(__('tracker.ratio_too_low'));
            }
        }

        $process = function () use ($request, $user, $torrent, $data, $peerId): array {
            // Serialize initial announces on a row that exists even before the peer does.
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail(['id']);
            $oldPeer = Peer::query()
                ->where('torrent_id', $torrent->getKey())
                ->where('user_id', $user->getKey())
                ->where('peer_id', $peerId)
                ->lockForUpdate()
                ->first();

            $integrity = $this->creditPolicy->evaluate($oldPeer, $data, $torrent);
            $this->hnr->record($user, $torrent, $data, $integrity, $oldPeer);

            if ($data->event === null && $this->shouldShortCircuitDuplicateAnnounce($request, $data, $oldPeer)) {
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

            $this->persistPeerState($request, $user, $torrent, $data, $peerId, $oldPeer);

            if ($this->persistUserTorrentState($user, $torrent, $data)) {
                $torrent->increment('completed');
            }

            $this->ratioStatsRecorder->record($user, $torrent, $integrity);

            $locked = Torrent::query()->whereKey($torrent->getKey())->lockForUpdate()->firstOrFail();
            if ($data->event === 'stopped' || $data->numwant <= 0) {
                $this->updateCachedCounts($locked, $previous, $data);
            } else {
                $this->torrents->refreshPeerStats($locked);
            }

            return [
                'torrent' => $locked,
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
            (string) ($data->ip ?? $request->ip() ?? '0.0.0.0'),
            $data->left === 0,
            $data->compact,
        );
    }

    private function updateCachedCounts(Torrent $torrent, ?Peer $previous, AnnounceRequestData $data): void
    {
        $cutoff = now()->subMinutes(max(1, $this->settings->ghostTimeout()));
        $before = $previous?->last_announce_at?->gt($cutoff) ? (bool) $previous->is_seeder : null;
        $after = $data->event === 'stopped' ? null : $data->left === 0;
        if ($before === $after) {
            return;
        }

        foreach (['seeders' => true, 'leechers' => false] as $column => $seeder) {
            $delta = (int) ($after === $seeder) - (int) ($before === $seeder);
            $current = (int) $torrent->getAttribute($column);
            $torrent->setAttribute($column, max(0, $current + $delta));
        }

        $torrent->save();
    }

    private function persistPeerState(Request $request, User $user, Torrent $torrent, AnnounceRequestData $data, string $peerId, ?Peer $existingPeer): void
    {
        $now = now();
        $ip = (string) ($data->ip ?? $request->ip() ?? '0.0.0.0');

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

    private function shouldShortCircuitDuplicateAnnounce(Request $request, AnnounceRequestData $data, ?Peer $peer): bool
    {
        $minimum = max(0, (int) config('tracker.announce_min_interval_seconds'));
        if ($peer?->last_announce_at === null || $peer->last_announce_at->getTimestamp() + $minimum <= now()->getTimestamp()) {
            return false;
        }

        $ip = (string) ($data->ip ?? $request->ip() ?? '0.0.0.0');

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

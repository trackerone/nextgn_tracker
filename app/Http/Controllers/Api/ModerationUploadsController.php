<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\Torrents\PublishTorrentAction;
use App\Actions\Torrents\RejectTorrentAction;
use App\Enums\TorrentStatus;
use App\Exceptions\InvalidTorrentStatusTransitionException;
use App\Exceptions\UnverifiedTorrentSubtitleMetadataException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApiModerateTorrentRequest;
use App\Http\Requests\ModerationUploadsIndexRequest;
use App\Http\Resources\ModerationTorrentResource;
use App\Http\Resources\TorrentStatusResource;
use App\Models\SecurityAuditLog;
use App\Models\Torrent;
use App\Models\User;
use App\Services\Logging\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ModerationUploadsController extends Controller
{
    public function __construct(
        private readonly PublishTorrentAction $publishTorrentAction,
        private readonly RejectTorrentAction $rejectTorrentAction,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(ModerationUploadsIndexRequest $request): JsonResponse
    {
        $this->authorize('viewModerationListings', Torrent::class);

        $status = (string) ($request->validated('status') ?? TorrentStatus::Pending->value);

        // Delegated members may inspect pending uploads only, not the wider
        // staff moderation history that this endpoint can otherwise query.
        abort_if(! \App\Services\PermissionService::allow($request->user(), 'torrent.hidden') && $status !== TorrentStatus::Pending->value, 403);

        $query = Torrent::query()
            ->select([
                'id',
                'user_id',
                'slug',
                'name',
                'status',
                'type',
                'source',
                'resolution',
                'imdb_id',
                'tmdb_id',
                'nfo_text',
                'created_at',
            ])
            ->with([
                'uploader:id,name',
                'metadata:id,torrent_id,title,year,type,resolution,source,release_group,language,audio_language,subtitle_language,subtitles,imdb_id,tmdb_id,nfo,raw_payload',
            ])
            ->latest('created_at');

        if ($status !== '') {
            $query->where('status', $status);
        }

        /** @var EloquentCollection<int, Torrent> $uploads */
        $uploads = $query->get();

        return response()->json([
            'data' => ModerationTorrentResource::collection($uploads)->resolve(),
        ]);
    }

    public function approve(Request $request, Torrent $torrent): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        try {
            $this->authorize('publish', $torrent);
        } catch (AuthorizationException $exception) {
            SecurityAuditLog::logAndWarn($user, 'torrent.moderation.unauthorized', [
                'route' => (string) ($request->route()?->getName() ?? ''),
                'torrent' => (string) $torrent->getKey(),
            ]);

            throw $exception;
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $this->publishTorrentAction->execute($torrent, $user, $request->boolean('confirm_release_subtitles'));
        } catch (UnverifiedTorrentSubtitleMetadataException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        } catch (InvalidTorrentStatusTransitionException) {
            SecurityAuditLog::logAndWarn($user, 'torrent.moderation.invalid_transition', [
                'torrent_id' => $torrent->getKey(),
                'action' => 'approve',
                'current_status' => $torrent->status->value,
            ]);

            return response()->json(['message' => 'Invalid status transition.'], 422);
        }

        $this->auditLogger->log('torrent.approved', $torrent, [
            'moderated_by' => $user->id,
        ]);

        return response()->json([
            'data' => (new TorrentStatusResource($torrent))->resolve(),
        ]);
    }

    public function reject(ApiModerateTorrentRequest $request, Torrent $torrent): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        try {
            $this->authorize('reject', $torrent);
        } catch (AuthorizationException $exception) {
            SecurityAuditLog::logAndWarn($user, 'torrent.moderation.unauthorized', [
                'route' => (string) ($request->route()?->getName() ?? ''),
                'torrent' => (string) $torrent->getKey(),
            ]);

            throw $exception;
        }

        /** @var User $user */
        $user = $request->user();

        $data = $request->validated();

        try {
            $this->rejectTorrentAction->execute($torrent, $user, $data['reason'] ?? null);
        } catch (InvalidTorrentStatusTransitionException) {
            SecurityAuditLog::logAndWarn($user, 'torrent.moderation.invalid_transition', [
                'torrent_id' => $torrent->getKey(),
                'action' => 'reject',
                'current_status' => $torrent->status->value,
            ]);

            return response()->json(['message' => 'Invalid status transition.'], 422);
        }

        $this->auditLogger->log('torrent.rejected', $torrent, [
            'moderated_by' => $user->id,
            'reason' => $data['reason'] ?? null,
        ]);

        return response()->json([
            'data' => (new TorrentStatusResource($torrent))->resolve(),
        ]);
    }
}

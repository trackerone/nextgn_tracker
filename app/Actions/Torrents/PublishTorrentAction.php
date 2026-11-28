<?php

declare(strict_types=1);

namespace App\Actions\Torrents;

use App\Enums\TorrentStatus;
use App\Exceptions\InvalidTorrentStatusTransitionException;
use App\Exceptions\UnverifiedTorrentSubtitleMetadataException;
use App\Jobs\EnrichTorrentExternalMetadata;
use App\Jobs\MatchTorrentWatchPresets;
use App\Models\Torrent;
use App\Models\User;
use App\Services\Metadata\ExternalMetadataConfig;
use App\Support\Languages\SubtitleLanguageMatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

final class PublishTorrentAction
{
    public function __construct(
        private readonly ExternalMetadataConfig $metadataConfig,
    ) {}

    public function execute(Torrent $torrent, User $moderator, bool $confirmDanishSubtitles = false): Torrent
    {
        if (! $torrent->status->isModeratable()) {
            throw InvalidTorrentStatusTransitionException::fromStatus(
                $torrent->status->value,
                TorrentStatus::Published->value,
            );
        }

        // DKSUBS is a review cue, never permission to silently alter a
        // published torrent's metadata or invent subtitles during RSS reads.
        if (SubtitleLanguageMatcher::hasDanishMarker((string) $torrent->name)) {
            $metadata = $torrent->metadata()->first();
            $primary = (string) ($metadata?->subtitle_language ?? '');
            $subtitles = (string) ($metadata?->subtitles ?? '');

            if (! SubtitleLanguageMatcher::matches('da', $primary.','.$subtitles)) {
                if (trim($primary) !== '' || trim($subtitles) !== '') {
                    throw new UnverifiedTorrentSubtitleMetadataException(
                        'The release name says DKSUBS but the registered subtitle metadata does not include Danish. Resolve the conflict before approving.'
                    );
                }

                if (! $confirmDanishSubtitles) {
                    throw new UnverifiedTorrentSubtitleMetadataException(
                        'The release name says DKSUBS but subtitle metadata is empty. Verify Danish subtitles and explicitly confirm before approving.'
                    );
                }

                // Authorized moderator explicitly verified the subtitle claim.
                // Persist a canonical value before publishing and notifying.
                $torrent->metadata()->updateOrCreate([], ['subtitles' => 'da']);
            }
        }

        $now = Carbon::now();

        $attributes = [
            'status' => TorrentStatus::Published,
            'is_approved' => true,
            'moderated_by' => $moderator->id,
            'moderated_at' => $now,
        ];

        if ($torrent->published_at === null) {
            $attributes['published_at'] = $now;
        }

        $torrent->forceFill($attributes)->save();

        try {
            // Matching runs after the publish transaction commits, using
            // current visibility, metadata and member eligibility.
            MatchTorrentWatchPresets::dispatch((int) $torrent->id)->afterCommit();
        } catch (\Throwable $exception) {
            Log::warning('Publish succeeded but watch matching dispatch failed.', [
                'torrent_id' => $torrent->id,
                'exception' => $exception::class,
            ]);
        }

        if ($this->metadataConfig->enrichmentEnabled() && $this->metadataConfig->autoOnPublishEnabled()) {
            try {
                EnrichTorrentExternalMetadata::dispatch((int) $torrent->id);
            } catch (\Throwable $exception) {
                Log::warning('Publish succeeded but metadata enrichment dispatch failed.', [
                    'torrent_id' => $torrent->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $torrent;
    }
}

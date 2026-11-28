<?php

declare(strict_types=1);

namespace App\Actions\Torrents;

use App\Enums\TorrentStatus;
use App\Exceptions\InvalidTorrentStatusTransitionException;
use App\Exceptions\UnverifiedTorrentSubtitleMetadataException;
use App\Http\Resources\Support\TorrentMetadataView;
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

    public function execute(Torrent $torrent, User $moderator, bool $confirmReleaseSubtitles = false): Torrent
    {
        if (! $torrent->status->isModeratable()) {
            throw InvalidTorrentStatusTransitionException::fromStatus(
                $torrent->status->value,
                TorrentStatus::Published->value,
            );
        }

        // Filename markers are hints. Publication requires canonical metadata
        // and never silently invents language labels during RSS or Browse.
        $advertised = SubtitleLanguageMatcher::releaseCodes((string) $torrent->name);
        $hasGroupMarker = SubtitleLanguageMatcher::hasUnspecifiedGroupMarker((string) $torrent->name);

        if ($advertised !== [] || $hasGroupMarker) {
            $metadata = TorrentMetadataView::forTorrent($torrent);
            $primary = (string) ($metadata['subtitle_language'] ?? '');
            $subtitles = (string) ($metadata['subtitles'] ?? '');
            $recorded = SubtitleLanguageMatcher::codes($primary.','.$subtitles);
            $declaredLanguages = array_values(array_diff($recorded, ['none', 'unspecified', 'unknown', 'n/a', 'na']));
            $missing = array_values(array_diff($advertised, $recorded));

            if ($hasGroupMarker && $declaredLanguages === []) {
                throw new UnverifiedTorrentSubtitleMetadataException(
                    'The release name advertises NORDICSUBS, SCANDISUBS or MULTISUBS without a specific recorded language list. Correct the metadata before approving.'
                );
            }

            if ($missing !== []) {
                if ($recorded !== []) {
                    throw new UnverifiedTorrentSubtitleMetadataException(
                        'The release name advertises subtitle languages absent from the recorded metadata: '.implode(', ', $missing).'. Correct the metadata before approving.'
                    );
                }

                if (! $confirmReleaseSubtitles) {
                    throw new UnverifiedTorrentSubtitleMetadataException(
                        'The release name advertises subtitles ('.implode(', ', $advertised).') but subtitle metadata is empty. Verify all listed languages and explicitly confirm before approving.'
                    );
                }

                // Moderator verified every language advertised in the filename.
                $torrent->metadata()->updateOrCreate([], ['subtitles' => implode(', ', $advertised)]);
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

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdatePublishedTorrentMetadataRequest;
use App\Http\Resources\Support\TorrentMetadataView;
use App\Jobs\MatchTorrentWatchPresets;
use App\Models\Torrent;
use App\Services\Logging\AuditLogger;
use App\Services\PermissionService;
use App\Support\Languages\SubtitleLanguageMatcher;
use App\Support\Torrents\TorrentMediaTypes;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PublishedTorrentMetadataController extends Controller
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function edit(Request $request, Torrent $torrent): View
    {
        $this->assertCanCorrect($request, $torrent);

        $metadata = TorrentMetadataView::forTorrent($torrent);

        return view('staff.torrents.metadata-edit', [
            'torrent' => $torrent,
            'metadata' => $metadata,
            'metadataRevision' => self::revision($metadata),
            'types' => TorrentMediaTypes::LABELS,
        ]);
    }

    public function update(UpdatePublishedTorrentMetadataRequest $request, Torrent $torrent): RedirectResponse
    {
        $this->assertCanCorrect($request, $torrent);

        $validated = $request->validated();
        $reason = $validated['reason'];
        $expectedRevision = $validated['metadata_revision'];
        unset($validated['reason'], $validated['metadata_revision']);

        // Save common subtitle aliases as canonical codes, so Browse and RSS
        // see identical data after a correction (Danish=da, Swedish=sv).
        foreach (['subtitle_language', 'subtitles'] as $field) {
            if (isset($validated[$field])) {
                $validated[$field] = implode(', ', SubtitleLanguageMatcher::codes($validated[$field]));
            }
        }
        foreach (['subtitle_language' => 32, 'subtitles' => 255] as $field => $length) {
            if (isset($validated[$field]) && mb_strlen($validated[$field]) > $length) {
                throw ValidationException::withMessages([
                    $field => 'The normalized language list is too long for this metadata field.',
                ]);
            }
        }
        foreach (['year', 'tmdb_id'] as $field) {
            if (isset($validated[$field])) {
                $validated[$field] = (int) $validated[$field];
            }
        }
        if (isset($validated['imdb_id'])) {
            $validated['imdb_id'] = strtolower($validated['imdb_id']);
        }

        $changed = DB::transaction(function () use ($torrent, $validated, $reason, $expectedRevision): bool {
            $locked = Torrent::query()->whereKey($torrent->getKey())->lockForUpdate()->firstOrFail();

            abort_unless($locked->isVisible(), 404);

            $before = TorrentMetadataView::forTorrent($locked);
            if (! hash_equals(self::revision($before), $expectedRevision)) {
                throw ValidationException::withMessages([
                    'metadata_revision' => 'This torrent was edited after you opened the form. Reload the latest metadata before saving your correction.',
                ]);
            }
            $changes = [];

            foreach ($validated as $field => $value) {
                $previous = $before[$field] ?? null;
                if ($previous !== $value) {
                    $changes[$field] = ['before' => $previous, 'after' => $value];
                }
            }

            if ($changes === []) {
                return false;
            }

            $record = $locked->metadata()->firstOrNew([]);

            if (! $record->exists) {
                // When first creating a canonical metadata row, verify the
                // inherited legacy values against the destination schema.
                // Never silently truncate an old ID/field or write values
                // that differ from the field-level audit.
                Validator::make(array_replace($before, $validated), [
                    'title' => ['nullable', 'string', 'max:255'],
                    'type' => ['nullable', 'string', 'max:32'],
                    'resolution' => ['nullable', 'string', 'max:32'],
                    'source' => ['nullable', 'string', 'max:64'],
                    'release_group' => ['nullable', 'string', 'max:64'],
                    'language' => ['nullable', 'string', 'max:32'],
                    'audio_language' => ['nullable', 'string', 'max:32'],
                    'subtitle_language' => ['nullable', 'string', 'max:32'],
                    'subtitles' => ['nullable', 'string', 'max:255'],
                    'imdb_id' => ['nullable', 'string', 'max:16'],
                    'tmdb_id' => ['nullable', 'integer', 'min:1'],
                ])->validate();

                $record->fill($before);
            }

            $record->fill($validated);

            if (array_key_exists('imdb_id', $validated)) {
                $record->setAttribute('imdb_url', $validated['imdb_id'] === null
                    ? null : 'https://www.imdb.com/title/'.$validated['imdb_id'].'/');
            }
            if (array_key_exists('tmdb_id', $validated)) {
                $record->setAttribute('tmdb_url', $validated['tmdb_id'] === null
                    ? null : 'https://www.themoviedb.org/movie/'.$validated['tmdb_id']);
            }

            $record->save();

            // Keep the correction and its complete before/after audit atomic.
            $this->auditLogger->log('torrent.metadata.corrected', $locked, [
                'reason' => $reason,
                'changes' => $changes,
                'status' => 'published',
            ]);

            try {
                // Existing RSS presets read the canonical record immediately.
                // Saved watch alerts need a post-commit rematch.
                MatchTorrentWatchPresets::dispatch((int) $locked->getKey())->afterCommit();
            } catch (\Throwable $exception) {
                Log::warning('Metadata corrected but watch preset rematch dispatch failed.', [
                    'torrent_id' => $locked->getKey(),
                    'exception' => $exception::class,
                ]);
            }

            return true;
        });

        return redirect()
            ->route('torrents.show', $torrent)
            ->with('status', $changed
                ? 'Published torrent metadata updated; release identity and download history preserved.'
                : 'No metadata changes were needed.');
    }

    /** @param array<string, int|string|null> $metadata */
    private static function revision(array $metadata): string
    {
        // The canonical snapshot is compared while holding the torrent row
        // lock; a stale form can never silently revert another staff edit.
        return hash('sha256', serialize($metadata));
    }

    private function assertCanCorrect(Request $request, Torrent $torrent): void
    {
        $this->authorize('moderate', $torrent);
        abort_unless(PermissionService::allow($request->user(), 'torrent.edit'), 403);
        abort_unless($torrent->isVisible(), 404);
    }
}

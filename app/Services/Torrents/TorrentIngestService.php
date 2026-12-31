<?php

declare(strict_types=1);

namespace App\Services\Torrents;

use App\Exceptions\TorrentAlreadyExistsException;
use App\Models\Torrent;
use App\Models\User;
use App\Services\BencodeService;
use App\Services\Security\SanitizationService;
use App\Services\Uploads\UploadPathGenerator;
use App\Support\Torrents\TorrentPayloadFiles;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class TorrentIngestService
{
    public function __construct(
        private readonly BencodeService $bencode,
        private readonly SanitizationService $sanitizer,
        private readonly UploadPathGenerator $pathGenerator,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function ingest(User $user, UploadedFile $torrentFile, array $attributes): Torrent
    {
        $payload = (string) $torrentFile->get();
        $decoded = $this->bencode->decode($payload);

        if (! is_array($decoded) || ! isset($decoded['info']) || ! is_array($decoded['info'])) {
            throw new InvalidArgumentException('Invalid torrent payload: missing info dictionary.');
        }

        if (($decoded['info']['private'] ?? null) !== 1) {
            throw new InvalidArgumentException('Torrent must have info.private=1.');
        }

        $info = $decoded['info'];
        $envelope = $this->bencode->torrentEnvelope($payload);
        $payload = $envelope['payload'];
        $infoHash = Str::upper(sha1($envelope['info']));
        $existing = Torrent::query()->where('info_hash', $infoHash)->first();

        if ($existing !== null) {
            throw new TorrentAlreadyExistsException($existing);
        }

        $name = $this->sanitizeName($attributes['name'] ?? $this->extractName($info));
        $slug = $this->generateUniqueSlug($name);
        $stats = TorrentPayloadFiles::stats($info);
        $sizeBytes = $stats['size'];
        $fileCount = $stats['count'];

        $storageDirectory = (string) config('upload.torrents.directory', 'torrents');
        $storageDisk = (string) config('upload.torrents.disk', 'torrents');
        $storagePath = $this->pathGenerator->generate($storageDirectory, 'torrent');

        $torrent = new Torrent([
            'user_id' => $user->id,
            'category_id' => $attributes['category_id'] ?? null,
            'name' => $name,
            'slug' => $slug,
            'info_hash' => $infoHash,
            'size_bytes' => $sizeBytes,
            'file_count' => $fileCount,
            'files_count' => $fileCount,
            'type' => (string) ($attributes['type'] ?? 'other'),
            'source' => $this->sanitizeOptionalString($attributes['source'] ?? null),
            'resolution' => $this->sanitizeOptionalString($attributes['resolution'] ?? null),
            'codecs' => $this->sanitizeCodecs($attributes['codecs'] ?? []),
            'tags' => $this->sanitizeTags($attributes['tags'] ?? []),
            'description' => $this->sanitizeOptionalString($attributes['description'] ?? null),
            'nfo_text' => $attributes['nfo_text'] ?? null,
            'nfo_storage_path' => $attributes['nfo_storage_path'] ?? null,
            'imdb_id' => $this->normalizeImdbId($attributes['imdb_id'] ?? null),
            'tmdb_id' => $this->normalizeNumericId($attributes['tmdb_id'] ?? null),
            'original_filename' => $this->sanitizeOptionalString($torrentFile->getClientOriginalName()),
            'is_approved' => false,
            'status' => Torrent::STATUS_PENDING,
            'published_at' => null,
            'uploaded_at' => Carbon::now(),
            'storage_path' => $storagePath,
        ]);

        try {
            while (true) {
                try {
                    DB::transaction(function () use ($payload, $storageDisk, $storagePath, $torrent): void {
                        $torrent->save();

                        $stored = Storage::disk($storageDisk)->put($storagePath, $payload);

                        if ($stored === false) {
                            throw new RuntimeException('Unable to persist torrent payload.');
                        }
                    });
                    break;
                } catch (UniqueConstraintViolationException $collision) {
                    // The insert failed before the file write. Re-read after rollback.
                    $winner = Torrent::query()->useWritePdo()->where('info_hash', $infoHash)->first();
                    if ($winner !== null) {
                        throw new TorrentAlreadyExistsException($winner);
                    }

                    if (! Torrent::query()->useWritePdo()->where('slug', $torrent->slug)->exists()) {
                        throw $collision;
                    }

                    $torrent->slug = $this->generateUniqueSlug($name);
                }
            }
        } catch (Throwable $exception) {
            Storage::disk($storageDisk)->delete($storagePath);

            throw $exception;
        }

        return $torrent;
    }

    public function deletePersistedTorrent(Torrent $torrent): void
    {
        $storagePath = $torrent->torrentStoragePath();
        $storageDisk = (string) config('upload.torrents.disk', 'torrents');

        Storage::disk($storageDisk)->delete($storagePath);

        $torrent->delete();
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private function extractName(array $info): string
    {
        $name = $info['name'] ?? null;

        if (! is_string($name) || trim($name) === '') {
            throw new InvalidArgumentException('Torrent is missing a valid name.');
        }

        return $name;
    }

    private function sanitizeName(string $name): string
    {
        // Test expects name to be plain text (no HTML tags)
        $plain = strip_tags($name);
        $clean = $this->sanitizer->sanitizeString($plain);

        if ($clean === '') {
            throw new InvalidArgumentException('Torrent name is empty after sanitization.');
        }

        return $clean;
    }

    private function sanitizeOptionalString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // Keep DB content safe/consistent: strip tags before sanitizer
        $plain = strip_tags($value);
        $clean = $this->sanitizer->sanitizeString($plain);

        return $clean === '' ? null : $clean;
    }

    /**
     * @param  array<int, string>  $tags
     * @return array<int, string>|null
     */
    private function sanitizeTags(array $tags): ?array
    {
        $cleaned = [];

        foreach ($tags as $tag) {
            if (! ($tag)) {
                continue;
            }

            // Tags must be plain text
            $plain = strip_tags($tag);
            $value = $this->sanitizer->sanitizeString($plain);

            if ($value === '') {
                continue;
            }

            $cleaned[] = $value;
        }

        $cleaned = array_values(array_unique($cleaned));

        return $cleaned === [] ? null : $cleaned;
    }

    /**
     * @param  array<string, string|null>  $codecs
     * @return array<string, string>|null
     */
    private function sanitizeCodecs(array $codecs): ?array
    {
        $cleaned = [];

        foreach ($codecs as $key => $value) {
            if (! ($key) || $value === null) {
                continue;
            }

            $cleanValue = $this->sanitizer->sanitizeString($value);

            if ($cleanValue === '') {
                continue;
            }

            $cleaned[$key] = $cleanValue;
        }

        return $cleaned === [] ? null : $cleaned;
    }

    private function normalizeImdbId(?string $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $id = strtolower(trim($id));

        return preg_match('/^tt\d{7,8}$/', $id) === 1 ? $id : null;
    }

    private function normalizeNumericId(?string $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $clean = preg_replace('/\D+/', '', $id) ?? '';

        return $clean === '' ? null : $clean;
    }

    private function generateUniqueSlug(string $name): string
    {
        $base = Str::slug($name);

        if ($base === '') {
            $base = Str::slug('torrent-'.Str::random(8));
        }

        $slug = $base;
        $suffix = 1;

        while (Torrent::query()->useWritePdo()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}

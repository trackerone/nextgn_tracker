<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Torrent;
use App\Models\User;
use App\Services\BencodeDictionary;
use App\Services\BencodeService;
use App\Services\Operations\OperationsTelemetry;
use App\Services\Settings\TrackerRuntimeSettings;
use App\Tracker\Announce\AnnounceResult;
use App\Tracker\Announce\PasskeyUserResolver;
use App\Tracker\Announce\TorrentAccessResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

final class ScrapeController extends Controller
{
    public function __construct(
        private readonly BencodeService $bencode,
        private readonly TrackerRuntimeSettings $trackerSettings,
        private readonly PasskeyUserResolver $passkeyUserResolver,
        private readonly TorrentAccessResolver $torrentAccessResolver,
        private readonly OperationsTelemetry $telemetry,
    ) {}

    public function __invoke(Request $request, string $passkey): Response
    {
        $resolvedUser = $this->passkeyUserResolver->resolve($request, $passkey);

        if ($resolvedUser instanceof AnnounceResult) {
            $this->telemetry->count('scrape_rejected');

            return response(
                $this->bencode->encode($resolvedUser->payload),
                200,
                ['Content-Type' => 'text/plain; charset=utf-8'],
            );
        }

        $hashes = $this->allInfoHashParams($request);

        if (count($hashes) > $this->trackerSettings->scrapeLimit()) {
            $this->telemetry->count('scrape_rejected');

            return response(
                $this->bencode->encode(['failure reason' => 'Too many info_hash values requested.']),
                200,
                ['Content-Type' => 'text/plain; charset=utf-8'],
            );
        }

        $normalizedHashes = [];

        foreach ($hashes as $hash) {
            $keyHex = $this->toInfoHashHexKey($hash);

            if ($keyHex !== null) {
                $normalizedHashes[] = $keyHex;
            }
        }

        $torrentsByUpperHash = $this->resolveTorrentsByHash($normalizedHashes);

        /** @var array<array-key, array{complete:int,downloaded:int,incomplete:int}> $files */
        $files = [];

        foreach ($normalizedHashes as $keyHex) {
            // Keep hex for database lookups only. BEP 48 uses the original 20 bytes.
            $binaryHash = hex2bin($keyHex);
            if ($binaryHash === false) {
                continue;
            }
            $torrent = $torrentsByUpperHash->get($keyHex);

            if (! $torrent instanceof Torrent || ! $this->canScrapeTorrent($resolvedUser, $torrent)) {
                $files[$binaryHash] = $this->emptyStats();

                continue;
            }

            $files[$binaryHash] = [
                'complete' => (int) $torrent->seeders,
                'downloaded' => (int) $torrent->completed,
                'incomplete' => (int) $torrent->leechers,
            ];
        }

        $this->telemetry->count('scrape_ok');

        return response(
            $this->bencode->encode(['files' => new BencodeDictionary($files)]),
            200,
            ['Content-Type' => 'application/octet-stream'],
        );
    }

    /**
     * @return array{complete:int,downloaded:int,incomplete:int}
     */
    private function emptyStats(): array
    {
        return [
            'complete' => 0,
            'downloaded' => 0,
            'incomplete' => 0,
        ];
    }

    private function canScrapeTorrent(User $user, Torrent $torrent): bool
    {
        if ($this->torrentAccessResolver->canAccess($user, $torrent) === false) {
            return false;
        }

        return $user->isStaff() || (bool) $torrent->is_visible;
    }

    /**
     * Return every info_hash query value, including indexed array parameters.
     */
    private function allInfoHashParams(Request $request): array
    {
        $queryString = (string) (
            $request->server('QUERY_STRING')
            ?? parse_url((string) $request->getRequestUri(), PHP_URL_QUERY)
            ?? $request->getQueryString()
            ?? ''
        );

        if ($queryString === '') {
            return [];
        }

        $hashes = [];

        if (preg_match_all('/(?:^|&)info_hash(?:%5B[^&=]*%5D|\[[^&=]*\])?=([^&]*)/i', $queryString, $matches) > 0) {
            foreach ($matches[1] as $rawValue) {
                $decoded = urldecode((string) $rawValue);

                if (strlen($decoded) === 20 || preg_match('/\A[0-9a-fA-F]{40}\z/', $decoded) === 1) {
                    $hashes[] = $decoded;
                }
            }
        }

        if ($hashes !== []) {
            return $hashes;
        }

        $parsedValue = $request->query('info_hash');

        if (is_array($parsedValue)) {
            return array_values(
                array_filter($parsedValue, static fn (mixed $value): bool => is_string($value))
            );
        }

        return is_string($parsedValue) ? [$parsedValue] : [];
    }

    /**
     * @param  array<int, string>  $hashes
     * @return Collection<string, Torrent>
     */
    private function resolveTorrentsByHash(array $hashes): Collection
    {
        $uniqueHashes = array_values(array_unique($hashes));

        if ($uniqueHashes === []) {
            return collect();
        }

        $variants = [];

        foreach ($uniqueHashes as $hash) {
            $variants[] = strtoupper($hash);
            $variants[] = strtolower($hash);
        }

        /** @var Collection<int, Torrent> $torrents */
        $torrents = Torrent::query()
            ->whereIn('info_hash', array_values(array_unique($variants)))
            ->get();

        /** @var Collection<string, Torrent> $mapped */
        $mapped = $torrents->keyBy(static fn (Torrent $torrent): string => strtoupper((string) $torrent->info_hash));

        return $mapped;
    }

    /**
     * Return 40-char UPPERCASE hex string key.
     * Supports:
     * - 40 hex
     * - raw 20 bytes
     */
    private function toInfoHashHexKey(string $value): ?string
    {
        if (preg_match('/\A[0-9a-fA-F]{40}\z/', $value) === 1) {
            return strtoupper($value);
        }

        if (strlen($value) === 20) {
            return strtoupper(bin2hex($value));
        }

        return null;
    }
}

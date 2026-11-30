<?php

declare(strict_types=1);

namespace App\Services\Torrents;

use App\Services\BencodeService;
use App\Support\Languages\SubtitleLanguageMatcher;
use App\Support\Uploads\UploadTextEncoding;
use Illuminate\Support\Str;

final class TorrentMetadataExtractor
{
    public function __construct(
        private readonly BencodeService $bencode,
    ) {}

    public function extract(string $torrentPayload, ?string $rawNfo = null): TorrentExtractedMetadata
    {
        $decoded = $this->bencode->decode($torrentPayload);
        $infoName = null;

        if (is_array($decoded)) {
            $info = $decoded['info'] ?? null;
            if (is_array($info) && is_string($info['name'] ?? null)) {
                $name = is_string($info['name.utf-8'] ?? null) ? $info['name.utf-8'] : $info['name'];
                $infoName = trim(UploadTextEncoding::toUtf8($name));
            }
        }

        $normalizedNfo = $this->normalizeNfo($rawNfo);
        $titleFromName = $this->extractTitleFromReleaseName($infoName);
        $year = $this->extractYear($normalizedNfo) ?? $this->extractYear($infoName);
        $releaseLanguages = SubtitleLanguageMatcher::releaseCodes((string) $infoName);
        $releaseSubtitles = $releaseLanguages === [] ? null : implode(', ', $releaseLanguages);

        if ($normalizedNfo === null) {
            $imdbId = $this->extractImdbId($infoName ?? '');
            $tmdbId = $this->extractTmdbId($infoName ?? '');

            return new TorrentExtractedMetadata(
                title: $titleFromName,
                year: $year,
                resolution: $this->extractResolution($infoName),
                source: $this->extractSource($infoName),
                releaseGroup: $this->extractReleaseGroup($infoName),
                imdbId: $imdbId,
                imdbUrl: $imdbId !== null ? sprintf('https://www.imdb.com/title/%s/', $imdbId) : null,
                tmdbId: $tmdbId,
                tmdbUrl: $tmdbId !== null ? sprintf('https://www.themoviedb.org/movie/%s', $tmdbId) : null,
                rawNfo: null,
                rawName: $infoName,
                parsedName: $titleFromName,
                subtitles: $releaseSubtitles,
                videoCodec: $this->extractVideoCodec($infoName),
            );
        }

        $imdbId = $this->extractImdbId($normalizedNfo) ?? $this->extractImdbId($infoName ?? '');
        if (
            preg_match_all('/\btt\d{7,8}\b/i', $normalizedNfo, $identities) > 1
            && count(array_unique($identities[0])) > 1
        ) {
            $imdbId = null;
            $year = null;
        }
        $tmdbId = $this->extractTmdbId($normalizedNfo) ?? $this->extractTmdbId($infoName ?? '');
        $title = $this->extractTitle($normalizedNfo) ?? $titleFromName;

        return new TorrentExtractedMetadata(
            title: $title,
            year: $year,
            resolution: $this->extractResolution($normalizedNfo) ?? $this->extractResolution($infoName),
            source: $this->extractSource($normalizedNfo) ?? $this->extractSource($infoName),
            releaseGroup: $this->extractReleaseGroup($normalizedNfo) ?? $this->extractReleaseGroup($infoName),
            imdbId: $imdbId,
            imdbUrl: $imdbId !== null ? sprintf('https://www.imdb.com/title/%s/', $imdbId) : null,
            tmdbId: $tmdbId,
            tmdbUrl: $tmdbId !== null ? sprintf('https://www.themoviedb.org/movie/%s', $tmdbId) : null,
            rawNfo: $normalizedNfo,
            rawName: $infoName,
            parsedName: $title,
            audioLanguage: $this->extractNfoLanguages($normalizedNfo, 'AUD[iI]O[ ._]LANG'),
            subtitles: $this->extractNfoLanguages($normalizedNfo, 'SUBT[iI]TLES') ?? $releaseSubtitles,
            videoCodec: $this->extractVideoCodec($normalizedNfo) ?? $this->extractVideoCodec($infoName),
            audioCodec: $this->extractAudioCodec($normalizedNfo),
        );
    }

    /**
     * @param  array<int, array{path?: string, content?: string|null}>  $nfoDocuments
     */
    public function selectPreferredNfo(array $nfoDocuments): ?string
    {
        if ($nfoDocuments === []) {
            return null;
        }

        usort($nfoDocuments, function (array $left, array $right): int {
            return $this->scoreNfoPath((string) ($right['path'] ?? '')) <=> $this->scoreNfoPath((string) ($left['path'] ?? ''));
        });

        foreach ($nfoDocuments as $nfoDocument) {
            $normalized = $this->normalizeNfo($nfoDocument['content'] ?? null);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    private function scoreNfoPath(string $path): int
    {
        $normalized = Str::of(str_replace('\\', '/', $path))->lower()->toString();

        $score = 0;

        if ($normalized === '' || str_contains($normalized, '/sample/')) {
            return -100;
        }

        if (str_contains($normalized, '/proof/')) {
            $score -= 10;
        }

        if (str_ends_with($normalized, '.nfo')) {
            $score += 5;
        }

        if (! str_contains($normalized, '/')) {
            $score += 3;
        }

        if (str_contains($normalized, 'readme')) {
            $score -= 5;
        }

        return $score;
    }

    private function normalizeNfo(?string $rawNfo): ?string
    {
        if ($rawNfo === null) {
            return null;
        }

        $rawNfo = UploadTextEncoding::toUtf8($rawNfo);
        $normalized = preg_replace("/\r\n?/", "\n", $rawNfo) ?? $rawNfo;
        $normalized = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $normalized) ?? $normalized;

        // Whitespace is part of the NFO artwork, not formatting to discard.
        if (trim($normalized) === '') {
            return null;
        }

        return $normalized;
    }

    private function extractVideoCodec(?string $text): ?string
    {
        if ($text !== null && preg_match('/\b(HEVC|H[ .]?265|x265|AVC|H[ .]?264|x264|AV1)\b/i', $text, $match) === 1) {
            return strtoupper($match[1]);
        }

        return null;
    }

    private function extractAudioCodec(string $text): ?string
    {
        if (preg_match('/\b(TRUEHD|DTS(?:[ -]HD)?|E[ .-]?AC[ .-]?3|AC[ .-]?3|AAC|FLAC|OPUS)\b/i', $text, $match) === 1) {
            return strtoupper($match[1]);
        }

        return null;
    }

    private function extractNfoLanguages(string $text, string $label): ?string
    {
        if (preg_match('/'.$label.'[ ._:=-]+([^\r\n]*)/i', $text, $match) !== 1) {
            return null;
        }

        // An explicit NFO declaration is authoritative even when it says
        // "None" or uses an unrecognized language name. Preserve the text
        // for moderation instead of replacing it with a filename guess.
        $declared = trim((string) $match[1]);
        // Legacy NFOs commonly list abbreviated languages as ENG. DAN. NOR.
        // Treat those trailing periods as separators without splitting locale
        // codes such as pt-BR or inventing values for unrecognized labels.
        $declared = preg_replace('/(?<=\\p{L})\\.(?=\\s|$)/u', ', ', $declared) ?? $declared;

        // Some legacy NFOs separate ISO-like abbreviations only by spaces:
        // "DAN FIN NOR SWE". Split *only* when every token is a recognized
        // short language code, so multiword names and unknown declarations
        // remain intact for moderation rather than being misinterpreted.
        $parts = preg_split('/\\s+/u', $declared) ?: [];
        if (count($parts) > 1) {
            $allShortCodes = true;
            foreach ($parts as $part) {
                $codes = SubtitleLanguageMatcher::codes($part);
                if (preg_match('/^[A-Za-z]{2,3}$/D', $part) !== 1
                    || count($codes) !== 1
                    || ! in_array($codes[0], ['da', 'sv', 'no', 'fi', 'en', 'de', 'fr', 'es', 'nl', 'pl', 'pt'], true)) {
                    $allShortCodes = false;

                    break;
                }
            }

            if ($allShortCodes) {
                $declared = implode(', ', $parts);
            }
        }

        $languages = SubtitleLanguageMatcher::codes($declared);

        return $languages === [] ? 'unspecified' : implode(', ', $languages);
    }

    private function extractImdbId(string $text): ?string
    {
        if (preg_match('/\b(tt\d{7,8})\b/i', $text, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return null;
    }

    private function extractTmdbId(string $text): ?string
    {
        $patterns = [
            '/themoviedb\.org\/(?:movie|tv)\/(\d{2,})/i',
            '/tmdb(?:id)?[:\s#-]*(\d{2,})/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    private function extractTitle(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        if (preg_match('/^\s*title\s*[:=-]\s*(.+)$/im', $text, $matches) === 1) {
            $value = trim($matches[1]);

            return $value === '' ? null : $value;
        }

        return null;
    }

    private function extractYear(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        if (preg_match('/\b((?:19|20)\d{2})\b/', $text, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private function extractResolution(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        if (preg_match('/\b(2160p|1080p|720p|480p)\b/i', $text, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return null;
    }

    private function extractSource(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        if (preg_match('/\b(WEB[ .-]?DL|WEB[ .-]?RIP|BLU[ .-]?RAY|HDTV|DVDRIP)\b/i', $text, $matches) === 1) {
            return strtoupper(str_replace([' ', '.'], '', $matches[1]));
        }

        return null;
    }

    private function extractReleaseGroup(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        if (preg_match('/-([A-Za-z0-9][A-Za-z0-9._-]{1,15})\s*$/m', trim($text), $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private function extractTitleFromReleaseName(?string $releaseName): ?string
    {
        if ($releaseName === null || $releaseName === '') {
            return null;
        }

        $parts = preg_split('/[.\-_]/', $releaseName) ?: [];
        $titleParts = [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if (preg_match('/^(19|20)\d{2}$/', $part) === 1 || preg_match('/^\d{3,4}p$/i', $part) === 1) {
                break;
            }

            if (preg_match('/^(web|bluray|hdtv|dvdrip)$/i', $part) === 1) {
                break;
            }

            $titleParts[] = $part;
        }

        if ($titleParts === []) {
            return null;
        }

        return trim(implode(' ', $titleParts));
    }
}

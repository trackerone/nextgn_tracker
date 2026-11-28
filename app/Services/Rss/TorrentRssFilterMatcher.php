<?php

declare(strict_types=1);

namespace App\Services\Rss;

use App\Http\Resources\Support\TorrentMetadataView;
use App\Models\Torrent;
use App\Support\Languages\SubtitleLanguageMatcher;

final class TorrentRssFilterMatcher
{
    /**
     * @var array<string, string>
     */
    private const LANGUAGE_ALIASES = [
        'da' => 'da',
        'danish' => 'da',
        'dansk' => 'da',
        'no' => 'no',
        'norwegian' => 'no',
        'norsk' => 'no',
        'nb' => 'nb',
        'bokmal' => 'nb',
        'bokmaal' => 'nb',
        'nn' => 'nn',
        'nynorsk' => 'nn',
        'sv' => 'sv',
        'swedish' => 'sv',
        'svensk' => 'sv',
        'fi' => 'fi',
        'finnish' => 'fi',
        'suomi' => 'fi',
        'en' => 'en',
        'english' => 'en',
        'engelsk' => 'en',
    ];

    /**
     * @param  array{q: string, type: string, resolution: string, source: string, release_group: string, language: string, audio_language: string, subtitle_language: string, subtitles: string, freeleech: bool|null, category: int|null, year?: int|null, limit?: int}  $filters
     */
    public function matches(Torrent $torrent, array $filters): bool
    {
        $metadata = TorrentMetadataView::forTorrent($torrent);

        if (isset($filters['year']) && (int) ($metadata['year'] ?? 0) !== $filters['year']) {
            return false;
        }

        if ($filters['category'] !== null && (int) $torrent->category_id !== $filters['category']) {
            return false;
        }

        if ($filters['freeleech'] !== null && (bool) $torrent->is_freeleech !== $filters['freeleech']) {
            return false;
        }

        foreach (['type', 'resolution', 'source', 'release_group'] as $field) {
            if ($filters[$field] !== '' && mb_strtolower((string) ($metadata[$field] ?? '')) !== mb_strtolower($filters[$field])) {
                return false;
            }
        }

        foreach (['language', 'audio_language'] as $field) {
            if ($filters[$field] !== '' && ! $this->languageFieldMatches((string) ($metadata[$field] ?? ''), $filters[$field])) {
                return false;
            }
        }

        $subtitleLanguages = ($metadata['subtitle_language'] ?? '').','.($metadata['subtitles'] ?? '');
        if ($filters['subtitle_language'] !== '' && ! SubtitleLanguageMatcher::matches($filters['subtitle_language'], $subtitleLanguages)) {
            return false;
        }

        if ($filters['subtitles'] !== '' && ! SubtitleLanguageMatcher::matches($filters['subtitles'], (string) ($metadata['subtitles'] ?? ''))) {
            return false;
        }

        if ($filters['q'] === '') {
            return true;
        }

        $needle = mb_strtolower($filters['q']);
        $haystack = mb_strtolower(trim(implode(' ', [
            (string) $torrent->name,
            (string) ($metadata['title'] ?? ''),
            (string) ($metadata['release_group'] ?? ''),
        ])));

        // Browse treats dots, underscores and dashes as release-name
        // separators; a matching Browse query must not silently empty RSS.
        $normalizedNeedle = trim(preg_replace('/[ ._-]+/u', ' ', $needle) ?? $needle);
        $normalizedHaystack = trim(preg_replace('/[ ._-]+/u', ' ', $haystack) ?? $haystack);

        if ($normalizedNeedle === '') {
            // A search such as "--" must not turn into an empty needle and
            // accidentally return the entire feed.
            return str_contains($haystack, $needle);
        }

        return str_contains($normalizedHaystack, $normalizedNeedle);
    }

    private function languageFieldMatches(string $metadataValue, string $filterValue): bool
    {
        $metadataLanguages = $this->normalizeLanguages($metadataValue);

        if ($metadataLanguages === []) {
            return false;
        }

        foreach ($this->normalizeLanguages($filterValue) as $filterLanguage) {
            if (in_array($filterLanguage, $metadataLanguages, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function normalizeLanguages(string $value): array
    {
        $normalized = [];

        foreach (preg_split('/[,;\/|]+/', $value) ?: [] as $part) {
            $language = mb_strtolower(trim($part));

            if ($language === '') {
                continue;
            }

            $language = str_replace(['_', '-'], ' ', $language);
            $language = preg_replace('/\s+/', ' ', $language) ?? $language;
            $language = self::LANGUAGE_ALIASES[$language] ?? $language;
            $language = self::LANGUAGE_ALIASES[strtok($language, ' ') ?: $language] ?? $language;
            $normalized[] = $language;
        }

        return array_values(array_unique($normalized));
    }
}

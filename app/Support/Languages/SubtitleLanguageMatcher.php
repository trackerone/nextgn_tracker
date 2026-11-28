<?php

declare(strict_types=1);

namespace App\Support\Languages;

final class SubtitleLanguageMatcher
{
    /**
     * Common release/metadata labels mapped to one canonical language.
     * The legacy "se" code is commonly used for Swedish subtitles.
     *
     * @var array<string, list<string>>
     */
    private const ALIASES = [
        'da' => ['da', 'dk', 'danish', 'dansk'],
        'sv' => ['sv', 'se', 'swedish', 'svensk'],
        'no' => ['no', 'norwegian', 'norsk'],
        'nb' => ['nb', 'bokmal', 'bokmaal', 'norwegian bokmål'],
        'nn' => ['nn', 'nynorsk'],
        'fi' => ['fi', 'finnish', 'suomi'],
        'en' => ['en', 'english', 'engelsk'],
    ];

    /**
     * @return list<string>
     */
    public static function codes(string $value): array
    {
        $codes = [];

        foreach (preg_split('/[,;\/|]+/u', $value) ?: [] as $part) {
            $language = mb_strtolower(trim($part));
            $language = str_replace(['-', '_'], ' ', $language);
            $language = preg_replace('/\s+/u', ' ', $language) ?? $language;

            if ($language === '') {
                continue;
            }

            foreach (self::ALIASES as $code => $aliases) {
                if (in_array($language, $aliases, true)) {
                    $language = $code;

                    break;
                }
            }

            $codes[] = $language;
        }

        return array_values(array_unique($codes));
    }

    /**
     * @return list<string>
     */
    public static function variants(string $code): array
    {
        return self::ALIASES[$code] ?? [$code];
    }

    public static function matches(string $requested, string $available): bool
    {
        return array_intersect(self::codes($requested), self::codes($available)) !== [];
    }

    /**
     * A DKSUBS release explicitly advertises Danish subtitles, but it does
     * not establish any additional subtitle languages or primary language.
     */
    public static function inferredDanishSubtitles(string $releaseName, ?string $primary, ?string $subtitles): bool
    {
        return trim((string) $primary) === ''
            && trim((string) $subtitles) === ''
            && preg_match('/(?:^|[._\-\s])DKSUBS(?:$|[._\-\s])/iu', $releaseName) === 1;
    }
}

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
            $language = preg_replace('/\s+/u', ' ', $language) ?? $language;

            if ($language === '') {
                continue;
            }

            // Match punctuation-tolerant *known aliases*, but preserve unknown
            // locale codes such as pt-BR exactly. Browse SQL compares persisted
            // tokens literally; converting pt-BR to "pt br" breaks parity.
            $aliasCandidate = str_replace(['-', '_'], ' ', $language);
            foreach (self::ALIASES as $code => $aliases) {
                if (in_array($aliasCandidate, $aliases, true)) {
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

    /** DKSUBS explicitly signals Danish subtitles, not additional languages. */
    public static function hasDanishMarker(string $releaseName): bool
    {
        return preg_match('/(?:^|[._\-\s])DKSUBS(?:$|[._\-\s])/iu', $releaseName) === 1;
    }
}

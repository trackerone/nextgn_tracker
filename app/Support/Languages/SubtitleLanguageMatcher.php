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
        'da' => ['da', 'dk', 'dan', 'danish', 'dansk'],
        'sv' => ['sv', 'se', 'swe', 'swedish', 'svensk'],
        'no' => ['no', 'nor', 'norwegian', 'norsk'],
        'nb' => ['nb', 'bokmal', 'bokmaal', 'norwegian bokmål'],
        'nn' => ['nn', 'nynorsk'],
        'fi' => ['fi', 'fin', 'finnish', 'suomi'],
        'en' => ['en', 'eng', 'english', 'engelsk'],
        'de' => ['de', 'ger', 'german', 'deutsch'],
        'fr' => ['fr', 'fre', 'french', 'français'],
        'es' => ['es', 'spa', 'spanish', 'español'],
        'nl' => ['nl', 'dut', 'dutch', 'nederlands'],
        'pl' => ['pl', 'pol', 'polish', 'polski'],
        'pt' => ['pt', 'por', 'portuguese'],
    ];

    /**
     * @return list<string>
     */
    public static function codes(string $value): array
    {
        $codes = [];

        // Protect the N/A sentinel before splitting multi-language values on
        // slash. It is not two distinct language codes "n" and "a".
        $value = preg_replace('/\\bN\\s*\\/\\s*A\\b/iu', 'n-a', $value) ?? $value;

        foreach (preg_split('/[,;\/|]+/u', $value) ?: [] as $part) {
            $language = mb_strtolower(trim($part));
            $language = preg_replace('/\s+/u', ' ', $language) ?? $language;

            if ($language === '') {
                continue;
            }

            if ($language === 'n-a') {
                $codes[] = 'n/a';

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

    /**
     * Release-name subtitle markers with a specific language meaning.
     * Do not infer languages from generic group labels such as NORDICSUBS.
     *
     * @var array<string, list<string>>
     */
    private const RELEASE_MARKERS = [
        'da' => ['DK', 'DA', 'DAN', 'DANISH'],
        'sv' => ['SWE', 'SV', 'SE', 'SWEDISH'],
        'no' => ['NOR', 'NO', 'NORSK', 'NORWEGIAN'],
        'fi' => ['FIN', 'FI', 'FINNISH'],
        'en' => ['ENG', 'EN', 'ENGLISH'],
        'de' => ['GER', 'DE', 'GERMAN'],
        'fr' => ['FRE', 'FR', 'FRENCH'],
        'es' => ['SPA', 'ES', 'SPANISH'],
        'nl' => ['DUT', 'NL', 'DUTCH'],
        'pl' => ['POL', 'PL', 'POLISH'],
        'pt' => ['POR', 'PT', 'PORTUGUESE'],
    ];

    /**
     * Parse distinct, delimited release markers like DKSUBS, SWE.SUBS,
     * NORSUBS and FIN-SUBS. A release can advertise multiple languages.
     *
     * @return list<string>
     */
    public static function releaseCodes(string $releaseName): array
    {
        $codes = [];

        foreach (self::RELEASE_MARKERS as $code => $prefixes) {
            foreach ($prefixes as $prefix) {
                $marker = preg_quote($prefix, '/');

                if (preg_match('/(?:^|[._\\-\\s])'.$marker.'[._\\-\\s]?SUBS(?:$|[._\\-\\s])/iu', $releaseName) === 1) {
                    $codes[] = $code;

                    break;
                }
            }
        }

        return $codes;
    }

    /** Generic group labels cannot safely expand into individual languages. */
    public static function hasUnspecifiedGroupMarker(string $releaseName): bool
    {
        return preg_match('/(?:^|[._\\-\\s])(?:NORDIC|SCANDI|MULTI)[._\\-\\s]?SUBS(?:$|[._\\-\\s])/iu', $releaseName) === 1;
    }
}

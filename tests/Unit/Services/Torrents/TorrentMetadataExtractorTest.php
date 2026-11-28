<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Torrents;

use App\Services\BencodeService;
use App\Services\Torrents\TorrentMetadataExtractor;
use Tests\TestCase;

final class TorrentMetadataExtractorTest extends TestCase
{
    private TorrentMetadataExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extractor = app(TorrentMetadataExtractor::class);
    }

    public function test_extracts_metadata_from_nfo_with_imdb_and_tmdb_hints(): void
    {
        $metadata = $this->extractor->extract(
            torrentPayload: $this->samplePayload('Movie.Title.2025.1080p.WEB-DL-GRP'),
            rawNfo: "Title: Movie Title\nIMDb: https://www.imdb.com/title/tt1234567/\nTMDB: https://www.themoviedb.org/movie/998877"
        );

        $this->assertSame('Movie Title', $metadata->title);
        $this->assertSame('1080p', $metadata->resolution);
        $this->assertSame('WEB-DL', $metadata->source);
        $this->assertSame('DL-GRP', $metadata->releaseGroup);
        $this->assertSame('tt1234567', $metadata->imdbId);
        $this->assertSame('https://www.imdb.com/title/tt1234567/', $metadata->imdbUrl);
        $this->assertSame('998877', $metadata->tmdbId);
        $this->assertSame('https://www.themoviedb.org/movie/998877', $metadata->tmdbUrl);
        $this->assertNotNull($metadata->rawNfo);
    }

    public function test_extracts_non_identity_metadata_when_imdb_tmdb_are_absent(): void
    {
        $metadata = $this->extractor->extract(
            torrentPayload: $this->samplePayload('Show.Name.S01E01.2160p.BluRay-TEAM'),
            rawNfo: 'Release Notes only'
        );

        $this->assertSame('Show Name S01E01', $metadata->title);
        $this->assertSame('2160p', $metadata->resolution);
        $this->assertSame('BLURAY', $metadata->source);
        $this->assertSame('TEAM', $metadata->releaseGroup);
        $this->assertNull($metadata->imdbId);
        $this->assertNull($metadata->tmdbId);
    }

    public function test_returns_empty_identity_hints_when_nfo_is_absent(): void
    {
        $metadata = $this->extractor->extract(
            torrentPayload: $this->samplePayload('Docu.Name.720p.HDTV-ABC'),
            rawNfo: null,
        );

        $this->assertSame('Docu Name', $metadata->title);
        $this->assertSame('720p', $metadata->resolution);
        $this->assertSame('HDTV', $metadata->source);
        $this->assertSame('ABC', $metadata->releaseGroup);
        $this->assertNull($metadata->imdbId);
        $this->assertNull($metadata->tmdbId);
        $this->assertNull($metadata->rawNfo);
    }

    public function test_extracts_identity_hints_from_raw_name_when_nfo_is_absent(): void
    {
        $metadata = $this->extractor->extract(
            torrentPayload: $this->samplePayload('Docu.Name.2024.720p.HDTV.tt7654321.tmdb-12345-ABC'),
            rawNfo: null,
        );

        $this->assertSame('tt7654321', $metadata->imdbId);
        $this->assertSame('12345', $metadata->tmdbId);
        $this->assertSame('https://www.imdb.com/title/tt7654321/', $metadata->imdbUrl);
        $this->assertSame('https://www.themoviedb.org/movie/12345', $metadata->tmdbUrl);
    }

    public function test_extractor_uses_release_name_id_when_the_nfo_has_no_id(): void
    {
        $metadata = $this->extractor->extract(
            $this->samplePayload('Movie.Title.2024.tt7654321.1080p'),
            rawNfo: 'Title: Movie Title',
        );

        $this->assertSame('tt7654321', $metadata->imdbId);
    }

    public function test_release_name_subtitle_markers_populate_canonical_metadata_hints(): void
    {
        $release = '22.Jump.Street.2014.DKSUBS.720p.BluRay.x264-iRL';
        $extracted = $this->extractor->extract($this->samplePayload($release));
        $this->assertSame('da', $extracted->subtitles);

        $withoutMarker = $this->extractor->extract($this->samplePayload('22.Jump.Street.2014.720p.BluRay'));
        $this->assertNull($withoutMarker->subtitles);

        $withNfo = $this->extractor->extract($this->samplePayload($release), 'Subtitles: ENG');
        $this->assertSame('en', $withNfo->subtitles);
    }

    public function test_multiple_release_subtitle_markers_are_extracted_and_nfo_stays_authoritative(): void
    {
        $release = '22.Example.2024.DKSUBS.SWESUBS.NORSUBS.FINSUBS.ENGSUBS';
        $metadata = $this->extractor->extract($this->samplePayload($release));
        $this->assertSame('da, sv, no, fi, en', $metadata->subtitles);

        $segmented = $this->extractor->extract($this->samplePayload('22.Example.SE-SUBS.FIN.SUBS'));
        $this->assertSame('sv, fi', $segmented->subtitles);

        $nfo = $this->extractor->extract($this->samplePayload($release), 'Subtitles: ENG, NOR');
        $this->assertSame('en, no', $nfo->subtitles);

        $legacy = $this->extractor->extract($this->samplePayload($release), "AUDiO LANG: ENG.\nSUBTiTLES: DAN. FIN. NOR. SWE.");
        $this->assertSame('en', $legacy->audioLanguage);
        $this->assertSame('da, fi, no, sv', $legacy->subtitles);

        $undotted = $this->extractor->extract($this->samplePayload($release), 'Subtitles: DAN FIN NOR SWE');
        $this->assertSame('da, fi, no, sv', $undotted->subtitles);

        foreach (['NORDICSUBS', 'SCANDISUBS', 'MULTISUBS', 'NOTSWESUBSOTHER'] as $token) {
            $unknown = $this->extractor->extract($this->samplePayload('22.Example.'.$token.'.1080p'));
            $this->assertNull($unknown->subtitles);
        }
    }

    public function test_explicit_nfo_subtitle_declarations_are_not_overwritten_by_filename_markers(): void
    {
        $payload = $this->samplePayload('22.Example.DKSUBS.SWESUBS.1080p');

        $english = $this->extractor->extract($payload, 'Subtitles: English');
        $this->assertSame('en', $english->subtitles);

        $none = $this->extractor->extract($payload, 'Subtitles: None');
        $this->assertSame('none', $none->subtitles);

        $notAvailable = $this->extractor->extract($payload, 'Subtitles: N/A');
        $this->assertSame('n/a', $notAvailable->subtitles);

        $empty = $this->extractor->extract($payload, "Subtitles:\nVideo: 1080p");
        $this->assertSame('unspecified', $empty->subtitles);

        $unknown = $this->extractor->extract($payload, 'Subtitles: LanguageToBeVerified');
        $this->assertSame('languagetobeverified', $unknown->subtitles);
    }

    private function samplePayload(string $name): string
    {
        return app(BencodeService::class)->encode([
            'announce' => 'http://localhost/announce',
            'info' => [
                'name' => $name,
                'piece length' => 16384,
                'length' => 2048,
                'pieces' => str_repeat('a', 20),
            ],
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Resources\Support\TorrentMetadataView;
use App\Models\RssFeedPreset;
use App\Models\Torrent;
use App\Models\TorrentMetadata;
use App\Models\User;
use App\Models\UserStat;
use App\Services\Rss\RssFeedFilterNormalizer;
use App\Services\Rss\TorrentRssFilterMatcher;
use Tests\TestCase;

final class SubtitleBrowseRssParityTest extends TestCase
{
    public function test_dksubs_release_with_missing_metadata_matches_danish_and_da_in_browse_and_saved_rss(): void
    {
        $member = $this->rssUser();
        $match = Torrent::factory()->create([
            'name' => '22.Jump.Street.2014.DKSUBS.720p.BluRay.x264-iRL',
        ]);
        TorrentMetadata::query()->create(['torrent_id' => $match->id, 'title' => '22 Jump Street']);
        $unrelated = Torrent::factory()->create(['name' => '22.Jump.Street.2014.720p.BluRay']);
        TorrentMetadata::query()->create(['torrent_id' => $unrelated->id, 'title' => '22 Jump Street Other']);

        self::assertSame('da', TorrentMetadataView::forTorrent($match->fresh())['subtitles']);

        foreach (['Danish', 'da', 'dansk'] as $language) {
            $this->actingAs($member)->get(route('torrents.index', [
                'q' => '22', 'subtitle_language' => $language, 'grouped' => '0',
            ]))->assertOk()->assertSee($match->name)->assertDontSee($unrelated->name);

            $this->get(route('rss.feed', [
                'token' => $member->rss_token, 'q' => '22', 'subtitle_language' => $language,
            ]))->assertOk()->assertSee($match->name)->assertDontSee($unrelated->name);
        }

        $preset = RssFeedPreset::factory()->create([
            'user_id' => $member->id,
            'filters' => ['q' => '22', 'subtitle_language' => 'Danish'],
        ]);
        $this->get(route('rss.presets.feed', [
            'token' => $member->rss_token, 'preset' => $preset->public_id,
        ]))->assertOk()->assertSee($match->name)->assertDontSee($unrelated->name);
    }

    public function test_comma_separated_subtitles_match_danish_alias_in_both_search_paths(): void
    {
        $member = $this->rssUser();
        $match = Torrent::factory()->create(['name' => '22.Nordic.Release']);
        TorrentMetadata::query()->create([
            'torrent_id' => $match->id,
            'subtitle_language' => null,
            'subtitles' => 'da,se,no',
        ]);
        $other = Torrent::factory()->create(['name' => '22.English.Only']);
        TorrentMetadata::query()->create(['torrent_id' => $other->id, 'subtitles' => 'en']);

        foreach (['Danish', 'da'] as $language) {
            $this->actingAs($member)->get(route('torrents.index', [
                'q' => '22', 'subtitle_language' => $language, 'grouped' => '0',
            ]))->assertOk()->assertSee($match->name)->assertDontSee($other->name);

            $this->get(route('rss.feed', [
                'token' => $member->rss_token, 'q' => '22', 'subtitle_language' => $language,
            ]))->assertOk()->assertSee($match->name)->assertDontSee($other->name);
        }

        $this->actingAs($member)->get(route('torrents.index', [
            'q' => '22', 'subtitle_language' => 'Swedish', 'grouped' => '0',
        ]))->assertOk()->assertSee($match->name)->assertDontSee($other->name);
    }

    public function test_inferred_danish_never_overrides_explicit_non_danish_metadata(): void
    {
        $member = $this->rssUser();
        $explicit = Torrent::factory()->create(['name' => '22.Explicit.DKSUBS.Release']);
        TorrentMetadata::query()->create([
            'torrent_id' => $explicit->id, 'subtitles' => 'English',
        ]);
        $embedded = Torrent::factory()->create(['name' => '22.NOTDKSUBSOTHER.Release']);
        TorrentMetadata::query()->create(['torrent_id' => $embedded->id]);

        self::assertSame('English', TorrentMetadataView::forTorrent($explicit)['subtitles']);
        self::assertNull(TorrentMetadataView::forTorrent($embedded)['subtitles']);

        $this->actingAs($member)->get(route('torrents.index', [
            'q' => '22', 'subtitle_language' => 'Danish', 'grouped' => '0',
        ]))->assertOk()->assertDontSee($explicit->name)->assertDontSee($embedded->name);

        $this->get(route('rss.feed', [
            'token' => $member->rss_token, 'q' => '22', 'subtitle_language' => 'Danish',
        ]))->assertOk()->assertDontSee($explicit->name)->assertDontSee($embedded->name);
    }

    private function rssUser(): User
    {
        $member = User::factory()->create();
        $member->rotateRssToken();
        UserStat::query()->create([
            'user_id' => $member->id,
            'uploaded_bytes' => 1_000_000,
            'downloaded_bytes' => 1,
        ]);

        return $member->refresh();
    }
}

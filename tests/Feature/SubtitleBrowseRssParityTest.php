<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Resources\Support\TorrentMetadataView;
use App\Models\RssFeedPreset;
use App\Models\Torrent;
use App\Models\TorrentMetadata;
use App\Models\User;
use App\Models\UserStat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SubtitleBrowseRssParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_browse_and_rss_match_danish_aliases_after_canonical_metadata_is_recorded(): void
    {
        $member = $this->rssUser();
        $match = Torrent::factory()->create([
            'name' => '22.Jump.Street.2014.DKSUBS.720p.BluRay.x264-iRL',
        ]);
        TorrentMetadata::query()->create(['torrent_id' => $match->id, 'subtitles' => 'da']);
        $unrelated = Torrent::factory()->create(['name' => '22.Jump.Street.2014.720p.BluRay']);
        TorrentMetadata::query()->create(['torrent_id' => $unrelated->id]);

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

    public function test_comma_separated_subtitles_match_danish_and_swedish_aliases(): void
    {
        $member = $this->rssUser();
        $match = Torrent::factory()->create(['name' => '22.Nordic.Release']);
        TorrentMetadata::query()->create(['torrent_id' => $match->id, 'subtitles' => 'da,se,no']);
        $other = Torrent::factory()->create(['name' => '22.English.Only']);
        TorrentMetadata::query()->create(['torrent_id' => $other->id, 'subtitles' => 'en']);

        foreach (['Danish', 'da', 'Swedish', 'se'] as $language) {
            $this->actingAs($member)->get(route('torrents.index', [
                'q' => '22', 'subtitle_language' => $language, 'grouped' => '0',
            ]))->assertOk()->assertSee($match->name)->assertDontSee($other->name);

            $this->get(route('rss.feed', [
                'token' => $member->rss_token, 'q' => '22', 'subtitle_language' => $language,
            ]))->assertOk()->assertSee($match->name)->assertDontSee($other->name);
        }
    }

    public function test_hyphenated_subtitle_locale_does_not_break_browse_or_rss(): void
    {
        $member = $this->rssUser();
        $match = Torrent::factory()->create(['name' => '22.Brazilian.Portuguese.Release']);
        TorrentMetadata::query()->create(['torrent_id' => $match->id, 'subtitles' => 'pt-BR']);
        $other = Torrent::factory()->create(['name' => '22.Other.Portuguese.Release']);
        TorrentMetadata::query()->create(['torrent_id' => $other->id, 'subtitles' => 'pt-PT']);

        $this->actingAs($member)->get(route('torrents.index', [
            'q' => '22', 'subtitle_language' => 'pt-BR', 'grouped' => '0',
        ]))->assertOk()->assertSee($match->name)->assertDontSee($other->name);

        $this->get(route('rss.feed', [
            'token' => $member->rss_token, 'q' => '22', 'subtitle_language' => 'pt-BR',
        ]))->assertOk()->assertSee($match->name)->assertDontSee($other->name);
    }

    public function test_dksubs_release_without_metadata_does_not_silently_claim_danish(): void
    {
        $member = $this->rssUser();
        $release = Torrent::factory()->create(['name' => '22.Jump.Street.2014.DKSUBS.720p.BluRay.x264-iRL']);
        TorrentMetadata::query()->create(['torrent_id' => $release->id]);

        self::assertNull(TorrentMetadataView::forTorrent($release)['subtitles']);

        $this->actingAs($member)->get(route('torrents.index', [
            'q' => '22', 'subtitle_language' => 'Danish', 'grouped' => '0',
        ]))->assertOk()->assertDontSee($release->name);

        $this->get(route('rss.feed', [
            'token' => $member->rss_token, 'q' => '22', 'subtitle_language' => 'Danish',
        ]))->assertOk()->assertDontSee($release->name);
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

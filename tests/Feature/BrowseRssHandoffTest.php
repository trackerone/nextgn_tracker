<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\RssFeedPreset;
use App\Models\SavedIntent;
use App\Models\Torrent;
use App\Models\TorrentMetadata;
use App\Models\User;
use App\Models\UserPermissionOverride;
use App\Models\UserStat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BrowseRssHandoffTest extends TestCase
{
    use RefreshDatabase;

    public function test_browse_exposes_a_prefilled_rss_preset_with_the_current_search_filters(): void
    {
        $member = User::factory()->create();
        $category = Category::factory()->create();

        $response = $this->actingAs($member)->get(route('torrents.index', [
            'q' => '22 jump rg:NTB',
            'type' => 'movie',
            'source' => 'WEB-DL',
            'category_id' => $category->id,
            'year' => 2014,
            'grouped' => '0',
        ]))->assertOk()->assertSee('Save this search as RSS feed');

        $document = new \DOMDocument;
        @$document->loadHTML((string) $response->getContent());
        $xpath = new \DOMXPath($document);
        $links = $xpath->query('//a[contains(text(), "Save this search as RSS feed")]');
        self::assertNotFalse($links);
        self::assertSame(1, $links->length);

        $url = (string) $links->item(0)?->attributes?->getNamedItem('href')?->nodeValue;
        self::assertSame(route('account.rss.presets.create'), strtok($url, '?'));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        self::assertSame([
            'q' => '22 jump',
            'type' => 'movie',
            'release_group' => 'NTB',
            'source' => 'WEB-DL',
            'year' => '2014',
            'category' => (string) $category->id,
        ], array_intersect_key($params, array_flip(['q', 'type', 'release_group', 'source', 'year', 'category'])));
        self::assertArrayNotHasKey('grouped', $params);

        $this->get($url)->assertOk()
            ->assertSee('value="22 jump"', false)
            ->assertSee('value="2014"', false)
            ->assertSee('value="NTB"', false);
    }

    public function test_saved_browse_view_keeps_year_and_alias_filters_in_a_preset_and_rss_feed(): void
    {
        $member = User::factory()->create();
        $member->rotateRssToken();
        UserStat::query()->create([
            'user_id' => $member->id,
            'uploaded_bytes' => 1_000_000,
            'downloaded_bytes' => 1,
        ]);
        $category = Category::factory()->create();
        $match = Torrent::factory()->create([
            'name' => '22.Jump.Street.2014.1080p',
            'category_id' => $category->id,
        ]);
        $other = Torrent::factory()->create([
            'name' => '22.Other.Movie.2014.1080p',
            'category_id' => $category->id,
        ]);
        TorrentMetadata::query()->create([
            'torrent_id' => $match->id,
            'type' => 'movie',
            'source' => 'WEB-DL',
            'release_group' => 'NTB',
            'year' => 2014,
        ]);
        TorrentMetadata::query()->create([
            'torrent_id' => $other->id,
            'type' => 'movie',
            'source' => 'WEB-DL',
            'release_group' => 'NTB',
            'year' => 2014,
        ]);

        $this->actingAs($member)->post(route('account.saved-intents.store'), [
            'name' => 'Jump 2014 view',
            'q' => '22 jump rg:NTB',
            'year' => 2014,
            'category_id' => $category->id,
            'type' => 'movie',
        ])->assertRedirect(route('account.saved-intents.index'));

        $saved = SavedIntent::query()->where('user_id', $member->id)->firstOrFail();
        self::assertSame(2014, $saved->criteria['year']);

        $savedPage = $this->get(route('account.saved-intents.index'))->assertOk();
        $expectedPresetUrl = route('account.rss.presets.create', [
            'q' => '22 jump rg:NTB',
            'type' => 'movie',
            'category' => $category->id,
            'year' => 2014,
        ]);
        $document = new \DOMDocument;
        @$document->loadHTML((string) $savedPage->getContent());
        $links = (new \DOMXPath($document))->query('//a[contains(text(), "Create RSS preset")]');
        self::assertNotFalse($links);
        self::assertSame(1, $links->length);
        $href = (string) $links->item(0)?->attributes?->getNamedItem('href')?->nodeValue;
        self::assertSame(route('account.rss.presets.create'), strtok($href, '?'));
        parse_str((string) parse_url($href, PHP_URL_QUERY), $savedCriteria);
        self::assertSame('22 jump rg:NTB', $savedCriteria['q'] ?? null);
        self::assertSame('2014', $savedCriteria['year'] ?? null);
        self::assertSame((string) $category->id, $savedCriteria['category'] ?? null);

        $this->get($expectedPresetUrl)->assertOk()->assertSee('value="2014"', false);

        $this->post(route('account.rss.presets.store'), [
            'name' => 'Jump RSS',
            'q' => '22 jump rg:NTB',
            'type' => 'movie',
            'category' => $category->id,
            'year' => 2014,
        ])->assertRedirect(route('account.rss.index'));

        $preset = RssFeedPreset::query()->where('user_id', $member->id)->firstOrFail();
        self::assertSame('22 jump', $preset->filters['q']);
        self::assertSame('NTB', $preset->filters['release_group']);
        self::assertSame(2014, $preset->filters['year']);

        $this->get(route('rss.presets.feed', [
            'token' => $member->rss_token,
            'preset' => $preset->public_id,
        ]))->assertOk()->assertSee($match->name)->assertDontSee($other->name);
    }

    public function test_raw_rss_uses_browse_aliases_and_release_name_separators(): void
    {
        $member = User::factory()->create();
        $member->rotateRssToken();
        UserStat::query()->create([
            'user_id' => $member->id,
            'uploaded_bytes' => 1_000_000,
            'downloaded_bytes' => 1,
        ]);
        $match = Torrent::factory()->create(['name' => '22.Jump.Street.2014.1080p']);
        $miss = Torrent::factory()->create(['name' => '22.Different.Street.2014.1080p']);
        TorrentMetadata::query()->create(['torrent_id' => $match->id, 'year' => 2014, 'release_group' => 'NTB']);
        TorrentMetadata::query()->create(['torrent_id' => $miss->id, 'year' => 2014, 'release_group' => 'FLUX']);

        $feed = $this->get(route('rss.feed', [
            'token' => $member->rss_token,
            'q' => '22 jump rg:NTB year:2014',
        ]));

        $feed->assertOk()->assertSee($match->name)->assertDontSee($miss->name);
    }

    public function test_rss_separator_only_queries_do_not_match_every_release(): void
    {
        $member = User::factory()->create();
        $member->rotateRssToken();
        UserStat::query()->create([
            'user_id' => $member->id,
            'uploaded_bytes' => 1_000_000,
            'downloaded_bytes' => 1,
        ]);

        $match = Torrent::factory()->create(['name' => 'Special -- Release']);
        $unrelated = Torrent::factory()->create(['name' => 'Ordinary Release']);

        $this->get(route('rss.feed', [
            'token' => $member->rss_token,
            'q' => '--',
        ]))->assertOk()->assertSee($match->name)->assertDontSee($unrelated->name);

        $this->get(route('rss.feed', [
            'token' => $member->rss_token,
            'q' => '...',
        ]))->assertOk()->assertDontSee($unrelated->name);
    }

    public function test_multiselect_subtitles_survive_browse_rss_and_saved_intent_handoff(): void
    {
        $member = User::factory()->create();
        $member->rotateRssToken();
        UserStat::query()->create([
            'user_id' => $member->id,
            'uploaded_bytes' => 1_000_000,
            'downloaded_bytes' => 1,
        ]);
        $danish = Torrent::factory()->create(['name' => 'Multi Filter Danish']);
        $japanese = Torrent::factory()->create(['name' => 'Multi Filter Japanese']);
        $excluded = Torrent::factory()->create(['name' => 'Multi Filter Korean']);
        foreach ([[$danish, 'da'], [$japanese, 'Japanese'], [$excluded, 'Korean']] as [$torrent, $subtitles]) {
            TorrentMetadata::query()->create(['torrent_id' => $torrent->id, 'subtitles' => $subtitles]);
        }

        $languages = 'da,sv,no,fi,en,de,fr,es,nl,pl,pt,japanese,italian';
        $criteria = ['q' => 'Multi Filter', 'subtitle_language' => $languages];
        $this->actingAs($member)->get(route('torrents.index', $criteria))
            ->assertOk()->assertSee('id="browse-subtitle-choices"', false)
            ->assertSee($danish->name)->assertSee($japanese->name)->assertDontSee($excluded->name)
            ->assertSee(e(route('account.rss.presets.create', $criteria)), false);

        $this->post(route('account.saved-intents.store'), ['name' => 'Multi subtitle view', ...$criteria])
            ->assertRedirect(route('account.saved-intents.index'));
        self::assertSame($languages, SavedIntent::query()->where('user_id', $member->id)->firstOrFail()->criteria['subtitle_language']);

        $this->get(route('account.rss.presets.create', $criteria))->assertOk()->assertSee('value="'.$languages.'"', false);
        $this->post(route('account.rss.presets.store'), ['name' => 'Multi subtitle feed', ...$criteria])
            ->assertRedirect(route('account.rss.index'));
        $preset = RssFeedPreset::query()->where('user_id', $member->id)->firstOrFail();
        self::assertSame($languages, $preset->filters['subtitle_language']);

        foreach ([
            route('rss.feed', ['token' => $member->rss_token, ...$criteria]),
            route('rss.presets.feed', ['token' => $member->rss_token, 'preset' => $preset->public_id]),
        ] as $url) {
            $this->get($url)->assertOk()->assertSee($danish->name)->assertSee($japanese->name)->assertDontSee($excluded->name);
        }
    }

    public function test_rss_preset_handoff_is_hidden_when_rss_permission_is_revoked(): void
    {
        $member = User::factory()->create();
        UserPermissionOverride::query()->create([
            'user_id' => $member->id,
            'permission' => 'rss.access',
            'allowed' => false,
        ]);

        $this->actingAs($member)->get(route('torrents.index'))
            ->assertOk()->assertDontSee('Save this search as RSS feed');

        $this->get(route('account.rss.presets.create'))->assertForbidden();
    }
}

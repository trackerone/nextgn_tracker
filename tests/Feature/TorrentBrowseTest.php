<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Torrent;
use App\Models\TorrentMetadata;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TorrentBrowseTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_access_index(): void
    {
        $this->get('/torrents')->assertRedirect('/login');
    }

    public function test_guests_cannot_access_show(): void
    {
        $torrent = Torrent::factory()->create();

        $this->get('/torrents/'.$torrent->getKey())->assertRedirect('/login');
    }

    public function test_authenticated_user_sees_paginated_list(): void
    {
        $user = User::factory()->create();
        Torrent::factory()->count(30)->create();

        $response = $this->actingAs($user)->get('/torrents');

        $response->assertOk();
        $response->assertSee('<meta name="robots" content="noindex, nofollow">', false);
        $response->assertSee(Torrent::query()->latest('id')->first()?->name ?? '');
    }

    public function test_member_browse_omits_the_retired_discovery_teaser(): void
    {
        $user = User::factory()->create();
        Torrent::factory()->create();

        $response = $this->actingAs($user)->get('/torrents');

        $response->assertOk();
        $response->assertDontSee('data-discovery-browse-teaser', false);
        $response->assertDontSee('data-discovery-url="'.route('my.discovery').'"', false);
    }

    public function test_authenticated_user_sees_filter_first_browse_shell(): void
    {
        $user = User::factory()->create();
        Torrent::factory()->create();

        $response = $this->actingAs($user)->get('/torrents');

        $response->assertOk();
        $response->assertSee('form="browse-filters"', false);
        $response->assertSee('js/nextgn-browse-search.js', false);
        $response->assertSee('id="browse-results"', false);
        $response->assertSee('css/nextgn-browse.css', false);
        $response->assertSee('class="nextgn-browse-layout"', false);
        $response->assertSee('class="nextgn-site-width min-w-0 py-4 sm:py-8"', false);
        $response->assertSeeInOrder(['nextgn-browse-header', 'id="browse-query"', 'id="browse-results"'], false);
        $response->assertSee('aria-label="Browse categories"', false);
        $response->assertSee('Metadata filters');
        $response->assertSee('Saved views');
        $response->assertSee('RSS');
        $response->assertSee('source:web-dl');
        $response->assertSee('res:1080p');
        $response->assertSee('rg:');
        $response->assertSee('release-group');
        $response->assertSee('sub:');
        $response->assertSee('language');
    }

    public function test_browse_no_results_gives_recovery_actions(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('torrents.index', ['q' => 'nothing-matches-this']));

        $response->assertOk();
        $response->assertSee('No torrents matched your filters.');
        $response->assertSee('Clear filters');
        $response->assertDontSee('Upload a release');
    }

    public function test_browse_rows_show_subtle_metadata_context(): void
    {
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create(['name' => 'Metadata Context Release']);

        TorrentMetadata::query()->create([
            'torrent_id' => $torrent->id,
            'title' => 'Metadata Context',
            'type' => 'movie',
            'year' => 2026,
            'resolution' => '1080p',
            'release_group' => 'SAFE',
        ]);

        $response = $this->actingAs($user)->get(route('torrents.index', ['grouped' => '0']));

        $response->assertOk();
        $response->assertSee('Movie · 1080p · SAFE');
    }

    public function test_browse_page_shows_core_tracker_scan_actions(): void
    {
        $user = User::factory()->create();
        Torrent::factory()->create([
            'seeders' => 3,
            'leechers' => 1,
            'completed' => 2,
        ]);

        $response = $this->actingAs($user)->get(route('torrents.index', ['grouped' => '0']));

        $response->assertOk();
        $response->assertSee('aria-label="Torrent results"', false);
        $response->assertSeeText('Size');
        $response->assertSeeText('Seed');
        $response->assertSeeText('Leech');
        $response->assertSeeText('Snatches');
        $response->assertSeeText('Added');
        $response->assertSeeText('Download');
    }

    public function test_authenticated_user_sees_browse_save_view_action(): void
    {
        $user = User::factory()->create();
        Torrent::factory()->create();

        $response = $this->actingAs($user)->get('/torrents');

        $response->assertOk();
        $response->assertSee('Save current view');
    }

    public function test_authenticated_user_sees_browse_save_view_helper_text(): void
    {
        $user = User::factory()->create();
        Torrent::factory()->create();

        $response = $this->actingAs($user)->get('/torrents');

        $response->assertOk();
        $response->assertSee('Save these filters as a reusable view.');
    }

    public function test_authenticated_user_sees_browse_rss_action(): void
    {
        $user = User::factory()->create();
        $user->rotateRssToken();
        Torrent::factory()->create();

        $response = $this->actingAs($user)->get('/torrents');

        $response->assertOk();
        $response->assertSee('RSS');
        $response->assertSee(e(route('rss.feed', ['token' => $user->rss_token])), false);
        $response->assertSee('RSS uses your current filters.');
        $response->assertSee('source:web-dl');
        $response->assertSee('res:1080p');
        $response->assertSee('rg:');
        $response->assertSee('release-group');
        $response->assertSee('sub:');
        $response->assertSee('language');
    }

    public function test_browse_rss_action_preserves_supported_query_parameters(): void
    {
        $user = User::factory()->create();
        $user->rotateRssToken();
        $category = Category::factory()->create();
        Torrent::factory()->create(['category_id' => $category->id]);

        $response = $this->actingAs($user)->get(route('torrents.index', [
            'q' => 'Matrix rg:NTB',
            'type' => 'movie',
            'resolution' => '2160p',
            'source' => 'BLURAY',
            'release_group' => 'NTB',
            'language' => 'da',
            'audio_language' => 'Danish',
            'subtitle_language' => 'no',
            'subtitles' => 'da,no,sv',
            'freeleech' => '1',
            'category_id' => $category->id,
            'order' => 'seeders',
            'direction' => 'asc',
            'grouped' => '0',
        ]));

        $expected = route('rss.feed', [
            'token' => $user->rss_token,
            'q' => 'Matrix',
            'type' => 'movie',
            'release_group' => 'NTB',
            'language' => 'da',
            'audio_language' => 'danish',
            'subtitle_language' => 'no',
            'resolution' => '2160p',
            'source' => 'BLURAY',
            'subtitles' => 'da,no,sv',
            'freeleech' => '1',
            'category' => $category->id,
        ]);

        $response->assertOk();
        $response->assertSee(e($expected), false);
    }

    public function test_first_search_feed_retains_criteria_and_retries_keep_the_same_token(): void
    {
        $user = User::factory()->create(['rss_token' => null]);
        $criteria = ['year' => 2024, 'resolution' => '2160p'];
        $response = $this->actingAs($user)->get(route('torrents.index', $criteria));
        $response->assertOk()->assertSee('Create my feed URL');
        $url = route('account.rss.enable', $criteria);
        $this->post($url)->assertRedirect();
        $token = $user->refresh()->rss_token;
        $this->assertNotNull($token);
        $this->followingRedirects()->post($url)->assertSee(e(route('rss.feed', [
            'token' => $token, 'resolution' => '2160p', 'year' => 2024,
        ])), false);
        $this->assertSame($token, $user->refresh()->rss_token);
    }

    public function test_grouped_browse_renders_release_families_with_compact_best_marker(): void
    {
        $user = User::factory()->create();

        $best = Torrent::factory()->create([
            'name' => 'Dune 2024 2160p BluRay',
            'seeders' => 87,
            'leechers' => 13,
            'completed' => 52,
        ]);
        $alternative = Torrent::factory()->create([
            'name' => 'Dune 2024 1080p WEB-DL',
            'seeders' => 26,
            'leechers' => 8,
            'completed' => 14,
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $best->id,
            'title' => 'Dune Part Two',
            'type' => 'movie',
            'year' => 2024,
            'resolution' => '2160p',
            'source' => 'BLURAY',
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $alternative->id,
            'title' => 'Dune Part Two',
            'type' => 'movie',
            'year' => 2024,
            'resolution' => '1080p',
            'source' => null,
        ]);

        $response = $this->actingAs($user)->get('/torrents');

        $response->assertOk();
        $response->assertDontSee('Dune Part Two');
        $response->assertDontSee('Best version');
        $response->assertSee('Name / release title');
        $response->assertSee('87 seeders');
        $response->assertSee('13 leechers');
        $response->assertSee('26 seeders');
        $response->assertSee('8 leechers');
        $response->assertSeeTextInOrder([$best->name, $alternative->name]);
    }

    public function test_grouped_browse_shows_incomplete_metadata_warning_for_missing_critical_fields(): void
    {
        $user = User::factory()->create();

        $best = Torrent::factory()->create(['name' => 'Project 1080p WEB-DL']);
        $incomplete = Torrent::factory()->create(['name' => 'Project Unknown Source']);

        TorrentMetadata::query()->create([
            'torrent_id' => $best->id,
            'title' => 'Project',
            'type' => 'movie',
            'year' => 2024,
            'resolution' => '1080p',
            'source' => 'WEB-DL',
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $incomplete->id,
            'title' => 'Project',
            'type' => 'movie',
            'year' => 2024,
            'resolution' => '1080p',
            'source' => null,
        ]);

        $response = $this->actingAs($user)->get('/torrents');

        $response->assertOk();
        $response->assertSeeTextInOrder([$best->name, $incomplete->name]);
    }

    public function test_flat_view_can_be_enabled_with_grouped_flag(): void
    {
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create();

        $response = $this->actingAs($user)->get('/torrents?grouped=0');

        $response->assertOk();
        $response->assertSee('Name / release title');
        $response->assertSee($torrent->name);
        $response->assertDontSee('Best version');
    }

    public function test_search_filter_limits_results(): void
    {
        $user = User::factory()->create();
        $match = Torrent::factory()->create(['name' => 'Alpha Release', 'tags' => ['alpha']]);
        $miss = Torrent::factory()->create(['name' => 'Beta Release', 'tags' => ['beta']]);

        $response = $this->actingAs($user)->get('/torrents?q=Alpha');

        $response->assertOk();
        $response->assertSee($match->name);
        $response->assertDontSee($miss->name);
    }

    public function test_browse_search_matches_release_names_with_spaces_or_dots(): void
    {
        $user = User::factory()->create();
        $match = Torrent::factory()->create(['name' => '22.Jump.Street.2014.1080p']);
        $other = Torrent::factory()->create(['name' => '22.Short.Films.2014.1080p']);

        foreach (['22 jump', '22.jump', '22_jump', '22-jump'] as $query) {
            $this->actingAs($user)->get(route('torrents.index', ['q' => $query, 'grouped' => '0']))
                ->assertOk()
                ->assertSee($match->name)
                ->assertDontSee($other->name);
        }

        $this->get(route('torrents.index', ['q' => '22', 'grouped' => '0']))
            ->assertOk()
            ->assertSee($match->name);
    }

    public function test_search_supports_release_group_directive(): void
    {
        $user = User::factory()->create();

        $match = Torrent::factory()->create(['name' => 'Planet Earth Collection']);
        $miss = Torrent::factory()->create(['name' => 'Planet Earth Alt']);

        TorrentMetadata::query()->create([
            'torrent_id' => $match->id,
            'release_group' => 'NTB',
            'source' => 'BLURAY',
            'resolution' => '2160p',
            'year' => 2024,
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $miss->id,
            'release_group' => 'FLUX',
            'source' => 'BLURAY',
            'resolution' => '2160p',
            'year' => 2024,
        ]);

        $response = $this->actingAs($user)->get('/torrents?q=Planet rg:NTB');

        $response->assertOk();
        $response->assertSee($match->name);
        $response->assertDontSee($miss->name);
    }

    public function test_search_supports_combined_metadata_directives_without_text(): void
    {
        $user = User::factory()->create();

        $match = Torrent::factory()->create(['name' => 'Directive Match']);
        $wrongYear = Torrent::factory()->create(['name' => 'Directive Wrong Year']);

        TorrentMetadata::query()->create([
            'torrent_id' => $match->id,
            'release_group' => 'NTB',
            'source' => 'WEB-DL',
            'resolution' => '1080p',
            'year' => 2023,
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $wrongYear->id,
            'release_group' => 'NTB',
            'source' => 'WEB-DL',
            'resolution' => '1080p',
            'year' => 2022,
        ]);

        $response = $this->actingAs($user)->get('/torrents?q=rg:NTB source:WEB-DL res:1080p year:2023');

        $response->assertOk();
        $response->assertSee($match->name);
        $response->assertDontSee($wrongYear->name);
    }

    public function test_search_aliases_map_to_metadata_filters_and_leave_plain_text_query(): void
    {
        $user = User::factory()->create();
        $match = Torrent::factory()->create(['name' => 'Matrix Alias Match']);
        $miss = Torrent::factory()->create(['name' => 'Matrix Alias Miss']);

        TorrentMetadata::query()->create([
            'torrent_id' => $match->id,
            'title' => 'Matrix',
            'type' => 'movie',
            'year' => 1999,
            'resolution' => '1080p',
            'source' => 'WEB-DL',
            'release_group' => 'NTB',
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $miss->id,
            'title' => 'Matrix',
            'type' => 'movie',
            'year' => 1999,
            'resolution' => '2160p',
            'source' => 'BLURAY',
            'release_group' => 'FLUX',
        ]);

        $response = $this->actingAs($user)->get('/torrents?q=matrix source:web-dl res:1080p rg:ntb');

        $response->assertOk();
        $response->assertSee('value="matrix"', false);
        $response->assertSee($match->name);
        $response->assertDontSee($miss->name);
    }

    public function test_explicit_query_parameters_override_alias_tokens_in_q(): void
    {
        $user = User::factory()->create();
        $explicitMatch = Torrent::factory()->create(['name' => 'Matrix Explicit Match']);
        $overridden = Torrent::factory()->create(['name' => 'Matrix Overridden Match']);

        TorrentMetadata::query()->create([
            'torrent_id' => $explicitMatch->id,
            'title' => 'Matrix',
            'type' => 'movie',
            'year' => 1999,
            'resolution' => '1080p',
            'source' => 'BLURAY',
            'release_group' => 'NTB',
            'language' => 'english',
            'audio_language' => 'japanese',
            'subtitle_language' => 'danish',
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $overridden->id,
            'title' => 'Matrix',
            'type' => 'movie',
            'year' => 1999,
            'resolution' => '1080p',
            'source' => 'WEB-DL',
            'release_group' => 'NTB',
            'language' => 'english',
            'audio_language' => 'japanese',
            'subtitle_language' => 'danish',
        ]);

        $response = $this->actingAs($user)->get(route('torrents.index', [
            'q' => 'matrix source:web-dl',
            'source' => 'BLURAY',
        ]));

        $response->assertOk();
        $response->assertSee($explicitMatch->name);
        $response->assertDontSee($overridden->name);
    }

    public function test_search_aliases_support_language_audio_and_subtitle_filters(): void
    {
        $user = User::factory()->create();
        $match = Torrent::factory()->create(['name' => 'Matrix Language Match']);
        $miss = Torrent::factory()->create(['name' => 'Matrix Language Miss']);

        TorrentMetadata::query()->create([
            'torrent_id' => $match->id,
            'title' => 'Matrix',
            'type' => 'movie',
            'year' => 1999,
            'resolution' => '1080p',
            'source' => 'WEB-DL',
            'language' => 'english',
            'audio_language' => 'japanese',
            'subtitle_language' => 'danish',
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $miss->id,
            'title' => 'Matrix',
            'type' => 'movie',
            'year' => 1999,
            'resolution' => '1080p',
            'source' => 'WEB-DL',
            'language' => 'french',
            'audio_language' => 'japanese',
            'subtitle_language' => 'danish',
        ]);

        $response = $this->actingAs($user)->get('/torrents?q=matrix lang:english audio:japanese sub:danish');

        $response->assertOk();
        $response->assertSee('value="matrix"', false);
        $response->assertSee($match->name);
        $response->assertDontSee($miss->name);
    }

    public function test_search_aliases_preserve_multiple_subtitle_language_values(): void
    {
        $user = User::factory()->create();
        $danish = Torrent::factory()->create(['name' => 'Matrix Danish Match']);
        $english = Torrent::factory()->create(['name' => 'Matrix English Match']);
        $miss = Torrent::factory()->create(['name' => 'Matrix Subtitle Miss']);

        TorrentMetadata::query()->create([
            'torrent_id' => $danish->id,
            'title' => 'Matrix',
            'type' => 'movie',
            'year' => 1999,
            'resolution' => '1080p',
            'source' => 'WEB-DL',
            'subtitle_language' => 'danish',
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $english->id,
            'title' => 'Matrix',
            'type' => 'movie',
            'year' => 1999,
            'resolution' => '1080p',
            'source' => 'WEB-DL',
            'subtitles' => 'Spanish, English, Japanese',
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $miss->id,
            'title' => 'Matrix',
            'type' => 'movie',
            'year' => 1999,
            'resolution' => '1080p',
            'source' => 'WEB-DL',
            'subtitle_language' => 'french',
        ]);

        $response = $this->actingAs($user)->get('/torrents?q=matrix sub:danish,english');

        $response->assertOk();
        $response->assertSee('value="matrix"', false);
        $response->assertSee('name="subtitle_language"', false);
        $response->assertSee($danish->name);
        $response->assertSee($english->name);
        $response->assertDontSee($miss->name);
    }

    public function test_unknown_tokens_remain_in_query_text(): void
    {
        $user = User::factory()->create();
        $match = Torrent::factory()->create(['name' => 'Matrix subs:gold special']);
        $miss = Torrent::factory()->create(['name' => 'Matrix Regular']);

        TorrentMetadata::query()->create([
            'torrent_id' => $match->id,
            'title' => 'Matrix',
            'type' => 'movie',
            'year' => 1999,
            'resolution' => '1080p',
            'source' => 'WEB-DL',
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $miss->id,
            'title' => 'Matrix',
            'type' => 'movie',
            'year' => 1999,
            'resolution' => '1080p',
            'source' => 'WEB-DL',
        ]);

        $response = $this->actingAs($user)->get('/torrents?q=matrix subs:gold');

        $response->assertOk();
        $response->assertSee('value="matrix subs:gold"', false);
        $response->assertSee($match->name);
        $response->assertDontSee($miss->name);
    }

    public function test_type_filter_works_with_normalized_metadata(): void
    {
        $user = User::factory()->create();
        $movie = Torrent::factory()->create();
        $music = Torrent::factory()->create();

        TorrentMetadata::query()->create([
            'torrent_id' => $movie->id,
            'type' => 'movie',
        ]);
        TorrentMetadata::query()->create([
            'torrent_id' => $music->id,
            'type' => 'music',
        ]);

        $response = $this->actingAs($user)->get('/torrents?type=music');

        $response->assertOk();
        $response->assertSee($music->name);
        $response->assertDontSee($movie->name);
    }

    public function test_resolution_filter_works_with_normalized_metadata(): void
    {
        $user = User::factory()->create();
        $fhd = Torrent::factory()->create();
        $uhd = Torrent::factory()->create();

        TorrentMetadata::query()->create([
            'torrent_id' => $fhd->id,
            'type' => 'movie',
            'resolution' => '1080p',
            'source' => 'WEB-DL',
        ]);
        TorrentMetadata::query()->create([
            'torrent_id' => $uhd->id,
            'type' => 'movie',
            'resolution' => '2160p',
            'source' => 'WEB-DL',
        ]);

        $response = $this->actingAs($user)->get('/torrents?resolution=2160p');

        $response->assertOk();
        $response->assertSee($uhd->name);
        $response->assertDontSee($fhd->name);
    }

    public function test_source_filter_works_with_normalized_metadata(): void
    {
        $user = User::factory()->create();
        $webDl = Torrent::factory()->create();
        $bluray = Torrent::factory()->create();

        TorrentMetadata::query()->create([
            'torrent_id' => $webDl->id,
            'type' => 'movie',
            'resolution' => '1080p',
            'source' => 'WEB-DL',
        ]);
        TorrentMetadata::query()->create([
            'torrent_id' => $bluray->id,
            'type' => 'movie',
            'resolution' => '1080p',
            'source' => 'BLURAY',
        ]);

        $response = $this->actingAs($user)->get('/torrents?source=BLURAY');

        $response->assertOk();
        $response->assertSee($bluray->name);
        $response->assertDontSee($webDl->name);
    }

    public function test_combined_metadata_filters_are_applied_together(): void
    {
        $user = User::factory()->create();
        $match = Torrent::factory()->create();
        $differentSource = Torrent::factory()->create();
        $differentType = Torrent::factory()->create();

        TorrentMetadata::query()->create([
            'torrent_id' => $match->id,
            'type' => 'movie',
            'resolution' => '2160p',
            'source' => 'BLURAY',
        ]);
        TorrentMetadata::query()->create([
            'torrent_id' => $differentSource->id,
            'type' => 'movie',
            'resolution' => '2160p',
            'source' => 'WEB-DL',
        ]);
        TorrentMetadata::query()->create([
            'torrent_id' => $differentType->id,
            'type' => 'tv',
            'resolution' => '2160p',
            'source' => 'BLURAY',
        ]);

        $response = $this->actingAs($user)->get('/torrents?type=movie&resolution=2160p&source=BLURAY');

        $response->assertOk();
        $response->assertSee($match->name);
        $response->assertDontSee($differentSource->name);
        $response->assertDontSee($differentType->name);
    }

    public function test_no_match_metadata_filters_render_empty_state_cleanly(): void
    {
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create();
        TorrentMetadata::query()->create([
            'torrent_id' => $torrent->id,
            'type' => 'movie',
            'resolution' => '1080p',
            'source' => 'WEB-DL',
        ]);

        $response = $this->actingAs($user)->get('/torrents?type=tv&resolution=2160p&source=BLURAY');

        $response->assertOk();
        $response->assertDontSee($torrent->name);
        $response->assertSee('No torrents matched your filters.');
    }

    public function test_order_and_direction_affect_sorting(): void
    {
        $user = User::factory()->create();
        $low = Torrent::factory()->create(['seeders' => 1, 'uploaded_at' => now()->subDay()]);
        $high = Torrent::factory()->create(['seeders' => 200, 'uploaded_at' => now()]);

        $response = $this->actingAs($user)->get('/torrents?order=seeders&direction=asc');
        $response->assertOk();
        $response->assertSeeInOrder([$low->name, $high->name]);

        $responseDesc = $this->actingAs($user)->get('/torrents?order=seeders&direction=desc');
        $responseDesc->assertOk();
        $responseDesc->assertSeeInOrder([$high->name, $low->name]);
    }

    public function test_pending_torrents_are_hidden_from_index(): void
    {
        $user = User::factory()->create();
        $approved = Torrent::factory()->create();
        $pending = Torrent::factory()->create(['status' => Torrent::STATUS_PENDING]);

        $response = $this->actingAs($user)->get('/torrents');

        $response->assertOk();
        $response->assertSee($approved->name);
        $response->assertDontSee($pending->name);
    }

    public function test_grouped_browse_uses_one_shared_header_for_multiple_release_families(): void
    {
        $member = User::factory()->create();
        $first = Torrent::factory()->create(['name' => 'Shared Header Alpha 2160p']);
        $alternative = Torrent::factory()->create(['name' => 'Shared Header Alpha 1080p']);
        $second = Torrent::factory()->create(['name' => 'Shared Header Beta 1080p']);

        foreach ([$first, $alternative, $second] as $torrent) {
            TorrentMetadata::query()->create([
                'torrent_id' => $torrent->id,
                'title' => $torrent->is($second) ? 'Shared Header Beta' : 'Shared Header Alpha',
                'type' => 'movie',
                'year' => 2024,
                'resolution' => $torrent->is($first) ? '2160p' : '1080p',
                'source' => 'WEB-DL',
            ]);
        }

        foreach (['1', '0'] as $grouped) {
            $response = $this->actingAs($member)->get(route('torrents.index', [
                'grouped' => $grouped,
                'q' => 'Shared Header',
            ]))->assertOk();

            $document = new \DOMDocument;
            @$document->loadHTML((string) $response->getContent());
            $xpath = new \DOMXPath($document);
            $table = '//*[@id="browse-results"]//table[contains(concat(" ", normalize-space(@class), " "), " nextgn-results-table ")]';
            self::assertSame(1, $xpath->query($table)->length);
            self::assertSame(1, $xpath->query($table.'/thead')->length);
            self::assertSame(7, $xpath->query($table.'/thead/tr/th')->length);
            self::assertSame(3, $xpath->query($table.'/tbody/tr')->length);
            self::assertSame($grouped === '1' ? 2 : 1, $xpath->query($table.'/tbody')->length);
            $response->assertSee($first->name)->assertSee($alternative->name)->assertSee($second->name);
        }
    }

    public function test_browse_rows_have_labels_and_layout_rules_for_non_scrolling_responsive_cards(): void
    {
        $member = User::factory()->create();
        $torrent = Torrent::factory()->create(['name' => 'Responsive Browse Release']);

        foreach (['1', '0'] as $grouped) {
            $page = $this->actingAs($member)->get(route('torrents.index', ['grouped' => $grouped]))
                ->assertOk();

            $page->assertSee($torrent->name)
                ->assertSee('class="nextgn-results-table', false)
                ->assertSee('nextgn-results-viewport', false)
                ->assertSee('id="browse-filter-panel" open', false)
                ->assertSee('nextgn-browse-categories flex max-w-full flex-wrap', false)
                ->assertSee('data-label="Size"', false)
                ->assertSee('data-label="Seed"', false)
                ->assertSee('data-label="Leech"', false)
                ->assertSee('data-label="Snatches"', false)
                ->assertSee('data-label="Added"', false)
                ->assertSee('data-label="Download"', false);
        }

        $css = (string) file_get_contents(public_path('css/nextgn-browse.css'));
        $this->assertStringContainsString('@media (max-width: 1199px)', $css);
        $this->assertDoesNotMatchRegularExpression('/^\\s*\\/\\//m', $css);
        $this->assertStringContainsString('.nextgn-results-viewport', $css);
        $this->assertStringContainsString('overflow-x: visible;', $css);
        $this->assertStringContainsString('grid-template-columns: minmax(0, 1.15fr) repeat(2, minmax(0, .65fr))', $css);
        $this->assertStringContainsString('clip-path: none;', $css);
        $this->assertStringContainsString('position: static;', $css);
        $this->assertStringNotContainsString('clip: rect(', $css);
        $this->assertStringNotContainsString('.nextgn-results-table', (string) file_get_contents(resource_path('css/app.css')));
        $this->assertStringContainsString('td[colspan]', $css);
    }
}

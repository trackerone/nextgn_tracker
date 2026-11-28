<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TorrentStatus;
use App\Models\Torrent;
use App\Models\TorrentMetadata;
use App\Models\User;
use App\Services\Rss\TorrentRssFilterMatcher;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class DksubsModerationApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_moderation_requires_explicit_release_subtitle_confirmation_then_persists_metadata_before_publish(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $torrent = Torrent::factory()->create([
            'status' => TorrentStatus::Pending->value,
            'is_approved' => false,
            'name' => '22.Jump.Street.2014.DKSUBS.720p.BluRay.x264-iRL',
        ]);
        TorrentMetadata::query()->create([
            'torrent_id' => $torrent->id, 'type' => 'movie',
            'resolution' => '720p', 'source' => 'BLURAY', 'year' => 2014,
        ]);

        $this->actingAs($staff)->get(route('staff.torrents.moderation.index'))
            ->assertOk()->assertSee('Release subtitle languages missing or conflicting with metadata')
            ->assertSee('name="confirm_release_subtitles"', false);

        $this->post(route('staff.torrents.approve', $torrent))
            ->assertRedirect(route('staff.torrents.moderation.index'))
            ->assertSessionHasErrors('subtitle_metadata');

        $torrent->refresh();
        self::assertSame(TorrentStatus::Pending, $torrent->status);
        self::assertNull($torrent->metadata?->subtitles);

        $this->post(route('staff.torrents.approve', $torrent), ['confirm_release_subtitles' => '1'])
            ->assertRedirect(route('staff.torrents.moderation.index'));

        $torrent->refresh();
        self::assertSame(TorrentStatus::Published, $torrent->status);
        self::assertSame('da', $torrent->metadata?->subtitles);
        $filters = app(\App\Services\Rss\RssFeedFilterNormalizer::class)->normalize([
            'q' => '22', 'subtitle_language' => 'Danish',
        ]);
        self::assertTrue(app(TorrentRssFilterMatcher::class)->matches($torrent, $filters));
    }

    public function test_api_approval_rejects_inconsistent_subtitle_metadata_even_with_confirmation(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $torrent = Torrent::factory()->create([
            'status' => TorrentStatus::Pending->value, 'is_approved' => false,
            'name' => '22.Explicit.DKSUBS.Release',
        ]);
        TorrentMetadata::query()->create(['torrent_id' => $torrent->id, 'subtitles' => 'English']);

        $this->actingAs($staff)->postJson(route('api.moderation.uploads.approve', $torrent))
            ->assertUnprocessable()
            ->assertJsonFragment(['message' => 'The release name advertises subtitle languages absent from the recorded metadata: da. Correct the metadata before approving.']);

        $this->postJson(route('api.moderation.uploads.approve', $torrent), ['confirm_release_subtitles' => true])
            ->assertUnprocessable();

        self::assertSame(TorrentStatus::Pending, $torrent->fresh()->status);

        $this->get(route('staff.torrents.moderation.index'))->assertOk()
            ->assertSee('Subtitle metadata conflicts with the advertised languages.');
    }

    public function test_swedish_and_norwegian_markers_require_all_declared_languages(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $torrent = Torrent::factory()->create([
            'status' => TorrentStatus::Pending->value,
            'is_approved' => false,
            'name' => '22.Example.SWESUBS.NORSUBS.720p',
        ]);
        TorrentMetadata::query()->create(['torrent_id' => $torrent->id, 'subtitles' => 'sv']);

        $this->actingAs($staff)->post(route('staff.torrents.approve', $torrent))
            ->assertSessionHasErrors('subtitle_metadata');
        self::assertSame(TorrentStatus::Pending, $torrent->fresh()->status);

        $this->post(route('staff.torrents.approve', $torrent), ['confirm_release_subtitles' => '1'])
            ->assertSessionHasErrors('subtitle_metadata');
        self::assertSame('sv', $torrent->fresh()->metadata?->subtitles);
    }

    public function test_two_missing_release_languages_can_be_verified_and_saved_before_publish(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $torrent = Torrent::factory()->create([
            'status' => TorrentStatus::Pending->value, 'is_approved' => false,
            'name' => '22.Example.DKSUBS.SWESUBS.1080p',
        ]);
        TorrentMetadata::query()->create(['torrent_id' => $torrent->id]);

        $this->actingAs($staff)->get(route('staff.torrents.moderation.index'))
            ->assertOk()->assertSee('I verified the advertised subtitles (da, sv).');

        $this->postJson(route('api.moderation.uploads.approve', $torrent))
            ->assertUnprocessable();
        self::assertSame(TorrentStatus::Pending, $torrent->fresh()->status);

        $this->postJson(route('api.moderation.uploads.approve', $torrent), ['confirm_release_subtitles' => true])
            ->assertOk();

        $torrent->refresh();
        self::assertSame('da, sv', $torrent->metadata?->subtitles);
        self::assertSame(TorrentStatus::Published, $torrent->status);
    }

    public function test_generic_multisubs_without_language_list_cannot_be_confirmed_as_a_specific_language(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $torrent = Torrent::factory()->create([
            'status' => TorrentStatus::Pending->value, 'is_approved' => false,
            'name' => '22.Example.MULTISUBS.1080p',
        ]);
        TorrentMetadata::query()->create(['torrent_id' => $torrent->id]);

        $this->actingAs($staff)->get(route('staff.torrents.moderation.index'))
            ->assertOk()->assertSee('Group subtitle label is ambiguous.');
        $this->postJson(route('api.moderation.uploads.approve', $torrent), ['confirm_release_subtitles' => true])
            ->assertUnprocessable();
        self::assertSame(TorrentStatus::Pending, $torrent->fresh()->status);
    }

    public function test_explicit_nfo_none_blocks_approval_even_when_confirmed(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $torrent = Torrent::factory()->create([
            'status' => TorrentStatus::Pending->value, 'is_approved' => false,
            'name' => '22.Example.SWESUBS.720p',
        ]);
        TorrentMetadata::query()->create(['torrent_id' => $torrent->id, 'subtitles' => 'none']);

        $this->actingAs($staff)->postJson(route('api.moderation.uploads.approve', $torrent), [
            'confirm_release_subtitles' => true,
        ])->assertUnprocessable();

        self::assertSame(TorrentStatus::Pending, $torrent->fresh()->status);
        self::assertSame('none', $torrent->fresh()->metadata?->subtitles);
    }

    public function test_ambiguous_group_with_n_a_nfo_is_not_approved(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $torrent = Torrent::factory()->create([
            'status' => TorrentStatus::Pending->value,
            'is_approved' => false,
            'name' => '22.Example.NORDICSUBS.720p',
        ]);
        TorrentMetadata::query()->create(['torrent_id' => $torrent->id, 'subtitles' => 'n/a']);

        $this->actingAs($staff)->postJson(route('api.moderation.uploads.approve', $torrent), [
            'confirm_release_subtitles' => true,
        ])->assertUnprocessable();

        self::assertSame(TorrentStatus::Pending, $torrent->fresh()->status);
    }

    public function test_dksubs_with_explicit_danish_subtitles_can_be_approved_without_confirmation(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $torrent = Torrent::factory()->create([
            'status' => TorrentStatus::Pending->value,
            'is_approved' => false,
            'name' => '22.Jump.Street.DKSUBS.Release',
        ]);
        TorrentMetadata::query()->create(['torrent_id' => $torrent->id, 'subtitles' => 'da,se,no']);

        $this->actingAs($staff)->postJson(route('api.moderation.uploads.approve', $torrent))->assertOk();
        self::assertSame(TorrentStatus::Published, $torrent->fresh()->status);
        self::assertSame('da,se,no', $torrent->fresh()->metadata?->subtitles);
    }
}

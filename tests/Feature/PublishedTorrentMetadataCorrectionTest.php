<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Resources\Support\TorrentMetadataView;
use App\Models\AuditLog;
use App\Models\Torrent;
use App\Models\TorrentMetadata;
use App\Models\User;
use App\Services\Rss\RssFeedFilterNormalizer;
use App\Services\Rss\TorrentRssFilterMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PublishedTorrentMetadataCorrectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_corrects_published_subtitles_without_republishing_and_feed_matches(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $torrent = Torrent::factory()->create([
            'name' => '22.Jump.Street.2014.DKSUBS.720p.BluRay.x264-iRL',
        ]);
        TorrentMetadata::query()->create([
            'torrent_id' => $torrent->id,
            'title' => '22 Jump Street',
            'nfo' => 'Original NFO',
            'raw_payload' => ['original' => 'unchanged'],
        ]);
        $original = $torrent->only([
            'id', 'slug', 'info_hash', 'storage_path', 'user_id', 'published_at',
            'status', 'completed',
        ]);
        $originalUploadedAt = $torrent->uploaded_at?->toISOString();
        $matcher = app(TorrentRssFilterMatcher::class);
        $filters = app(RssFeedFilterNormalizer::class)->normalize([
            'q' => '22', 'subtitle_language' => 'Danish',
        ]);
        self::assertFalse($matcher->matches($torrent, $filters));

        $this->actingAs($staff)->get(route('torrents.show', $torrent))
            ->assertOk()->assertSee('Edit metadata');
        $this->get(route('staff.torrents.metadata.edit', $torrent))
            ->assertOk()->assertSee('Correct release metadata')
            ->assertDontSee('Original NFO'); // NFO is intentionally read-only here

        $response = $this->patch(route('staff.torrents.metadata.update', $torrent), [
            'subtitles' => 'Danish, Swedish, Norwegian',
            'metadata_revision' => $this->revision($torrent),
            'reason' => 'Verified actual subtitle languages against the release files',
        ]);
        $response->assertRedirect(route('torrents.show', $torrent));

        $reloaded = $torrent->fresh('metadata');
        self::assertSame('da, sv, no', TorrentMetadataView::forTorrent($reloaded)['subtitles']);
        self::assertSame('Original NFO', $reloaded->metadata?->nfo);
        self::assertSame(['original' => 'unchanged'], $reloaded->metadata?->raw_payload);
        self::assertSame($original, $reloaded->only(array_keys($original)));
        self::assertSame($originalUploadedAt, $reloaded->uploaded_at?->toISOString());
        self::assertTrue($matcher->matches($reloaded, $filters));

        $audit = AuditLog::query()->where('action', 'torrent.metadata.corrected')->firstOrFail();
        self::assertSame($staff->id, $audit->user_id);
        self::assertSame('da, sv, no', $audit->metadata['changes']['subtitles']['after']);
        self::assertNull($audit->metadata['changes']['subtitles']['before']);
        self::assertSame('Verified actual subtitle languages against the release files', $audit->metadata['reason']);

        $this->get(route('torrents.index', [
            'q' => '22', 'subtitle_language' => 'da', 'grouped' => '0',
        ]))->assertOk()->assertSee($torrent->name);
    }

    public function test_staff_can_correct_release_metadata_on_a_legacy_only_torrent_without_hiding_old_nfo(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $torrent = Torrent::factory()->create([
            'name' => 'Legacy.2024.DKSUBS.1080p',
            'type' => 'movie',
            'source' => 'BluRay',
            'resolution' => '1080p',
            'nfo_text' => 'Legacy preserved NFO',
        ]);

        $this->actingAs($staff)->patch(route('staff.torrents.metadata.update', $torrent), [
            'subtitles' => 'da',
            'metadata_revision' => $this->revision($torrent),
            'reason' => 'Verified Danish subtitle track on original release',
        ])->assertRedirect(route('torrents.show', $torrent));

        $effective = TorrentMetadataView::forTorrent($torrent->fresh('metadata'));
        self::assertSame('da', $effective['subtitles']);
        self::assertSame('movie', $effective['type']);
        self::assertSame('BluRay', $effective['source']);
        self::assertSame('1080p', $effective['resolution']);
        self::assertSame('Legacy preserved NFO', $effective['nfo']);
    }

    public function test_legacy_values_must_fit_canonical_columns_or_be_corrected_explicitly(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $torrent = Torrent::factory()->create([
            'name' => 'Legacy.Subtitle.Release.720p',
            'imdb_id' => 'tt12345678901234567890',
        ]);

        $this->actingAs($staff)->patch(route('staff.torrents.metadata.update', $torrent), [
            'subtitles' => 'da',
            'metadata_revision' => $this->revision($torrent),
            'reason' => 'Correct subtitle metadata on a legacy release',
        ])->assertSessionHasErrors('imdb_id');

        self::assertNull($torrent->fresh('metadata')->metadata);
        self::assertSame(0, AuditLog::query()->where('action', 'torrent.metadata.corrected')->count());

        $this->patch(route('staff.torrents.metadata.update', $torrent), [
            'subtitles' => 'da',
            'imdb_id' => 'tt12345678',
            'metadata_revision' => $this->revision($torrent),
            'reason' => 'Fix invalid legacy IMDb ID and Danish subtitle metadata',
        ])->assertRedirect(route('torrents.show', $torrent));

        self::assertSame('tt12345678', TorrentMetadataView::forTorrent($torrent->fresh('metadata'))['imdb_id']);
        self::assertSame('da', TorrentMetadataView::forTorrent($torrent->fresh('metadata'))['subtitles']);
    }

    public function test_stale_form_cannot_overwrite_another_moderators_newer_metadata_correction(): void
    {
        $first = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $second = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $torrent = Torrent::factory()->create(['name' => '22.Example.DKSUBS.720p']);
        TorrentMetadata::query()->create(['torrent_id' => $torrent->id, 'year' => 2014]);

        $staleRevision = $this->revision($torrent);

        $this->actingAs($first)->patch(route('staff.torrents.metadata.update', $torrent), [
            'subtitles' => 'Danish',
            'metadata_revision' => $staleRevision,
            'reason' => 'Verified Danish subtitle track for this release',
        ])->assertRedirect(route('torrents.show', $torrent));

        $this->actingAs($second)->patch(route('staff.torrents.metadata.update', $torrent), [
            'year' => 2015,
            'subtitles' => '',
            'metadata_revision' => $staleRevision,
            'reason' => 'Correct the release year based on source information',
        ])->assertSessionHasErrors('metadata_revision');

        $effective = TorrentMetadataView::forTorrent($torrent->fresh('metadata'));
        self::assertSame('da', $effective['subtitles']);
        self::assertSame(2014, $effective['year']);
        self::assertSame(1, AuditLog::query()->where('action', 'torrent.metadata.corrected')->count());
    }

    public function test_rejects_too_long_normalized_subtitle_list_without_writing(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $torrent = Torrent::factory()->create();

        $this->actingAs($staff)->patch(route('staff.torrents.metadata.update', $torrent), [
            'subtitles' => implode(',', array_map(
                static fn (int $i): string => chr(97 + intdiv($i, 26)).chr(97 + $i % 26),
                range(0, 79),
            )),
            'metadata_revision' => $this->revision($torrent),
            'reason' => 'Testing normalized length limits before saving',
        ])->assertSessionHasErrors('subtitles');

        self::assertNull(TorrentMetadataView::forTorrent($torrent->fresh())['subtitles']);
        self::assertSame(0, AuditLog::query()->where('action', 'torrent.metadata.corrected')->count());
    }

    public function test_regular_user_and_uploader_cannot_edit_published_metadata_even_when_they_uploaded_it(): void
    {
        $torrent = Torrent::factory()->create();
        $uploader = $torrent->uploader ?? User::query()->findOrFail($torrent->user_id);

        $this->actingAs($uploader)->get(route('torrents.show', $torrent))
            ->assertOk()->assertDontSee('Edit metadata');
        $this->get(route('staff.torrents.metadata.edit', $torrent))->assertForbidden();
        $this->patch(route('staff.torrents.metadata.update', $torrent), [
            'subtitles' => 'da',
            'reason' => 'Attempt to alter published subtitle metadata',
        ])->assertForbidden();
        self::assertNull(TorrentMetadataView::forTorrent($torrent->fresh())['subtitles']);
        self::assertDatabaseCount('audit_logs', 0);
    }

    public function test_does_not_correct_unpublished_torrents_or_allow_unvalidated_input(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_SYSOP]);
        $pending = Torrent::factory()->create([
            'status' => Torrent::STATUS_PENDING,
            'is_approved' => false,
        ]);
        $this->actingAs($staff)
            ->get(route('staff.torrents.metadata.edit', $pending))->assertNotFound();
        $this->patch(route('staff.torrents.metadata.update', $pending), [
            'subtitles' => 'da',
            'metadata_revision' => $this->revision($pending),
            'reason' => 'Reject editing while pending',
        ])->assertNotFound();

        $published = Torrent::factory()->create();
        $this->patch(route('staff.torrents.metadata.update', $published), [
            'subtitles' => 'da',
            'metadata_revision' => $this->revision($published),
        ])->assertSessionHasErrors('reason');

        $this->patch(route('staff.torrents.metadata.update', $published), [
            'subtitles' => str_repeat('a', 256),
            'metadata_revision' => $this->revision($published),
            'reason' => 'A reason for this correction',
        ])->assertSessionHasErrors('subtitles');

        $this->patch(route('staff.torrents.metadata.update', $published), [
            'info_hash' => 'FALSETORRENT',
            'metadata_revision' => $this->revision($published),
            'status' => 'pending',
            'reason' => 'Attempt to alter immutable identity fields',
        ])->assertRedirect(route('torrents.show', $published));
        self::assertSame(Torrent::STATUS_PUBLISHED, $published->fresh()->status->value);
        self::assertDatabaseCount('audit_logs', 0);
    }

    private function revision(Torrent $torrent): string
    {
        return hash('sha256', serialize(TorrentMetadataView::forTorrent($torrent->fresh('metadata'))));
    }
}

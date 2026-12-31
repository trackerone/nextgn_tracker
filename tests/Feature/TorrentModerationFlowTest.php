<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Torrent;
use App\Models\TorrentMetadata;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TorrentModerationFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Ensure roles are seeded so we use the same slugs/levels as the app.
        $this->seed(RoleSeeder::class);
    }

    /**
     * Helper: create a staff user that passes both EnsureUserIsStaff
     * and any "moderation" policy/gates (moderator/admin/sysop).
     */
    private function createStaffUser(): User
    {
        return User::factory()->create(['role' => User::ROLE_MODERATOR]);
    }

    /**
     * Helper: create a non-staff user (typisk "user"-rollen).
     */
    private function createNonStaffUser(): User
    {
        return User::factory()->create(['role' => User::ROLE_USER]);
    }

    public function test_non_staff_cannot_access_moderation(): void
    {
        $user = $this->createNonStaffUser();

        $this->actingAs($user)
            ->get(route('staff.torrents.moderation.index'))
            ->assertForbidden();
    }

    public function test_staff_can_approve_pending_torrent(): void
    {
        $staff = $this->createStaffUser();

        $torrent = Torrent::factory()->create([
            'status' => Torrent::STATUS_PENDING,
            'type' => 'movie',
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $torrent->id,
            'type' => 'tv',
        ]);

        $this->actingAs($staff)
            ->get(route('staff.torrents.moderation.index'))
            ->assertOk()
            ->assertSee($torrent->name)
            ->assertSeeText('Approve and publish')
            ->assertSeeText('Reject with reason')
            ->assertSeeText('Soft-delete upload')
            ->assertSee('Tv')
            ->assertSee('Needs metadata review')
            ->assertSee('Missing season/episode');

        $this->actingAs($staff)
            ->post(route('staff.torrents.approve', $torrent))
            ->assertRedirect(route('staff.torrents.moderation.index'));

        $this->assertTrue($torrent->fresh()->isApproved());

        $member = $this->createNonStaffUser();

        $this->actingAs($member)
            ->get(route('torrents.index'))
            ->assertOk()
            ->assertSee($torrent->name);
    }

    public function test_staff_can_reject_and_soft_delete(): void
    {
        $staff = $this->createStaffUser();

        $pending = Torrent::factory()->create([
            'status' => Torrent::STATUS_PENDING,
        ]);

        $other = Torrent::factory()->create([
            'status' => Torrent::STATUS_PENDING,
        ]);

        $this->actingAs($staff)
            ->post(route('staff.torrents.reject', $pending), ['reason' => 'Needs work'])
            ->assertRedirect(route('staff.torrents.moderation.index'));

        $pending->refresh();

        $this->assertTrue($pending->isRejected());
        $this->assertSame('Needs work', $pending->moderated_reason);

        $this->actingAs($staff)
            ->post(route('staff.torrents.soft_delete', $other))
            ->assertRedirect(route('staff.torrents.moderation.index'));

        $this->assertTrue($other->fresh()->isSoftDeleted());

        $member = $this->createNonStaffUser();

        $this->actingAs($member)
            ->get(route('torrents.index'))
            ->assertOk()
            ->assertDontSee($other->name);
    }

    public function test_moderation_info_shows_on_detail_for_staff(): void
    {
        $staff = $this->createStaffUser();

        $torrent = Torrent::factory()->create([
            'status' => Torrent::STATUS_REJECTED,
            'moderated_reason' => 'Invalid proof',
        ]);

        $this->actingAs($staff)
            ->get(route('torrents.show', $torrent))
            ->assertOk()
            ->assertSee('Invalid proof');
    }

    public function test_moderation_listing_marks_complete_metadata_as_ok(): void
    {
        $staff = $this->createStaffUser();

        $torrent = Torrent::factory()->create([
            'status' => Torrent::STATUS_PENDING,
            'name' => 'Complete Metadata Movie',
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $torrent->id,
            'title' => 'Complete Metadata Movie',
            'type' => 'movie',
            'resolution' => '1080p',
            'source' => 'WEB-DL',
            'year' => 2026,
        ]);

        $this->actingAs($staff)
            ->get(route('staff.torrents.moderation.index'))
            ->assertOk()
            ->assertSee($torrent->name)
            ->assertSee('Metadata OK')
            ->assertDontSee('Needs metadata review');
    }

    public function test_moderation_listing_hides_enrichment_conflict_warning_when_no_conflicts_exist(): void
    {
        $staff = $this->createStaffUser();

        $torrent = Torrent::factory()->create([
            'status' => Torrent::STATUS_PENDING,
            'name' => 'No Conflict Upload',
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $torrent->id,
            'title' => 'No Conflict Upload',
            'type' => 'movie',
            'raw_payload' => [
                'metadata_enrichment_applied_fields' => ['imdb_id'],
                'metadata_enrichment_conflicts' => [],
            ],
        ]);

        $this->actingAs($staff)
            ->get(route('staff.torrents.moderation.index'))
            ->assertOk()
            ->assertSee($torrent->name)
            ->assertDontSee('External metadata conflict')
            ->assertSee('External enrichment applied: imdb_id');
    }

    public function test_moderation_listing_shows_enrichment_conflict_warning_when_conflicts_exist(): void
    {
        $staff = $this->createStaffUser();

        $torrent = Torrent::factory()->create([
            'status' => Torrent::STATUS_PENDING,
            'name' => 'Conflict Upload',
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $torrent->id,
            'title' => 'Conflict Upload',
            'type' => 'movie',
            'raw_payload' => [
                'metadata_enrichment_applied_fields' => ['tmdb_id'],
                'metadata_enrichment_conflicts' => ['title', 'year'],
            ],
        ]);

        $this->actingAs($staff)
            ->get(route('staff.torrents.moderation.index'))
            ->assertOk()
            ->assertSee($torrent->name)
            ->assertSee('External metadata conflict')
            ->assertSee('title, year');
    }
}

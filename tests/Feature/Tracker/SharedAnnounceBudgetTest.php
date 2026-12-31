<?php

declare(strict_types=1);

namespace Tests\Feature\Tracker;

use App\Models\Torrent;
use App\Models\User;
use App\Models\UserStat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class SharedAnnounceBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_fifth_peer_is_refused_until_a_slot_is_released(): void
    {
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create();
        foreach (range(1, 4) as $id) {
            $this->sendPeer($user, $torrent, $id)->assertDontSee('failure reason', false);
        }
        $this->sendPeer($user, $torrent, 5)->assertSee('failure reason', false);
        $this->assertSame(4, $torrent->peers()->count());
        $this->sendPeer(User::factory()->create(), $torrent, 5)->assertDontSee('failure reason', false);
        $this->sendPeer($user, $torrent, 1, 'stopped')->assertDontSee('failure reason', false);
        $this->sendPeer($user, $torrent, 5)->assertDontSee('failure reason', false);
        $this->assertSame(5, $torrent->peers()->count());
    }

    public function test_two_peers_share_the_same_transfer_budget(): void
    {
        $this->travelTo(now()->startOfSecond());
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create(['size_bytes' => 2_000_000_000, 'is_freeleech' => false]);
        foreach ([1, 2] as $id) {
            $this->sendPeer($user, $torrent, $id)->assertDontSee('failure reason', false);
        }
        $this->travel(2)->seconds();
        foreach ([1, 2] as $id) {
            $this->sendPeer($user, $torrent, $id, 'stopped', 400 * 1024 * 1024)->assertDontSee('failure reason', false);
        }
        $stats = UserStat::query()->where('user_id', $user->id)->sole();
        foreach ([$stats->uploaded_bytes, $stats->downloaded_bytes] as $bytes) {
            $this->assertGreaterThanOrEqual(400 * 1024 * 1024, $bytes);
            $this->assertLessThanOrEqual(512 * 1024 * 1024, $bytes);
        }
    }

    private function sendPeer(User $user, Torrent $torrent, int $id, string $event = 'started', int $bytes = 0): TestResponse
    {
        return $this->get('/announce/'.$user->ensurePasskey().'?'.http_build_query([
            'info_hash' => $torrent->info_hash, 'peer_id' => bin2hex(sprintf('-qB5320-%012d', $id)),
            'event' => $event, 'port' => 6881, 'uploaded' => $bytes,
            'downloaded' => $bytes, 'left' => 1_000_000_000 - $bytes,
        ]))->assertOk();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Tracker;

use App\Models\Peer;
use App\Models\Torrent;
use App\Models\User;
use App\Services\BencodeService;
use App\Services\Tracker\GhostPeerPruner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AnnounceScaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_swarms_return_exact_counts_and_compact_endpoints(): void
    {
        $large = Torrent::factory()->approved()->create();
        $small = Torrent::factory()->approved()->create();
        $owner = User::factory()->create();
        $client = User::factory()->create();
        $scale = getenv('NEXTGN_SCALE_TEST') === '1' || getenv('GITHUB_HEAD_REF') === 'benchmark/announce-incremental';
        $mysql = DB::connection()->getDriverName() === 'mysql';
        $targets = $scale && $mysql ? [1000, 10000, 100000, 1000000] : [1000];
        $digits = '(SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        $offset = 0;
        foreach ($targets as $target) {
            while ($offset < $target) {
                $size = min(10000, $target - $offset);
                $series = "SELECT $offset + a.d + b.d*10 + c.d*100 + d.d*1000 AS n FROM $digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d ORDER BY n LIMIT $size";
                $identity = $mysql ? 'LPAD(n, 20, 0)' : "printf('%020d', n)";
                $ip = $mysql ? 'INET_NTOA(167772161 + n)' : "'10.0.0.1'";
                DB::insert("INSERT INTO peers (torrent_id, user_id, peer_id, ip, port, is_seeder, last_announce_at)
                    SELECT CASE WHEN n % 100 = 0 THEN ? ELSE ? END, ?, $identity, $ip, 1024 + n % 60000,
                    CASE WHEN n % 3 = 0 THEN 1 ELSE 0 END, ? FROM ($series) samples",
                    [$small->id, $large->id, $owner->id, now()]);
                $offset += $size;
            }

            $this->assertSame($target, DB::table('peers')->where('last_announce_at', '>', now()->subMinutes(45))->count());
            // Bulk SQL fixtures bypass the tracker lifecycle. Start each size cold.
            DB::table('torrents')->whereIn('id', [$small->id, $large->id])->update(['swarm_cutoff' => null]);
            foreach ([$small, $large] as $torrent) {
                $expected = intdiv($target, 100) * ($torrent->is($small) ? 1 : 99);
                $url = '/announce/'.$client->ensurePasskey().'?'.http_build_query([
                    'info_hash' => $torrent->info_hash, 'peer_id' => bin2hex(str_repeat('z', 20)),
                    'uploaded' => 0, 'downloaded' => 0, 'left' => 100, 'port' => 6881, 'numwant' => 50,
                ]);
                $times = [];
                for ($i = 0; $i <= ($scale && $mysql ? 10 : 1); $i++) {
                    if ($scale && $mysql) {
                        DB::flushQueryLog();
                        DB::enableQueryLog();
                    }
                    $start = hrtime(true);
                    $response = $this->get($url.'&event=started')->assertOk();
                    $elapsed = (hrtime(true) - $start) / 1000000;
                    if ($scale && $mysql) {
                        DB::disableQueryLog();
                        foreach (DB::getQueryLog() as $entry) {
                            if ($entry['time'] >= 20 && str_contains($entry['query'], 'peers')) {
                                fprintf(STDERR, "SWARM_SQL sample=%d ms=%.2f template=%s\n", $i, $entry['time'], $entry['query']);
                            }
                        }
                    }
                    $payload = app(BencodeService::class)->decode((string) $response->getContent());
                    $this->assertSame($expected + 1, $payload['complete'] + $payload['incomplete']);
                    $this->assertSame(min(50, $expected) * 6, strlen($payload['peers']));
                    if ($i === 0 && $scale && $mysql) {
                        fprintf(STDERR, "NEXTGN_COLD total=%d swarm=%d ms=%.2f\n", $target, $expected, $elapsed);
                    }
                    if ($i > 0) {
                        $times[] = $elapsed;
                    }
                }
                sort($times);
                if ($scale && $mysql) {
                    fprintf(STDERR, "NEXTGN_SCALE total=%d swarm=%d samples=10 median_ms=%.2f max_ms=%.2f\n", $target, $expected, ($times[4] + $times[5]) / 2, max($times));
                }
                $this->get($url.'&event=stopped')->assertOk();
                $this->assertDatabaseMissing('peers', ['user_id' => $client->id]);
            }
        }

        if ($offset === 1000) {
            DB::table('peers')->update(['last_announce_at' => now()->subHours(2)]);
            Peer::factory()->for($large)->create(['last_announce_at' => now()->subHours(2)]);
            $result = app(GhostPeerPruner::class)->prune(now()->subHour());
            $this->assertSame(['matched' => 1001, 'deleted' => 1001, 'affected_torrents' => 2], $result);
            $this->assertDatabaseCount('peers', 0);
        }
    }
}

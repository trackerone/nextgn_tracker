<?php

declare(strict_types=1);

use App\Models\Torrent;
use App\Models\User;
use App\Models\UserStat;
use App\Services\BencodeService;
use App\Services\Settings\TrackerRuntimeSettings;
use App\Tracker\Announce\AnnouncePipeline;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $error): never {
    fprintf(STDERR, "Benchmark failed: %s (%s) at %s:%d\n", $error::class, $error->getCode(), basename($error->getFile()), $error->getLine());
    exit(1);
});

function verifyBenchmark(bool $ok, string $message): void
{
    if (! $ok) {
        fwrite(STDERR, $message.PHP_EOL);
        exit(1);
    }
}

verifyBenchmark(
    getenv('NEXTGN_BENCHMARK') === '1' && $app->environment('testing')
    && config('database.default') === 'mysql' && config('database.connections.mysql.host') === '127.0.0.1'
    && DB::connection()->getDatabaseName() === 'nextgn_benchmark'
    && ! DB::table('users')->exists() && ! DB::table('torrents')->exists(),
    'Requires a fresh disposable local benchmark database.'
);

$settings = app(TrackerRuntimeSettings::class);
$interval = $settings->announceInterval();
verifyBenchmark($interval >= max(1, (int) config('tracker.announce_min_interval_seconds'))
    && $interval < $settings->ghostTimeout() * 60, 'Interval must keep peers active and eligible');
$clock = now()->startOfSecond();
Carbon::setTestNow($clock->copy());

// Use the factory defaults once and write the synthetic rows in bounded batches.
$first = 1000001;
$user = User::factory()->make()->getAttributes();
$torrent = Torrent::factory()->approved()->make(['user_id' => $first])->getAttributes();
for ($start = 0; $start < 100000; $start += 500) {
    $users = [];
    $torrents = [];
    for ($i = $start; $i < $start + 500; $i++) {
        $id = $first + $i;
        if ($i < 25000) {
            $users[] = [
                'id' => $id, 'name' => "user-$id", 'email' => "$id@example.test",
                'passkey' => sprintf('%032x', $id),
            ] + $user;
        }
        $torrents[] = [
            'id' => $id, 'name' => "release-$id", 'slug' => "release-$id",
            'info_hash' => sprintf('%040X', $id), 'storage_path' => "$id.torrent",
            'size_bytes' => 1000000000, 'is_freeleech' => false,
        ] + $torrent;
    }
    if ($users !== []) {
        DB::table('users')->insert($users);
    }
    DB::table('torrents')->insert($torrents);
}

// One peer per torrent, then 450k on 100 popular releases and 450k on the long tail.
$digits = '(SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
for ($offset = 0; $offset < 1000000; $offset += 10000) {
    DB::insert("INSERT INTO peers (torrent_id,user_id,peer_id,ip,port,is_seeder,`left`,last_announce_at)
        SELECT ? + CASE WHEN n < 100000 THEN n WHEN n < 550000 THEN n % 100 ELSE 100 + (n - 550000) % 99900 END,
        ? + n % 25000, CONCAT('-qB5320-', LPAD(n,12,0)), INET_NTOA(167772161 + n), 6881, n % 3 = 0, IF(n % 3 = 0,0,500000), ?
        FROM (SELECT $offset + a.d + b.d*10 + c.d*100 + d.d*1000 AS n
        FROM $digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d) samples",
        [$first, $first, now()]);
}
verifyBenchmark(DB::table('peers')->count() === 1000000, 'Fixture count mismatch');
echo "FIXTURE users=25000 torrents=100000 peers=1000000\n";

function announceWave(int $workers, int $rounds, int $offset, int $run, bool $collision = false): array
{
    $dir = sys_get_temp_dir().'/nextgn-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    DB::disconnect();
    $children = [];
    for ($i = 0; $i < $workers; $i++) {
        $pid = pcntl_fork();
        verifyBenchmark($pid !== -1, 'Fork failed');
        if ($pid > 0) {
            $children[] = $pid;

            continue;
        }

        try {
            DB::reconnect();
            $session = DB::selectOne('SELECT CONNECTION_ID() AS session_id')->session_id;
            $pipeline = app(AnnouncePipeline::class);
            $codec = app(BencodeService::class);
            $times = [];
            $deadline = microtime(true) + 60;
            file_put_contents("$dir/ready-$i", (string) $session);
            while (! is_file("$dir/go")) {
                verifyBenchmark(microtime(true) < $deadline, 'Start barrier timed out');
                usleep(1000);
            }
            for ($round = 0; $round < $rounds; $round++) {
                $n = $offset + $i + $round * $workers;
                $uid = 1000001 + ($collision ? 24999 : $n % 25000);
                $tid = 1000001 + ($collision ? 99999 : ($n < 550000 ? $n % 100 : 100 + ($n - 550000) % 99900));
                $peer = $collision ? '-qB5320-zzzzzzzzzzzz' : sprintf('-qB5320-%012d', $n);
                $request = Request::create('/announce', 'GET', [
                    'info_hash' => sprintf('%040X', $tid), 'peer_id' => bin2hex($peer), 'port' => 6881,
                    'uploaded' => $collision ? $round * 1024 : ($run + 1) * 1024,
                    'downloaded' => 0, 'left' => $collision || $n % 3 !== 0 ? 500000 : 0,
                    'numwant' => 50,
                    ...($collision ? ['event' => 'started'] : []),
                ]);
                $start = hrtime(true);
                $result = $pipeline->handle($request, sprintf('%032x', $uid));
                $payload = $codec->decode($codec->encode($result->payload));
                $end = hrtime(true);
                verifyBenchmark(! $result->isFailure && is_string($payload['peers']) && strlen($payload['peers']) % 6 === 0, 'Bad response');
                $times[] = [$start, $end];
            }
            file_put_contents("$dir/result-$i", json_encode($times, JSON_THROW_ON_ERROR));
            exit(0);
        } catch (Throwable $e) {
            fprintf(STDERR, "Worker %d failed: %s (%s) at %s:%d\n", $i, $e::class, $e->getCode(), basename($e->getFile()), $e->getLine());
            exit(1);
        }
    }

    $deadline = microtime(true) + 65;
    while (count(glob("$dir/ready-*")) < $workers && microtime(true) < $deadline) {
        usleep(10000);
    }
    $sessions = array_unique(array_map('file_get_contents', glob("$dir/ready-*")));
    touch("$dir/go");
    $failed = 0;
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        if (! pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
            $failed++;
        }
    }
    verifyBenchmark($failed === 0 && count($sessions) === $workers, "Failed workers: $failed");
    $samples = [];
    $events = [];
    foreach (glob("$dir/result-*") as $file) {
        foreach (json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) as [$start, $end]) {
            $samples[] = ($end - $start) / 1000000;
            $events[] = [$start, 1];
            $events[] = [$end, -1];
        }
    }
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
    $count = count($samples);
    verifyBenchmark($count === $workers * $rounds, 'Missing samples');
    sort($samples);
    sort($events);
    $active = $peak = 0;
    foreach ($events as [$time, $delta]) {
        $active += $delta;
        $peak = max($peak, $active);
    }
    $seconds = (end($events)[0] - $events[0][0]) / 1000000000;
    verifyBenchmark($peak > 1, 'No actual overlap');
    $metrics = [
        'rps' => $count / $seconds,
        'p50_ms' => $samples[(int) ceil($count * 0.5) - 1],
        'p95_ms' => $samples[(int) ceil($count * 0.95) - 1],
        'p99_ms' => $samples[(int) ceil($count * 0.99) - 1],
    ];
    printf("WAVE offset=%d sessions=%d peak=%d calls=%d rps=%.2f p50_ms=%.2f p95_ms=%.2f p99_ms=%.2f\n",
        $offset, $workers, $peak, $count, ...array_values($metrics));

    return $metrics;
}

echo "COLLISION excluded from timing summaries\n";
announceWave(10, 2, 0, 0, true);
verifyBenchmark(DB::table('peers')->where('peer_id', '-qB5320-zzzzzzzzzzzz')->count() === 1, 'Duplicate identity');
verifyBenchmark((int) UserStat::query()->where('user_id', $first + 24999)->value('uploaded_bytes') === 1024, 'Duplicate credit');
$calls = 0;
$results = [];
$runs = 5;
for ($run = 0; $run <= $runs; $run++) {
    // Keep background peers alive between simulated ticks. The previous tick was checked before this refresh.
    if ($run > 0) {
        DB::table('peers')->where('last_announce_at', '<', $clock)->update(['last_announce_at' => $clock]);
    }
    $clock->addSeconds($interval);
    Carbon::setTestNow($clock->copy());
    printf("%s run=%d simulated_interval_s=%d\n", $run === 0 ? 'WARMUP' : 'MEASURE', $run, $interval);
    $before = $calls;
    foreach ([10, 50, 100, 250] as $index => $workers) {
        foreach (['popular' => 100000, 'distributed' => 550000] as $case => $base) {
            $metrics = announceWave($workers, 5, $base + $index * 5000, $run);
            $calls += $workers * 5;
            if ($run > 0) {
                $results["case=$case sessions=$workers"][] = $metrics;
            }
        }
    }
    verifyBenchmark(DB::table('peers')->where('last_announce_at', $clock)->count() === $calls - $before, 'Missing peer updates');
    verifyBenchmark((int) UserStat::query()->sum('uploaded_bytes') === ($calls + 1) * 1024, 'Upload credit mismatch');
}
verifyBenchmark(DB::table('peers')->count() === 1000001, 'Unexpected peer count');
verifyBenchmark((int) UserStat::query()->sum('downloaded_bytes') === 0, 'Download credit mismatch');
$wrong = DB::selectOne('SELECT COUNT(*) AS mismatches FROM torrents t
    LEFT JOIN (SELECT torrent_id, SUM(is_seeder) AS seeds, COUNT(*) - SUM(is_seeder) AS leeches
    FROM peers GROUP BY torrent_id) p ON p.torrent_id = t.id
    WHERE t.swarm_cutoff IS NOT NULL AND (t.seeders <> p.seeds OR t.leechers <> p.leeches)');
verifyBenchmark((int) $wrong->mismatches === 0, 'Swarm count mismatch');
foreach ($results as $scenario => $waves) {
    verifyBenchmark(count($waves) === $runs, 'Incomplete repetitions');
    foreach (array_keys($waves[0]) as $metric) {
        $values = array_column($waves, $metric);
        sort($values);
        $median = $values[intdiv($runs, 2)];
        $range = max($values) - min($values);
        printf("SUMMARY %s metric=%s runs=%d min=%.2f median=%.2f max=%.2f range=%.2f range_over_median_pct=%.2f\n",
            $scenario, $metric, $runs, min($values), $median, max($values), $range, 100 * $range / $median);
    }
}
echo "VERIFIED identities, credits and refreshed swarm counts\n";

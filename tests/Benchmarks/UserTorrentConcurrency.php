<?php

declare(strict_types=1);

use App\Models\HnrObligation;
use App\Models\Peer;
use App\Models\Torrent;
use App\Models\TorrentUserStat;
use App\Models\User;
use App\Models\UserStat;
use App\Models\UserTorrent;
use App\Services\Settings\SiteSettingsRepository;
use App\Services\Tracker\DownloadEligibilityPolicy;
use App\Services\Tracker\RatioRulesConfig;
use App\Tracker\Announce\AnnouncePipeline;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function checkConcurrency(bool $ok, string $message): void
{
    if (! $ok) {
        fwrite(STDERR, $message.PHP_EOL);
        exit(1);
    }
}

checkConcurrency(getenv('NEXTGN_BENCHMARK') === '1' && $app->environment('testing')
    && config('database.default') === 'mysql' && config('database.connections.mysql.host') === '127.0.0.1'
    && DB::connection()->getDatabaseName() === 'nextgn_benchmark'
    && ! DB::table('users')->exists() && ! DB::table('torrents')->exists(), 'Requires a fresh disposable local benchmark database.');

$settings = app(SiteSettingsRepository::class);
$settings->set('hnr.enabled', true, 'bool');
$settings->set(RatioRulesConfig::ENFORCEMENT_ENABLED, true, 'bool');
$settings->set(RatioRulesConfig::MINIMUM_DOWNLOAD_RATIO, 0.5, 'float');
$settings->set(RatioRulesConfig::FREELEECH_BYPASS_ENABLED, true, 'bool');
$settings->set(RatioRulesConfig::NO_HISTORY_GRACE_ENABLED, true, 'bool');

function raceAnnouncements(User $user, Torrent $torrent, string $event): void
{
    $dir = sys_get_temp_dir().'/nextgn-race-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    DB::disconnect();
    $children = [];
    for ($i = 0; $i < 8; $i++) {
        $pid = pcntl_fork();
        checkConcurrency($pid !== -1, 'Fork failed');
        if ($pid > 0) {
            $children[] = $pid;

            continue;
        }

        try {
            DB::reconnect();
            file_put_contents("$dir/ready-$i", (string) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
            $deadline = microtime(true) + 30;
            while (! is_file("$dir/go")) {
                checkConcurrency(microtime(true) < $deadline, 'Start barrier timed out');
                usleep(1000);
            }
            $completed = $event === 'completed';
            $request = Request::create('/announce', 'GET', [
                'info_hash' => $torrent->info_hash, 'peer_id' => bin2hex('-qB5320-123456789012'),
                'port' => 6881, 'uploaded' => $completed ? 1024 : 0, 'downloaded' => $completed ? 4096 : 0,
                'left' => $completed ? 0 : 4096, 'event' => $event, 'numwant' => 0,
            ]);
            $result = app(AnnouncePipeline::class)->handle($request, $user->passkey);
            checkConcurrency(! $result->isFailure, "Unexpected $event failure");
            exit(0);
        } catch (Throwable $e) {
            fwrite(STDERR, $e::class.' at '.basename($e->getFile()).':'.$e->getLine().PHP_EOL);
            exit(1);
        }
    }

    $deadline = microtime(true) + 25;
    while (count(glob("$dir/ready-*")) < 8 && microtime(true) < $deadline) {
        usleep(10000);
    }
    $sessions = array_unique(array_map('file_get_contents', glob("$dir/ready-*")));
    touch("$dir/go");
    $failures = 0;
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        if (! pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
            $failures++;
        }
    }
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
    checkConcurrency($failures === 0 && count($sessions) === 8, "Failed workers: $failures");
}

$clock = now()->startOfSecond();
foreach ([false, true] as $freeleech) {
    Carbon::setTestNow($clock);
    $user = User::factory()->create();
    $torrent = Torrent::factory()->approved()->create(['size_bytes' => 4096, 'is_freeleech' => $freeleech, 'completed' => 0]);
    $pair = ['user_id' => $user->id, 'torrent_id' => $torrent->id];
    raceAnnouncements($user, $torrent, 'started');
    Carbon::setTestNow($clock->copy()->addSeconds(60));
    raceAnnouncements($user, $torrent, 'completed');
    Carbon::setTestNow($clock->copy()->addSeconds(180));
    raceAnnouncements($user, $torrent, 'completed');

    $row = UserTorrent::query()->where($pair)->sole();
    $stat = UserStat::query()->where('user_id', $user->id)->sole();
    $credit = TorrentUserStat::query()->where($pair)->sole();
    $hnr = HnrObligation::query()->where($pair)->sole();
    $ratio = app(DownloadEligibilityPolicy::class)->checkRatio($user, $torrent);
    checkConcurrency(Peer::query()->where($pair)->count() === 1 && $row->uploaded === 1024 && $row->downloaded === 4096, 'Peer or byte mismatch');
    checkConcurrency($row->completed_at?->equalTo($clock->copy()->addSeconds(60)) === true
        && (int) $torrent->fresh()->completed === 1 && $credit->times_completed === 1 && $stat->completed_torrents_count === 1, 'Duplicate completion');
    foreach ([$credit, $stat] as $counter) {
        checkConcurrency($counter->uploaded_bytes === 1024 && $counter->downloaded_bytes === ($freeleech ? 0 : 4096), 'Credit mismatch');
    }
    checkConcurrency($hnr->uploaded_bytes === 1024 && $hnr->downloaded_bytes === 4096 && $hnr->seed_seconds === 120 && $hnr->fulfilled_at === null, 'HnR mismatch');
    checkConcurrency($ratio['allowed'] === $freeleech && $ratio['reason'] === ($freeleech ? 'freeleech' : 'ratio_too_low'), 'Ratio mismatch');
    printf("VERIFIED %s credits=%d/%d HnR=%d/%d seed=%ds completions=%d\n", $ratio['reason'], $stat->uploaded_bytes, $stat->downloaded_bytes, $hnr->uploaded_bytes, $hnr->downloaded_bytes, $hnr->seed_seconds, $credit->times_completed);
}

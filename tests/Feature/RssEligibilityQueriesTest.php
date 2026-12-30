<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HnrAccount;
use App\Models\Torrent;
use App\Models\User;
use App\Models\UserStat;
use App\Services\Settings\SiteSettingsRepository;
use App\Services\Tracker\RatioRulesConfig;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class RssEligibilityQueriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_ratio_and_hnr_reads_are_constant_for_a_full_candidate_batch(): void
    {
        $this->measure(false);
    }

    public function test_restricted_members_recover_only_eligible_torrents_with_bounded_queries(): void
    {
        $this->measure(true);
    }

    private function measure(bool $restricted): void
    {
        $settings = app(SiteSettingsRepository::class);
        $settings->set('hnr.enabled', true, 'bool');
        $settings->set(RatioRulesConfig::ENFORCEMENT_ENABLED, true, 'bool');
        $settings->set(RatioRulesConfig::MINIMUM_DOWNLOAD_RATIO, 1, 'float');
        $user = User::factory()->create();
        $token = $user->rotateRssToken();
        UserStat::query()->create(['user_id' => $user->id, 'uploaded_bytes' => 1, 'downloaded_bytes' => 1000]);
        if ($restricted) {
            HnrAccount::query()->forceCreate(['user_id' => $user->id, 'restricted_at' => now()]);
        }
        $uploader = User::factory()->create();
        Torrent::factory()->count(99)->create(['user_id' => $uploader->id, 'is_freeleech' => false]);
        Torrent::factory()->create(['user_id' => $user->id, 'name' => 'My Recovery Item', 'is_freeleech' => false]);
        $counts = ['user_stats' => 0, 'hnr_accounts' => 0, 'hnr_obligations' => 0];
        $total = 0;
        DB::listen(static function (QueryExecuted $query) use (&$counts, &$total): void {
            $total++;
            foreach (array_keys($counts) as $table) {
                if (str_contains($query->sql, $table)) {
                    $counts[$table]++;
                }
            }
        });
        $result = $this->get(route('rss.feed', ['token' => $token]))->assertOk();
        fwrite(STDERR, 'RSS100 '.json_encode([$restricted, $total, $counts]).PHP_EOL);
        $this->assertSame($restricted ? 1 : 0, substr_count((string) $result->getContent(), '<item>'));
        $this->assertSame(1, $counts['hnr_accounts']);
        $this->assertSame($restricted ? 0 : 1, $counts['user_stats']);
        $this->assertLessThanOrEqual(1, $counts['hnr_obligations']);
    }
}

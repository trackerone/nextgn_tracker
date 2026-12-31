<?php

declare(strict_types=1);

namespace Tests\Feature\Tracker;

use App\Models\Peer;
use App\Models\SecurityEvent;
use App\Models\Torrent;
use App\Models\User;
use App\Models\UserStat;
use App\Models\UserTorrent;
use App\Services\BencodeService;
use App\Services\Settings\SiteSettingsRepository;
use App\Services\Tracker\DownloadEligibilityPolicy;
use App\Services\Tracker\RatioRulesConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AnnounceTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_torrent_uses_one_canonical_info_hash_lookup(): void
    {
        $user = User::factory()->create();
        $hash = str_repeat('ab', 20);
        DB::enableQueryLog();
        $this->announce($user, $hash)->assertOk();
        $bindings = collect(DB::getQueryLog())->pluck('bindings')->flatten()->all();
        DB::disableQueryLog();
        $this->assertSame(1, count(array_keys($bindings, strtoupper($hash), true)));
        $this->assertNotContains($hash, $bindings);
    }

    public function test_binary_announce_parameters_keep_leading_space_and_trailing_nul(): void
    {
        $user = User::factory()->create();
        $hash = "\x20".str_repeat('h', 18)."\x00";
        $peerId = "\x20".str_repeat('p', 18)."\x00";
        $torrent = Torrent::factory()->create(['info_hash' => strtoupper(bin2hex($hash))]);
        $query = http_build_query([
            'info_hash' => $hash, 'peer_id' => $peerId,
            'port' => 6881, 'uploaded' => 0, 'downloaded' => 0, 'left' => 0,
        ], '', '&', PHP_QUERY_RFC3986);

        $this->get('/announce/'.$user->ensurePasskey().'?'.$query)
            ->assertOk()->assertSee(__('tracker.banned_client'), false);
        $this->assertSame(0, $torrent->peers()->count());

        // This byte-preservation fixture has no client fingerprint.
        config()->push('tracker_clients.allowed_clients', '~^Unknown$~');
        $this->get('/announce/'.$user->ensurePasskey().'?'.$query)
            ->assertOk()->assertDontSee('failure reason', false);
        $this->assertSame($peerId, $torrent->peers()->sole()->peer_id);
    }

    public function test_announce_uses_connection_address_even_when_ip_is_supplied(): void
    {
        $user = User::factory()->create();
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('connection-ip');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.7']);
        $query = http_build_query([
            'info_hash' => $hash, 'peer_id' => $this->makePeerIdHex('address'),
            'ip' => '2001:db8::1', 'port' => 6881, 'uploaded' => 0, 'downloaded' => 0, 'left' => 0,
        ]);
        $this->get('/announce/'.$user->ensurePasskey().'?'.$query)->assertOk();
        $this->assertSame('192.0.2.7', $torrent->peers()->sole()->ip);
    }

    public function test_snapshot_expires_only_stale_peers_and_recounts_after_timeout_change(): void
    {
        $this->travelTo(now()->startOfSecond());
        $settings = app(SiteSettingsRepository::class);
        $settings->set('tracker.runtime.ghost_peer_timeout_minutes', 5, 'int');
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('incremental-counts');
        $user = User::factory()->create();
        Peer::factory()->for($torrent)->create(['is_seeder' => true, 'last_announce_at' => now()->subMinutes(4)]);
        $send = fn (int $left) => $this->decodeAnnouncePayload($this->announce($user, $hash, ['event' => 'started', 'left' => $left]));
        $this->assertSame(1, $send(100)['complete']);
        $this->travel(60)->seconds();
        $result = $send(0);
        $this->assertSame(1, $result['complete']);
        $this->assertSame(0, $result['incomplete']);
        $settings->set('tracker.runtime.ghost_peer_timeout_minutes', 10, 'int');
        $this->assertSame(2, $send(0)['complete']);
        $this->travel(11)->minutes();
        $this->assertSame(1, $send(0)['complete']);
        $this->assertSame(1, $torrent->fresh()->seeders);
    }

    public function test_warm_announce_skips_full_counts_and_repairs_drift_after_fifteen_minutes(): void
    {
        $user = User::factory()->create();
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('warm-counts');
        $this->announce($user, $hash, ['event' => 'started'])->assertOk();
        $this->travel(60)->seconds();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $reply = $this->decodeAnnouncePayload($this->announce($user, $hash));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame(1, $reply['incomplete']);
        foreach ($queries as $query) {
            $sql = strtolower(str_replace(['"', '`'], '', $query['query']));
            if (str_contains($sql, 'from peers ')) {
                $this->assertStringNotContainsString('count(', $sql);
            }
            if (str_contains($sql, 'from torrents ')) {
                $this->assertStringNotContainsString('for update', $sql);
            }
        }

        $torrent->forceFill(['seeders' => 999])->save();
        $this->travel(15)->minutes();
        $this->assertSame(0, $this->decodeAnnouncePayload($this->announce($user, $hash))['complete']);
    }

    public function test_invalid_passkey_returns_failure(): void
    {
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-invalid-passkey');

        $params = [
            'info_hash' => $infoHashHex,
            'peer_id' => $this->makePeerIdHex('invalid-passkey'),
            'port' => 6881,
            'uploaded' => 0,
            'downloaded' => 0,
            'left' => 100,
        ];

        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        $response = $this->get(sprintf('/announce/%s?%s', 'not-a-real-passkey', $query));
        $response->assertOk();

        $expected = app(BencodeService::class)->encode([
            'failure reason' => 'Invalid passkey.',
        ]);

        $this->assertSame($expected, $response->getContent());
    }

    public function test_banned_or_disabled_user_passkey_is_rejected(): void
    {
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-user-state-rejected');

        $query = http_build_query([
            'info_hash' => $infoHashHex,
            'peer_id' => $this->makePeerIdHex('user-state-rejected'),
            'port' => 6881,
            'uploaded' => 0,
            'downloaded' => 0,
            'left' => 100,
        ], '', '&', PHP_QUERY_RFC3986);

        $bannedUser = User::factory()->create(['is_banned' => true]);
        $disabledUser = User::factory()->create(['is_disabled' => true]);

        $this->get(sprintf('/announce/%s?%s', $bannedUser->ensurePasskey(), $query))
            ->assertOk()
            ->assertSee('Invalid passkey.', false);

        $this->get(sprintf('/announce/%s?%s', $disabledUser->ensurePasskey(), $query))
            ->assertOk()
            ->assertSee('Invalid passkey.', false);
    }

    public function test_started_event_registers_peer_and_returns_payload(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_MODERATOR,
        ]);

        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-started');
        $peerIdHex = $this->makePeerIdHex('peer-started');

        $response = $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'left' => 100,
        ]);

        $response->assertOk();

        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->id,
            'peer_id' => hex2bin($peerIdHex),
        ]);

        $this->assertStringContainsString(
            '8:intervali1800e',
            (string) $response->getContent()
        );
    }

    public function test_real_client_binary_info_hash_is_not_changed_by_request_sanitization(): void
    {
        $user = User::factory()->create();
        $infoHashHex = '1ABC94275D44BC5AA083C262186343E731612313';
        $infoHash = hex2bin($infoHashHex);
        $peerId = '-qB4600-123456789012';

        $this->assertIsString($infoHash);
        $this->assertSame(20, strlen($infoHash));
        $this->assertSame(20, strlen($peerId));

        $torrent = Torrent::factory()->create([
            'info_hash' => $infoHashHex,
        ]);
        $query = http_build_query([
            'info_hash' => $infoHash,
            'peer_id' => $peerId,
            'port' => 6881,
            'uploaded' => 0,
            'downloaded' => 0,
            'left' => 1,
            'event' => 'started',
        ], '', '&', PHP_QUERY_RFC3986);

        $this->get('/announce/'.$user->ensurePasskey().'?'.$query)
            ->assertOk();

        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->getKey(),
            'user_id' => $user->getKey(),
            'peer_id' => $peerId,
            'left' => 1,
            'is_seeder' => false,
        ]);
    }

    public function test_tracker_staff_access_matches_user_for_all_former_aliases(): void
    {
        [$torrent] = $this->createTorrentWithInfoHashHex('staff-access', ['is_banned' => true]);
        $resolver = app(\App\Tracker\Announce\TorrentAccessResolver::class);
        foreach (['moderator', 'admin', 'sysop', 'mod1', 'mod2', 'admin1', 'admin2', 'user', 'uploader'] as $role) {
            $user = User::factory()->make(['role' => $role, 'is_staff' => false, 'role_id' => null]);
            $this->assertSame(in_array($role, ['moderator', 'admin', 'sysop'], true), $user->isStaff(), $role);
            $this->assertSame($user->isStaff(), $resolver->canAccess($user, $torrent), $role);
        }
    }

    public function test_banned_torrent_returns_failure(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_USER,
        ]);

        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-banned', [
            'is_banned' => true,
        ]);

        $response = $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('banned'),
        ]);

        $response->assertOk();
        $this->assertStringContainsString(
            'Torrent is banned',
            (string) $response->getContent()
        );
    }

    public function test_unapproved_torrent_is_rejected_for_regular_users(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_USER,
        ]);

        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-unapproved', [
            'is_approved' => false,
            'status' => Torrent::STATUS_PENDING,
        ]);

        $response = $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('unapproved'),
        ]);

        $response->assertOk();
        $this->assertStringContainsString(
            'Torrent is not approved yet',
            (string) $response->getContent()
        );
    }

    public static function leechSessions(): array
    {
        return [
            'missing event' => ['new', false],
            'seeder switches to leech' => ['seed', false],
            'expired download' => ['expired', false],
            'ongoing download' => ['active', true],
            'repeated started' => ['restart', true],
            'freeleech' => ['free', true],
            'staff' => ['staff', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('leechSessions')]
    public function test_low_ratio_session_boundary(string $scenario, bool $allowed): void
    {
        $user = User::factory()->create(['role' => $scenario === 'staff' ? User::ROLE_MODERATOR : User::ROLE_USER]);
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('session-boundary', [
            'is_freeleech' => $scenario === 'free',
        ]);
        UserStat::query()->create(['user_id' => $user->id, 'uploaded_bytes' => 10, 'downloaded_bytes' => 1000]);
        $this->setAnnounceRatioPolicy(0.5, true, true, false);

        if (in_array($scenario, ['seed', 'expired', 'active', 'restart'], true)) {
            $torrent->peers()->create([
                'user_id' => $user->id,
                'peer_id' => hex2bin($this->makePeerIdHex('default-peer')),
                'ip' => '127.0.0.1',
                'port' => 6881,
                'uploaded' => 0,
                'downloaded' => 0,
                'left' => $scenario === 'seed' ? 0 : 110,
                'is_seeder' => $scenario === 'seed',
                'last_announce_at' => $scenario === 'expired' ? now()->subDay() : now()->subMinutes(2),
            ]);
        }

        $before = $torrent->peers()->first()?->getAttributes();
        $response = $this->announce($user, $hash, $scenario === 'restart' ? ['event' => 'started'] : [])->assertOk();
        if ($allowed) {
            $response->assertDontSee('failure reason', false);
            $this->assertSame(100, $torrent->peers()->sole()->left);
        } else {
            $response->assertSee(__('tracker.ratio_too_low'), false);
            $this->assertSame($before, $torrent->peers()->first()?->getAttributes());
        }
    }

    public function test_low_ratio_user_blocked_on_started_event(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-low-ratio');
        $peerIdHex = $this->makePeerIdHex('low-ratio');

        UserStat::query()->create([
            'user_id' => $user->id,
            'uploaded_bytes' => 10,
            'downloaded_bytes' => 200,
        ]);
        UserTorrent::factory()
            ->for($user)
            ->for($torrent)
            ->create([
                'uploaded' => 10,
                'downloaded' => 200,
            ]);

        $response = $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'left' => 100,
        ]);

        $response->assertOk();
        $this->assertStringContainsString(
            'ratio is too low',
            (string) $response->getContent()
        );
    }

    public function test_sysop_ratio_threshold_is_identical_for_torrent_download_and_new_announce(): void
    {
        $member = User::factory()->create();
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('sysop-ratio-single-policy');

        UserStat::query()->create([
            'user_id' => $member->id,
            'uploaded_bytes' => 600,
            'downloaded_bytes' => 1_000,
        ]);

        $this->setAnnounceRatioPolicy(0.8, true, false, false);

        $this->assertSame(
            'ratio_too_low',
            app(DownloadEligibilityPolicy::class)->check($member, $torrent)['reason']
        );

        $denied = $this->announce($member, $hash, [
            'event' => 'started',
            'left' => 100,
        ])->assertOk();
        $this->assertStringContainsString(
            'Your ratio is too low to start new downloads.',
            (string) $denied->getContent()
        );
        $this->assertDatabaseCount('peers', 0);

        $this->setAnnounceRatioPolicy(0.5, true, false, false);
        $this->assertTrue(app(DownloadEligibilityPolicy::class)->check($member, $torrent)['allowed']);

        $allowed = $this->announce($member, $hash, [
            'event' => 'started',
            'left' => 100,
        ])->assertOk();
        $this->assertStringNotContainsString('failure reason', (string) $allowed->getContent());
        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->id,
            'user_id' => $member->id,
        ]);
    }

    public function test_sysop_can_disable_ratio_enforcement_for_new_announces(): void
    {
        $member = User::factory()->create();
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('sysop-ratio-disabled');

        UserStat::query()->create([
            'user_id' => $member->id,
            'uploaded_bytes' => 10,
            'downloaded_bytes' => 1_000,
        ]);

        $this->setAnnounceRatioPolicy(1.5, false, false, false);

        $this->assertSame(
            'enforcement_disabled',
            app(DownloadEligibilityPolicy::class)->check($member, $torrent)['reason']
        );

        $allowed = $this->announce($member, $hash, [
            'event' => 'started',
            'left' => 100,
        ])->assertOk();
        $this->assertStringNotContainsString('failure reason', (string) $allowed->getContent());
    }

    public function test_sysop_freeleech_bypass_applies_to_new_announces(): void
    {
        $member = User::factory()->create();
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('sysop-freeleech-bypass', [
            'is_freeleech' => true,
        ]);

        UserStat::query()->create([
            'user_id' => $member->id,
            'uploaded_bytes' => 10,
            'downloaded_bytes' => 1_000,
        ]);

        $this->setAnnounceRatioPolicy(0.5, true, true, false);
        $this->assertSame(
            'freeleech',
            app(DownloadEligibilityPolicy::class)->check($member, $torrent)['reason']
        );

        $allowed = $this->announce($member, $hash, [
            'event' => 'started',
            'left' => 100,
        ])->assertOk();
        $this->assertStringNotContainsString('failure reason', (string) $allowed->getContent());

        $this->setAnnounceRatioPolicy(0.5, true, false, false);
        $denied = $this->announce($member, $hash, [
            'peer_id' => $this->makePeerIdHex('sysop-freeleech-disabled'),
            'event' => 'started',
            'left' => 100,
        ])->assertOk();
        $this->assertStringContainsString('ratio is too low', (string) $denied->getContent());
    }

    public function test_sysop_no_history_grace_applies_to_new_announces(): void
    {
        $member = User::factory()->create();
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('sysop-no-history');

        $this->setAnnounceRatioPolicy(0.5, true, false, false);
        $denied = $this->announce($member, $hash, [
            'event' => 'started',
            'left' => 100,
        ])->assertOk();
        $this->assertStringContainsString('ratio is too low', (string) $denied->getContent());

        $this->setAnnounceRatioPolicy(0.5, true, false, true);
        $this->assertSame(
            'no_history',
            app(DownloadEligibilityPolicy::class)->check($member, $torrent)['reason']
        );

        $allowed = $this->announce($member, $hash, [
            'event' => 'started',
            'left' => 100,
        ])->assertOk();
        $this->assertStringNotContainsString('failure reason', (string) $allowed->getContent());
    }

    public function test_ratio_policy_does_not_block_seeding_or_staff_started_events(): void
    {
        $member = User::factory()->create();
        $moderator = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('sysop-ratio-exemptions');

        foreach ([$member, $moderator] as $user) {
            UserStat::query()->create([
                'user_id' => $user->id,
                'uploaded_bytes' => 10,
                'downloaded_bytes' => 1_000,
            ]);
        }

        $this->setAnnounceRatioPolicy(0.5, true, false, false);

        $seeding = $this->announce($member, $hash, [
            'event' => 'started',
            'left' => 0,
        ])->assertOk();
        $this->assertStringNotContainsString('failure reason', (string) $seeding->getContent());

        $staff = $this->announce($moderator, $hash, [
            'event' => 'started',
            'left' => 100,
        ])->assertOk();
        $this->assertStringNotContainsString('failure reason', (string) $staff->getContent());
    }

    public function test_completed_event_sets_completed_at_once(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-complete-once');
        $peerIdHex = $this->makePeerIdHex('complete-once');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'left' => 100,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();

        $snatch = UserTorrent::query()
            ->where('user_id', $user->id)
            ->where('torrent_id', $torrent->id)
            ->first();

        $this->assertNotNull($snatch);
        $this->assertNotNull($snatch->completed_at);

        $firstCompletedAt = $snatch->completed_at;

        $this->travel(5)->minutes();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();

        $snatch->refresh();

        $this->assertSame(
            $firstCompletedAt->toDateTimeString(),
            $snatch->completed_at->toDateTimeString()
        );
    }

    public function test_stopped_event_removes_peer_and_updates_stats(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-stopped');
        $peerIdHex = $this->makePeerIdHex('stopped-peer');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
        ])->assertOk();

        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->id,
            'peer_id' => hex2bin($peerIdHex),
        ]);

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'stopped',
        ])->assertOk();

        $this->assertDatabaseMissing('peers', [
            'torrent_id' => $torrent->id,
            'peer_id' => hex2bin($peerIdHex),
        ]);
    }

    public function test_stopped_event_on_missing_peer_returns_success_without_creating_peer(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-stopped-missing');

        $response = $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('missing-stopped-peer'),
            'event' => 'stopped',
        ]);

        $response->assertOk();
        $this->assertStringNotContainsString('failure reason', (string) $response->getContent());
        $this->assertDatabaseCount('peers', 0);
        $this->assertDatabaseHas('user_torrents', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
        ]);
    }

    public function test_peer_identity_is_scoped_to_user_for_matching_peer_ids(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-user-scoped-peer-id');
        $peerIdHex = $this->makePeerIdHex('shared-peer-id');
        $peerIdBinary = hex2bin($peerIdHex);

        $this->announce($userA, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 100,
            'downloaded' => 200,
            'left' => 300,
        ])->assertOk();

        $this->announce($userB, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 400,
            'downloaded' => 500,
            'left' => 0,
        ])->assertOk();

        $this->assertDatabaseCount('peers', 2);
        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->id,
            'user_id' => $userA->id,
            'peer_id' => $peerIdBinary,
            'uploaded' => 100,
            'downloaded' => 200,
            'left' => 300,
        ]);
        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->id,
            'user_id' => $userB->id,
            'peer_id' => $peerIdBinary,
            'uploaded' => 400,
            'downloaded' => 500,
            'left' => 0,
        ]);

        $this->announce($userB, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'stopped',
            'uploaded' => 400,
            'downloaded' => 500,
            'left' => 0,
        ])->assertOk();

        $this->assertDatabaseCount('peers', 1);
        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->id,
            'user_id' => $userA->id,
            'peer_id' => $peerIdBinary,
            'uploaded' => 100,
            'downloaded' => 200,
            'left' => 300,
        ]);
        $this->assertDatabaseMissing('peers', [
            'torrent_id' => $torrent->id,
            'user_id' => $userB->id,
            'peer_id' => $peerIdBinary,
        ]);
    }

    public function test_announce_without_event_updates_existing_peer_and_left_zero_sets_seeder(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-no-event-update');
        $peerIdHex = $this->makePeerIdHex('peer-no-event');
        $peerIdBinary = hex2bin($peerIdHex);

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 5,
            'downloaded' => 10,
            'left' => 100,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'uploaded' => 50,
            'downloaded' => 100,
            'left' => 0,
        ])->assertOk();

        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->id,
            'peer_id' => $peerIdBinary,
            'uploaded' => 50,
            'downloaded' => 100,
            'left' => 0,
            'is_seeder' => true,
        ]);

        $this->assertDatabaseHas('user_torrents', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'uploaded' => 50,
            'downloaded' => 100,
        ]);
    }

    public function test_completed_event_does_not_double_increment_torrent_completed_counter(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-completed-counter-once');
        $peerIdHex = $this->makePeerIdHex('peer-completed-counter');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'left' => 50,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();

        $torrent->refresh();

        $this->assertSame(1, $torrent->completed);
    }

    public function test_completed_event_from_different_peer_ids_increments_counter_once(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-completed-counter-different-peers');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('peer-completed-counter-one'),
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();

        $firstCompletedAt = UserTorrent::query()
            ->where('user_id', $user->id)
            ->where('torrent_id', $torrent->id)
            ->value('completed_at');

        $this->travel(5)->minutes();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('peer-completed-counter-two'),
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();

        $torrent->refresh();

        $this->assertSame(1, $torrent->completed);
        $this->assertDatabaseCount('user_torrents', 1);
        $this->assertEquals(
            $firstCompletedAt,
            UserTorrent::query()
                ->where('user_id', $user->id)
                ->where('torrent_id', $torrent->id)
                ->value('completed_at')
        );
    }

    public function test_completed_event_sequence_with_existing_incomplete_snatch_is_idempotent(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-completed-counter-existing-snatch');

        UserTorrent::query()->create([
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'uploaded' => 0,
            'downloaded' => 0,
            'completed_at' => null,
        ]);

        $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('peer-existing-snatch-one'),
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('peer-existing-snatch-two'),
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();

        $torrent->refresh();

        $this->assertSame(1, $torrent->completed);
        $this->assertDatabaseHas('user_torrents', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
        ]);

        $completedAt = UserTorrent::query()
            ->where('user_id', $user->id)
            ->where('torrent_id', $torrent->id)
            ->value('completed_at');

        $this->assertNotNull($completedAt);
    }

    public function test_ratio_stats_accumulate_only_positive_deltas(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-positive-deltas');
        $peerIdHex = $this->makePeerIdHex('peer-ratio-positive-deltas');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 100,
            'downloaded' => 50,
            'left' => 500,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'uploaded' => 160,
            'downloaded' => 95,
            'left' => 300,
        ])->assertOk();

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'uploaded_bytes' => 60,
            'downloaded_bytes' => 45,
        ]);

        $this->assertDatabaseHas('torrent_user_stats', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'uploaded_bytes' => 60,
            'downloaded_bytes' => 45,
        ]);
    }

    public function test_ratio_stats_first_announce_without_existing_peer_does_not_credit_bytes(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-first-announce-zero');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('peer-ratio-first-announce-zero'),
            'event' => 'started',
            'uploaded' => 999,
            'downloaded' => 555,
            'left' => 100,
        ])->assertOk();

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'uploaded_bytes' => 0,
            'downloaded_bytes' => 0,
        ]);

        $this->assertDatabaseHas('torrent_user_stats', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'uploaded_bytes' => 0,
            'downloaded_bytes' => 0,
        ]);
    }

    public function test_ratio_stats_on_freeleech_credit_upload_but_not_download(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-freeleech-credit', [
            'is_freeleech' => true,
        ]);
        $peerIdHex = $this->makePeerIdHex('peer-ratio-freeleech-credit');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 100,
            'downloaded' => 50,
            'left' => 500,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'uploaded' => 160,
            'downloaded' => 95,
            'left' => 300,
        ])->assertOk();

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'uploaded_bytes' => 60,
            'downloaded_bytes' => 0,
        ]);

        $this->assertDatabaseHas('torrent_user_stats', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'uploaded_bytes' => 60,
            'downloaded_bytes' => 0,
        ]);
    }

    public function test_turning_on_freeleech_during_an_active_peer_session_changes_only_future_ratio_credit(): void
    {
        $user = User::factory()->create();
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('freeleech-toggle-active-peer', [
            'is_freeleech' => false,
        ]);
        $peer = $this->makePeerIdHex('freeleech-toggle-active-peer');

        $this->announce($user, $hash, [
            'peer_id' => $peer,
            'event' => 'started',
            'uploaded' => 100,
            'downloaded' => 50,
            'left' => 500,
        ])->assertOk();

        $this->announce($user, $hash, [
            'peer_id' => $peer,
            'uploaded' => 160,
            'downloaded' => 95,
            'left' => 450,
        ])->assertOk();

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'uploaded_bytes' => 60,
            'downloaded_bytes' => 45,
        ]);

        $torrent->forceFill(['is_freeleech' => true])->save();

        $this->announce($user, $hash, [
            'peer_id' => $peer,
            'uploaded' => 210,
            'downloaded' => 145,
            'left' => 400,
        ])->assertOk();

        // Physical peer downloaded totals keep increasing, but ratio credit no
        // longer counts new downloaded bytes once freeleech is enabled.
        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'uploaded_bytes' => 110,
            'downloaded_bytes' => 45,
        ]);
        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->id,
            'user_id' => $user->id,
            'downloaded' => 145,
        ]);
    }

    public function test_ratio_stats_first_announce_on_freeleech_does_not_credit_fake_delta(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-freeleech-first-announce', [
            'is_freeleech' => true,
        ]);

        $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('peer-ratio-freeleech-first-announce'),
            'event' => 'started',
            'uploaded' => 999,
            'downloaded' => 555,
            'left' => 100,
        ])->assertOk();

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'uploaded_bytes' => 0,
            'downloaded_bytes' => 0,
        ]);

        $this->assertDatabaseHas('torrent_user_stats', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'uploaded_bytes' => 0,
            'downloaded_bytes' => 0,
        ]);
    }

    public function test_ratio_stats_ignore_negative_deltas(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-negative-deltas');
        $peerIdHex = $this->makePeerIdHex('peer-ratio-negative-deltas');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 100,
            'downloaded' => 100,
            'left' => 100,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'uploaded' => 10,
            'downloaded' => 20,
            'left' => 90,
        ])->assertOk();

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'uploaded_bytes' => 0,
            'downloaded_bytes' => 0,
        ]);

        $this->assertDatabaseHas('torrent_user_stats', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'uploaded_bytes' => 0,
            'downloaded_bytes' => 0,
        ]);

        $this->assertDatabaseHas('security_events', [
            'user_id' => $user->id,
            'event_type' => 'tracker.announce.suspicious_delta',
        ]);
    }

    public function test_excessive_upload_delta_is_not_credited_and_is_logged(): void
    {
        config()->set('tracker.credit.max_upload_bytes_per_second', 100);

        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-excessive-upload', [
            'size_bytes' => 1_000_000,
        ]);
        $peerIdHex = $this->makePeerIdHex('peer-ratio-excessive-upload');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 0,
            'downloaded' => 0,
            'left' => 500,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'uploaded' => 10_000,
            'downloaded' => 0,
            'left' => 500,
        ])->assertOk();

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'uploaded_bytes' => 0,
            'downloaded_bytes' => 0,
        ]);

        $event = SecurityEvent::query()
            ->where('event_type', 'tracker.announce.suspicious_delta')
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertContains('uploaded_implausible', $event->context['reasons'] ?? []);
        $this->assertSame(0, $event->context['credited_uploaded_delta'] ?? null);
    }

    public function test_excessive_download_delta_is_not_credited_and_is_logged(): void
    {
        config()->set('tracker.credit.max_download_bytes_per_second', 100);

        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-excessive-download', [
            'size_bytes' => 1_000_000,
        ]);
        $peerIdHex = $this->makePeerIdHex('peer-ratio-excessive-download');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 0,
            'downloaded' => 0,
            'left' => 500,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'uploaded' => 0,
            'downloaded' => 10_000,
            'left' => 400,
        ])->assertOk();

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'uploaded_bytes' => 0,
            'downloaded_bytes' => 0,
        ]);

        $event = SecurityEvent::query()
            ->where('event_type', 'tracker.announce.suspicious_delta')
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertContains('downloaded_implausible', $event->context['reasons'] ?? []);
        $this->assertSame(0, $event->context['credited_downloaded_delta'] ?? null);
    }

    public function test_freeleech_excessive_upload_delta_is_not_credited(): void
    {
        config()->set('tracker.credit.max_upload_bytes_per_second', 100);

        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-freeleech-excessive-upload', [
            'is_freeleech' => true,
            'size_bytes' => 1_000_000,
        ]);
        $peerIdHex = $this->makePeerIdHex('peer-ratio-freeleech-excessive-upload');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 0,
            'downloaded' => 0,
            'left' => 500,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'uploaded' => 10_000,
            'downloaded' => 10_000,
            'left' => 400,
        ])->assertOk();

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'uploaded_bytes' => 0,
            'downloaded_bytes' => 0,
        ]);

        $this->assertDatabaseHas('security_events', [
            'user_id' => $user->id,
            'event_type' => 'tracker.announce.suspicious_delta',
        ]);
    }

    public function test_ratio_stats_ignore_negative_deltas_on_freeleech(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-freeleech-negative-deltas', [
            'is_freeleech' => true,
        ]);
        $peerIdHex = $this->makePeerIdHex('peer-ratio-freeleech-negative-deltas');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 100,
            'downloaded' => 100,
            'left' => 100,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'uploaded' => 10,
            'downloaded' => 20,
            'left' => 90,
        ])->assertOk();

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'uploaded_bytes' => 0,
            'downloaded_bytes' => 0,
        ]);

        $this->assertDatabaseHas('torrent_user_stats', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'uploaded_bytes' => 0,
            'downloaded_bytes' => 0,
        ]);
    }

    public function test_repeated_announce_with_same_counters_does_not_double_credit_ratio_stats(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-repeat-no-double-credit');
        $peerIdHex = $this->makePeerIdHex('peer-ratio-repeat-no-double-credit');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 100,
            'downloaded' => 50,
            'left' => 500,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'uploaded' => 160,
            'downloaded' => 95,
            'left' => 300,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'uploaded' => 160,
            'downloaded' => 95,
            'left' => 300,
        ])->assertOk();

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'uploaded_bytes' => 60,
            'downloaded_bytes' => 45,
        ]);

        $this->assertDatabaseHas('torrent_user_stats', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'uploaded_bytes' => 60,
            'downloaded_bytes' => 45,
        ]);
    }

    public function test_completion_rollback_logs_specific_security_event(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-completion-rollback-log');
        $peerIdHex = $this->makePeerIdHex('peer-ratio-completion-rollback-log');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'left' => 0,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'left' => 100,
        ])->assertOk();

        $completionRollbackEvent = SecurityEvent::query()
            ->where('event_type', 'tracker.announce.completion_rollback')
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($completionRollbackEvent);
        $this->assertSame(['completion_rollback'], $completionRollbackEvent->context['reasons'] ?? []);
    }

    public function test_ratio_stats_completion_transition_updates_completion_counters(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-completion-transition');
        $peerIdHex = $this->makePeerIdHex('peer-ratio-completion-transition');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'left' => 100,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'left' => 0,
        ])->assertOk();

        $this->assertDatabaseHas('torrent_user_stats', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'times_completed' => 1,
        ]);

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'completed_torrents_count' => 1,
        ]);
    }

    public function test_ratio_stats_repeated_complete_announce_does_not_increment_unique_completion_twice(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-ratio-complete-no-double-unique');
        $peerIdHex = $this->makePeerIdHex('peer-ratio-complete-no-double-unique');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'left' => 50,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();

        $this->assertDatabaseHas('torrent_user_stats', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'times_completed' => 1,
        ]);

        $this->assertDatabaseHas('user_stats', [
            'user_id' => $user->id,
            'completed_torrents_count' => 1,
        ]);
    }

    public function test_malformed_info_hash_is_rejected(): void
    {
        $user = User::factory()->create();

        $response = $this->announce($user, 'abcd', [
            'info_hash' => 'short',
        ]);

        $response->assertOk();
        $this->assertStringContainsString('info_hash must be exactly 20 bytes', (string) $response->getContent());
    }

    public function test_malformed_peer_id_is_rejected(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-malformed-peer-id');

        $response = $this->announce($user, $infoHashHex, [
            'peer_id' => 'short-peer-id',
        ]);

        $response->assertOk();
        $this->assertStringContainsString('peer_id must be exactly 20 bytes', (string) $response->getContent());
    }

    public function test_banned_client_is_rejected_with_expected_failure_reason(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-banned-client');

        $response = $this->withHeader('User-Agent', 'FakeClient/1.0')
            ->get(sprintf(
                '/announce/%s?%s',
                $user->ensurePasskey(),
                http_build_query([
                    'info_hash' => strtolower($infoHashHex),
                    'peer_id' => $this->makePeerIdHex('banned-client-peer'),
                    'port' => 6881,
                    'uploaded' => 0,
                    'downloaded' => 0,
                    'left' => 100,
                ], '', '&', PHP_QUERY_RFC3986)
            ));

        $response->assertOk();
        $this->assertStringContainsString('Client is banned', (string) $response->getContent());
    }

    public function test_numwant_above_limit_is_clamped_instead_of_rejected(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-numwant-clamp');
        $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('owner-peer'),
            'event' => 'started',
            'left' => 0,
        ])->assertOk();

        for ($i = 0; $i < 210; $i++) {
            Peer::query()->create([
                'torrent_id' => $torrent->id,
                'user_id' => User::factory()->create()->id,
                'peer_id' => hex2bin($this->makePeerIdHex('peer-'.$i)),
                'ip' => sprintf('10.10.%d.%d', intdiv($i, 250), ($i % 250) + 1),
                'port' => 7000 + $i,
                'uploaded' => 0,
                'downloaded' => 0,
                'left' => 0,
                'is_seeder' => true,
                'last_announce_at' => now(),
            ]);
        }

        $response = $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('owner-peer'),
            'numwant' => 500,
        ]);

        $response->assertOk();
        $this->assertSame(200 * 6, strlen($this->decodeAnnouncePayload($response)['peers']));
        $this->assertStringNotContainsString('must not be greater than 200', (string) $response->getContent());
    }

    public function test_numwant_zero_returns_success_with_no_peers(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-numwant-zero');
        $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('owner-numwant-zero'),
            'event' => 'started',
            'left' => 0,
        ])->assertOk();

        $otherUser = User::factory()->create();
        $this->announce($otherUser, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('peer-numwant-zero'),
            'event' => 'started',
            'left' => 0,
        ])->assertOk();

        $response = $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('owner-numwant-zero'),
            'numwant' => 0,
        ]);

        $response->assertOk();

        $payload = $this->decodeAnnouncePayload($response);
        $this->assertSame('', $payload['peers']);
    }

    public function test_numwant_missing_uses_default_cap_of_fifty(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-numwant-default');
        $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('owner-numwant-default'),
            'event' => 'started',
            'left' => 0,
        ])->assertOk();

        for ($i = 0; $i < 75; $i++) {
            $otherUser = User::factory()->create();
            $this->announce($otherUser, $infoHashHex, [
                'peer_id' => $this->makePeerIdHex('peer-numwant-default-'.$i),
                'event' => 'started',
                'left' => 0,
            ])->assertOk();
        }

        $response = $this->announce($user, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('owner-numwant-default'),
        ]);

        $response->assertOk();

        $payload = $this->decodeAnnouncePayload($response);
        $this->assertSame(50 * 6, strlen($payload['peers']));
    }

    public function test_exact_duplicate_no_event_announce_refreshes_liveness_without_recounting_transfers(): void
    {
        $this->travelTo(now()->startOfSecond());
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-duplicate-no-event');
        $requesterPeerIdHex = $this->makePeerIdHex('peer-duplicate-owner');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $requesterPeerIdHex,
            'event' => 'started',
            'uploaded' => 123,
            'downloaded' => 456,
            'left' => 10,
            'ip' => '10.2.0.1',
        ])->assertOk();

        $this->announce($otherUser, $infoHashHex, [
            'peer_id' => $this->makePeerIdHex('peer-duplicate-other'),
            'event' => 'started',
            'left' => 0,
            'ip' => '10.2.0.2',
        ])->assertOk();

        $userTorrentBefore = UserTorrent::query()
            ->where('user_id', $user->id)
            ->where('torrent_id', $torrent->id)
            ->firstOrFail();
        $peerBefore = $torrent->peers()
            ->where('peer_id', hex2bin($requesterPeerIdHex))
            ->firstOrFail();

        config()->set('tracker.announce_min_interval_seconds', 30);
        $this->travel(29)->seconds();
        $response = $this->announce($user, $infoHashHex, [
            'compact' => 0,
            'peer_id' => $requesterPeerIdHex,
            'uploaded' => 123,
            'downloaded' => 456,
            'left' => 10,
            'ip' => '10.2.0.1',
            'numwant' => 10,
        ]);

        $response->assertOk();
        $payload = $this->decodeAnnouncePayload($response);
        $this->assertSame([], $payload['peers']);

        $peerAfter = $peerBefore->fresh();
        $this->assertNotNull($peerAfter);
        $this->assertSame(now()->toDateTimeString(), $peerAfter->last_announce_at?->toDateTimeString());
        $this->assertSame($peerBefore->uploaded, $peerAfter->uploaded);
        $this->assertSame($peerBefore->downloaded, $peerAfter->downloaded);
        $this->assertSame($peerBefore->left, $peerAfter->left);

        $userTorrentAfter = $userTorrentBefore->fresh();
        $this->assertNotNull($userTorrentAfter);
        $this->assertSame($userTorrentBefore->last_announce_at?->toDateTimeString(), $userTorrentAfter->last_announce_at?->toDateTimeString());
        $this->assertSame($userTorrentBefore->uploaded, $userTorrentAfter->uploaded);
        $this->assertSame($userTorrentBefore->downloaded, $userTorrentAfter->downloaded);
    }

    public function test_random_selection_preserves_eligible_peers_with_equal_timestamps(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-deterministic-order');
        $requesterPeerId = $this->makePeerIdHex('owner-deterministic-order');
        $firstPeerId = $this->makePeerIdHex('peer-a-deterministic-order');
        $secondPeerId = $this->makePeerIdHex('peer-b-deterministic-order');

        $this->travelTo(now()->startOfSecond());

        $this->announce($user, $infoHashHex, [
            'peer_id' => $requesterPeerId,
            'event' => 'started',
            'left' => 0,
            'ip' => '10.0.0.1',
        ])->assertOk();

        $firstUser = User::factory()->create();
        $this->announce($firstUser, $infoHashHex, [
            'peer_id' => $firstPeerId,
            'event' => 'started',
            'left' => 0,
            'ip' => '10.0.0.2',
        ])->assertOk();

        $secondUser = User::factory()->create();
        $this->announce($secondUser, $infoHashHex, [
            'peer_id' => $secondPeerId,
            'event' => 'started',
            'left' => 0,
            'ip' => '10.0.0.3',
        ])->assertOk();

        $firstResponse = $this->announce($user, $infoHashHex, [
            'peer_id' => $requesterPeerId,
            'compact' => 0,
            'numwant' => 2,
        ]);
        $secondResponse = $this->announce($user, $infoHashHex, [
            'peer_id' => $requesterPeerId,
            'uploaded' => 1,
            'compact' => 0,
            'numwant' => 2,
        ]);

        $this->travelBack();

        $firstResponse->assertOk();
        $secondResponse->assertOk();

        $firstPayload = $this->decodeAnnouncePayload($firstResponse);
        $secondPayload = $this->decodeAnnouncePayload($secondResponse);

        foreach ([$firstPayload, $secondPayload] as $payload) {
            $this->assertEqualsCanonicalizing(['10.0.0.2', '10.0.0.3'], array_column($payload['peers'], 'ip'));
        }
    }

    public function test_idle_seeder_at_minimum_receives_only_reachable_leechers(): void
    {
        config()->set('tracker.announce_min_interval_seconds', 30);
        $this->travelTo(now()->startOfSecond());
        $user = User::factory()->create();
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('idle-family');
        foreach (['10.0.0.2', '10.0.0.3', '2001:db8::1'] as $ip) {
            Peer::factory()->for($torrent)->create([
                'ip' => $ip, 'port' => 6881, 'is_seeder' => $ip === '10.0.0.3', 'last_announce_at' => now(),
            ]);
        }

        $params = ['left' => 0, 'ip' => '10.0.0.1'];
        $this->announce($user, $hash, $params + ['event' => 'started'])->assertOk();
        foreach ([30, 31, 60] as $seconds) {
            $this->travel($seconds)->seconds();
            $reply = $this->decodeAnnouncePayload($this->announce($user, $hash, $params));
            $this->assertSame(inet_pton('10.0.0.2').pack('n', 6881), $reply['peers']);
            $this->assertArrayNotHasKey('peers6', $reply);
        }
        $this->assertDatabaseMissing('security_events', ['event_type' => 'tracker.rate_limited']);
        $reply = $this->decodeAnnouncePayload($this->announce($user, $hash, [
            'ip' => '2001:db8::2', 'compact' => 1, 'left' => 0,
        ]));
        $this->assertSame('', $reply['peers']);
        $this->assertSame(inet_pton('2001:db8::1').pack('n', 6881), $reply['peers6']);
    }

    public function test_empty_paths_do_not_select_or_count_the_swarm(): void
    {
        $user = User::factory()->create();
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('empty-paths');
        $this->announce(User::factory()->create(), $hash, [
            'peer_id' => $this->makePeerIdHex('other'), 'event' => 'started', 'left' => 0,
        ])->assertOk();
        foreach ([['numwant' => 0], ['event' => 'stopped'], ['event' => 'stopped']] as $params) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $reply = $this->decodeAnnouncePayload($this->announce($user, $hash, $params));
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            $this->assertSame('', $reply['peers']);
            $this->assertSame(1, $reply['complete']);
            $this->assertSame(isset($params['event']) ? 0 : 1, $reply['incomplete']);
            foreach ($queries as $query) {
                $sql = strtolower(str_replace(['"', '`'], '', $query['query']));
                if (str_starts_with($sql, 'select') && str_contains($sql, 'from peers ')) {
                    $this->assertStringContainsString('peer_id =', $sql);
                    $this->assertStringNotContainsString('count(', $sql);
                }
            }
        }
        $this->assertSame(1, $torrent->peers()->count());
    }

    public function test_initial_peer_identity_collision_retries_once_without_double_credit(): void
    {
        $user = User::factory()->create();
        [$torrent, $hash] = $this->createTorrentWithInfoHashHex('peer-race');
        $attempts = 0;
        Peer::creating(function (Peer $peer) use (&$attempts, $torrent): void {
            if ($peer->torrent_id === $torrent->id && ++$attempts === 1) {
                throw new \Illuminate\Database\UniqueConstraintViolationException(
                    'testing', 'insert into peers', [], new \RuntimeException('peers_torrent_id_user_id_peer_id_unique')
                );
            }
        });
        $this->announce($user, $hash, ['event' => 'started', 'uploaded' => 200])->assertOk();
        $this->assertSame(2, $attempts);
        $this->assertSame(1, $torrent->peers()->count());
        $this->assertSame(200, (int) UserTorrent::query()->where('user_id', $user->id)->sole()->uploaded);
    }

    public function test_invalid_peer_id_uses_danish_translation(): void
    {
        app()->setLocale('da');
        [, $hash] = $this->createTorrentWithInfoHashHex('localized');
        $reply = $this->announce(User::factory()->create(), $hash, ['peer_id' => 'short']);
        $this->assertSame('peer_id skal være præcis 20 bytes.', $this->decodeAnnouncePayload($reply)['failure reason']);
    }

    public function test_stopped_after_completed_keeps_completion_idempotent_and_removes_peer(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-stop-after-complete');
        $peerIdHex = $this->makePeerIdHex('peer-stop-after-complete');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'left' => 10,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'stopped',
            'left' => 0,
        ])->assertOk();

        $this->assertDatabaseMissing('peers', [
            'torrent_id' => $torrent->id,
            'peer_id' => hex2bin($peerIdHex),
        ]);

        $snatch = UserTorrent::query()
            ->where('user_id', $user->id)
            ->where('torrent_id', $torrent->id)
            ->first();

        $this->assertNotNull($snatch);
        $this->assertNotNull($snatch->completed_at);

        $torrent->refresh();
        $this->assertSame(1, $torrent->completed);
    }

    public function test_stopped_removes_only_target_peer_and_preserves_user_torrent_history(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-stopped-targeted');
        $firstPeerIdHex = $this->makePeerIdHex('peer-stopped-target-1');
        $secondPeerIdHex = $this->makePeerIdHex('peer-stopped-target-2');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $firstPeerIdHex,
            'event' => 'started',
            'uploaded' => 200,
            'downloaded' => 400,
            'left' => 20,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $secondPeerIdHex,
            'event' => 'started',
            'uploaded' => 350,
            'downloaded' => 700,
            'left' => 0,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $firstPeerIdHex,
            'event' => 'stopped',
            'uploaded' => 50,
            'downloaded' => 60,
            'left' => 20,
        ])->assertOk();

        $this->assertDatabaseMissing('peers', [
            'torrent_id' => $torrent->id,
            'peer_id' => hex2bin($firstPeerIdHex),
        ]);
        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->id,
            'peer_id' => hex2bin($secondPeerIdHex),
            'is_seeder' => true,
        ]);
        $this->assertDatabaseHas('user_torrents', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'uploaded' => 350,
            'downloaded' => 700,
        ]);
    }

    public function test_mixed_lifecycle_and_duplicates_keep_counters_coherent_across_multiple_peers(): void
    {
        $leecher = User::factory()->create();
        $seeder = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-mixed-invariants');
        $leecherPeerIdHex = $this->makePeerIdHex('peer-mixed-leecher');
        $seederPeerIdHex = $this->makePeerIdHex('peer-mixed-seeder');

        $this->announce($leecher, $infoHashHex, [
            'peer_id' => $leecherPeerIdHex,
            'event' => 'started',
            'uploaded' => 100,
            'downloaded' => 200,
            'left' => 20,
            'ip' => '10.3.0.1',
        ])->assertOk();
        $this->announce($seeder, $infoHashHex, [
            'peer_id' => $seederPeerIdHex,
            'event' => 'started',
            'left' => 0,
            'ip' => '10.3.0.2',
        ])->assertOk();

        $this->announce($leecher, $infoHashHex, [
            'peer_id' => $leecherPeerIdHex,
            'uploaded' => 100,
            'downloaded' => 200,
            'left' => 20,
            'ip' => '10.3.0.1',
        ])->assertOk();

        $this->announce($leecher, $infoHashHex, [
            'peer_id' => $leecherPeerIdHex,
            'event' => 'completed',
            'uploaded' => 250,
            'downloaded' => 500,
            'left' => 0,
        ])->assertOk();
        $this->announce($leecher, $infoHashHex, [
            'peer_id' => $leecherPeerIdHex,
            'event' => 'stopped',
            'uploaded' => 249,
            'downloaded' => 499,
            'left' => 0,
        ])->assertOk();
        $this->announce($leecher, $infoHashHex, [
            'peer_id' => $leecherPeerIdHex,
            'event' => 'started',
            'left' => 0,
        ])->assertOk();
        $this->announce($leecher, $infoHashHex, [
            'peer_id' => $leecherPeerIdHex,
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();

        $torrent->refresh();
        $this->assertSame(2, $torrent->seeders);
        $this->assertSame(0, $torrent->leechers);
        $this->assertSame(1, $torrent->completed);
    }

    public function test_started_then_no_event_updates_existing_peer_state(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-started-no-event-update');
        $peerIdHex = $this->makePeerIdHex('peer-started-no-event-update');

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 10,
            'downloaded' => 20,
            'left' => 200,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'uploaded' => 30,
            'downloaded' => 40,
            'left' => 0,
        ])->assertOk();

        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->id,
            'peer_id' => hex2bin($peerIdHex),
            'uploaded' => 30,
            'downloaded' => 40,
            'left' => 0,
            'is_seeder' => true,
        ]);
    }

    public function test_uploaded_and_downloaded_are_monotonic_when_announces_send_lower_values(): void
    {
        $user = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-monotonic-traffic');
        $peerIdHex = $this->makePeerIdHex('peer-monotonic-traffic');
        $peerIdBinary = hex2bin($peerIdHex);

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'started',
            'uploaded' => 500,
            'downloaded' => 700,
            'left' => 100,
        ])->assertOk();

        $this->announce($user, $infoHashHex, [
            'peer_id' => $peerIdHex,
            'event' => 'completed',
            'uploaded' => 50,
            'downloaded' => 70,
            'left' => 0,
        ])->assertOk();

        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->id,
            'peer_id' => $peerIdBinary,
            'uploaded' => 500,
            'downloaded' => 700,
            'left' => 0,
            'is_seeder' => true,
        ]);

        $this->assertDatabaseHas('user_torrents', [
            'user_id' => $user->id,
            'torrent_id' => $torrent->id,
            'uploaded' => 500,
            'downloaded' => 700,
        ]);
    }

    public function test_lifecycle_started_completed_stopped_keeps_counters_and_completion_consistent(): void
    {
        $leecher = User::factory()->create();
        $seeder = User::factory()->create();
        [$torrent, $infoHashHex] = $this->createTorrentWithInfoHashHex('torrent-lifecycle-consistency');
        $leecherPeerIdHex = $this->makePeerIdHex('peer-lifecycle-leecher');
        $seederPeerIdHex = $this->makePeerIdHex('peer-lifecycle-seeder');

        $this->announce($leecher, $infoHashHex, [
            'peer_id' => $leecherPeerIdHex,
            'event' => 'started',
            'left' => 50,
        ])->assertOk();
        $this->announce($seeder, $infoHashHex, [
            'peer_id' => $seederPeerIdHex,
            'event' => 'started',
            'left' => 0,
        ])->assertOk();

        $this->announce($leecher, $infoHashHex, [
            'peer_id' => $leecherPeerIdHex,
            'event' => 'completed',
            'left' => 0,
        ])->assertOk();
        $this->announce($leecher, $infoHashHex, [
            'peer_id' => $leecherPeerIdHex,
            'event' => 'stopped',
            'left' => 0,
        ])->assertOk();

        $this->assertDatabaseMissing('peers', [
            'torrent_id' => $torrent->id,
            'peer_id' => hex2bin($leecherPeerIdHex),
        ]);
        $this->assertDatabaseHas('peers', [
            'torrent_id' => $torrent->id,
            'peer_id' => hex2bin($seederPeerIdHex),
            'is_seeder' => true,
        ]);

        $snatch = UserTorrent::query()
            ->where('user_id', $leecher->id)
            ->where('torrent_id', $torrent->id)
            ->first();

        $this->assertNotNull($snatch);
        $this->assertNotNull($snatch->completed_at);

        $torrent->refresh();
        $this->assertSame(1, $torrent->seeders);
        $this->assertSame(0, $torrent->leechers);
        $this->assertSame(1, $torrent->completed);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeAnnouncePayload(TestResponse $response): array
    {
        /** @var array<string, mixed> $payload */
        $payload = app(BencodeService::class)->decode((string) $response->getContent());

        return $payload;
    }

    private function setAnnounceRatioPolicy(
        float $minimum,
        bool $enabled,
        bool $freeleechBypass,
        bool $noHistoryGrace
    ): void {
        $settings = app(SiteSettingsRepository::class);
        $settings->set(RatioRulesConfig::MINIMUM_DOWNLOAD_RATIO, $minimum, 'float');
        $settings->set(RatioRulesConfig::ENFORCEMENT_ENABLED, $enabled, 'bool');
        $settings->set(RatioRulesConfig::FREELEECH_BYPASS_ENABLED, $freeleechBypass, 'bool');
        $settings->set(RatioRulesConfig::NO_HISTORY_GRACE_ENABLED, $noHistoryGrace, 'bool');
    }

    private function announce(User $user, string $infoHashHex, array $overrides = []): TestResponse
    {
        $params = array_merge([
            // Send lowercase on wire to ensure robustness; repo normalizes to uppercase.
            'info_hash' => strtolower($infoHashHex),
            'peer_id' => $this->makePeerIdHex('default-peer'),
            'port' => 6881,
            'uploaded' => 0,
            'downloaded' => 0,
            'left' => 100,
        ], $overrides);

        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        $this->withServerVariables(['REMOTE_ADDR' => $overrides['ip'] ?? '127.0.0.1']);

        return $this->get(sprintf('/announce/%s?%s', $user->ensurePasskey(), $query));
    }

    private function createTorrentWithInfoHashHex(string $seed, array $overrides = []): array
    {
        // Repo expects uppercase lookup against torrents.info_hash
        $infoHashHex = $this->makeInfoHashHex($seed);

        $torrent = Torrent::factory()->create(array_merge([
            // Schema: string(40) unique
            'info_hash' => $infoHashHex,
        ], $overrides));

        return [$torrent, $infoHashHex];
    }

    private function makePeerIdHex(string $seed): string
    {
        return bin2hex('-qB5320-'.substr(hash('sha1', $seed, true), 0, 12));
    }

    private function makeInfoHashHex(string $seed): string
    {
        return strtoupper(sha1($seed));
    }
}

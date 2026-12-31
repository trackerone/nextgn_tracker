<?php

declare(strict_types=1);

namespace Tests\Feature\Tracker;

use App\Models\Torrent;
use App\Models\User;
use App\Services\Tracker\ClientValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AnnounceClientPolicyTest extends TestCase
{
    use RefreshDatabase;

    public static function clients(): iterable
    {
        // Locally generated via the tagged client generators or their libtorrent session.
        yield 'qBittorrent 5.3.2' => ['qBittorrent', '2d7142353332302d6978214b5f51216c536c284f'];
        yield 'Transmission 4.1.5' => ['Transmission', '2d5452343135302d61696833793568316d6a7138'];
        yield 'Deluge 2.2.0' => ['Deluge', '2d4445323230732d44597468715a303057427a36'];
        yield 'rTorrent libtorrent 0.16.33' => ['rTorrent', '2d6c74313032312df84832cc93adac0095ed4514'];
        yield 'BiglyBT 4.2.0.0' => ['BiglyBT', '2d4249343230302d786a784d5841755761487a41'];
        // Wireshark sample, only the 20 peer ID bytes from stackoverflow.com/q/75269775.
        yield 'uTorrent 3.6 Windows' => ['uTorrent', '2d5554333630572dfeb5951a880adf974be9fd23'];
        yield 'binary suffix with literal percent escape' => ['rTorrent', bin2hex("-lt1021-%41\x00".str_repeat('z', 8))];
        yield 'Transmission beta' => ['Transmission', bin2hex('-TR410B-abcdefghijkl')];
        yield 'Deluge base36' => ['Deluge', bin2hex('-DE2B0b-abcdefghijkl')];
        yield 'qBittorrent minimum' => ['qBittorrent', bin2hex('-qB4400-abcdefghijkl')];
        yield 'uTorrent minimum' => ['uTorrent', bin2hex('-UT350W-abcdefghijkl')];
    }

    #[DataProvider('clients')]
    public function test_client_is_recognised_and_stored_byte_for_byte(string $name, string $hex): void
    {
        $raw = hex2bin($hex);
        $this->assertIsString($raw);
        $this->assertSame(20, strlen($raw));
        $info = app(ClientValidator::class)->validateClient($raw);
        $this->assertSame($name, $info->clientName);
        $this->assertTrue($info->isAllowed);
        $torrent = Torrent::factory()->create();
        $this->sendAnnounce($torrent, $raw)->assertDontSee('failure reason', false);
        $this->assertSame($raw, $torrent->peers()->sole()->peer_id);
    }

    public static function refused(): iterable
    {
        yield 'opaque' => ['01234567', 'qBittorrent/5.3.2'];
        yield 'product text is not an ID' => ['Deluge/a', 'Deluge/2.2.0'];
        yield 'unlisted' => ['-AZ5700-', 'Azureus/5.7.0'];
        yield 'unknown' => ['-ZZ1000-', 'qBittorrent/5.3.2'];
        yield 'old qBittorrent' => ['-qB4390-', 'qBittorrent/5.3.2'];
        yield 'old uTorrent' => ['-UT349W-', 'uTorrent/3.4.9'];
        yield 'unparseable version' => ['-qB????-', 'qBittorrent/5.3.2'];
        yield 'old user agent' => ['-qB5320-', 'qBittorrent/4.3.9'];
        yield 'banned user agent' => ['-qB5320-', 'FakeClient/1.0'];
        yield 'banned peer' => ['-TR0720-', 'Transmission/4.1.5'];
    }

    #[DataProvider('refused')]
    public function test_rejected_client_never_starts_a_session(string $prefix, string $agent): void
    {
        $torrent = Torrent::factory()->create();
        $this->withHeader('User-Agent', $agent);
        $this->sendAnnounce($torrent, $prefix.'abcdefghijkl')->assertSee(__('tracker.banned_client'), false);
        $this->assertSame(0, $torrent->peers()->count());
    }

    public function test_policy_uses_configured_allow_list_and_minimum(): void
    {
        $torrent = Torrent::factory()->create();
        config(['tracker_clients.allowed_clients' => ['~^Deluge/~']]);
        $this->sendAnnounce($torrent, '-qB5320-abcdefghijkl')->assertSee('failure reason', false);
        config(['tracker_clients.min_client_version.Deluge' => '2.3.0']);
        $this->sendAnnounce($torrent, '-DE220s-abcdefghijkl')->assertSee('failure reason', false);
        $this->assertSame(0, $torrent->peers()->count());
    }

    public function test_stopped_removes_a_peer_after_a_client_is_removed_from_the_allow_list(): void
    {
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create();
        $raw = '-qB5320-abcdefghijkl';
        $this->sendAnnounce($torrent, $raw, $user)->assertDontSee('failure reason', false);
        $this->assertSame(1, $torrent->peers()->count());
        config(['tracker_clients.allowed_clients' => ['~^Deluge/~']]);
        $this->sendAnnounce($torrent, $raw, $user, 'stopped')->assertDontSee('failure reason', false);
        $this->assertSame(0, $torrent->peers()->count());
    }

    private function sendAnnounce(Torrent $torrent, string $raw, ?User $user = null, string $event = 'started'): TestResponse
    {
        $user ??= User::factory()->create();

        return $this->get('/announce/'.$user->ensurePasskey().'?'.http_build_query([
            'info_hash' => $torrent->info_hash, 'peer_id' => $raw, 'event' => $event,
            'port' => 6881, 'uploaded' => 0, 'downloaded' => 0, 'left' => 100,
        ], '', '&', PHP_QUERY_RFC3986))->assertOk();
    }
}

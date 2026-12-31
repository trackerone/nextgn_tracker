<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Torrent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TrackerDeploymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_paused_partial_download_remains_incomplete(): void
    {
        $torrent = Torrent::factory()->create();
        $this->get($this->announceUrl($torrent, 'paused'))->assertOk()->assertDontSee('failure reason', false);
        $this->assertFalse((bool) $torrent->peers()->sole()->is_seeder);
        $this->assertSame(0, (int) $torrent->refresh()->completed);
        $this->get($this->announceUrl($torrent, 'unexpected'))->assertSee('failure reason', false);
    }

    public function test_only_configured_client_products_are_blocked(): void
    {
        config(['tracker_clients.banned_clients' => ['~^DisabledProduct(?:/|$)~i']]);
        $url = $this->announceUrl(Torrent::factory()->create(), 'started');
        $this->withHeader('User-Agent', 'DisabledProduct/2.0')->get($url)->assertSee('failure reason', false);
        $this->withHeader('User-Agent', 'BannedClient/1.0')->get($url)->assertDontSee('failure reason', false);
        $this->withHeader('User-Agent', 'OtherDisabledProduct/1.0')->get($url)->assertDontSee('failure reason', false);
    }

    public function test_deployed_image_has_a_dedicated_scheduler_role(): void
    {
        $entrypoint = (string) file_get_contents(base_path('tools/entrypoint.sh'));
        $this->assertStringContainsString('exec php artisan schedule:work', $entrypoint);
        $this->assertStringContainsString('exec frankenphp run', $entrypoint);
    }

    public function test_deployment_configs_do_not_fake_a_healthy_laravel_response(): void
    {
        $files = array_merge(glob(base_path('deploy/Caddyfile')) ?: [], glob(base_path('deploy/*/Caddyfile')) ?: []);
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertStringNotContainsString('respond @health 200', (string) file_get_contents($file));
        }
    }

    private function announceUrl(Torrent $torrent, string $event): string
    {
        return '/announce/'.User::factory()->create()->ensurePasskey().'?'.http_build_query([
            'info_hash' => $torrent->info_hash, 'peer_id' => bin2hex('-qB5320-abcdefghijkl'), 'event' => $event,
            'port' => 6881, 'uploaded' => 0, 'downloaded' => 0, 'left' => 100,
        ]);
    }
}

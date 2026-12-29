<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TrackerRateLimitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_seedbox_bursts_and_independent_protocol_limits(): void
    {
        $key = User::factory()->create()->ensurePasskey();
        for ($i = 0; $i < 120; $i++) {
            $this->get('/announce/'.$key)->assertOk();
        }
        $this->get('/scrape/'.$key.'?info_hash='.sha1('test'))->assertOk();
        $this->get('/announce/'.$key)->assertOk();
    }

    public function test_both_endpoints_encode_throttle_failures(): void
    {
        config(['tracker.announce_per_minute' => 2, 'tracker.scrape_per_minute' => 2]);
        $key = User::factory()->create()->ensurePasskey();
        foreach (['announce', 'scrape'] as $endpoint) {
            $url = '/'.$endpoint.'/'.$key.'?info_hash='.sha1('test');
            $this->get($url)->assertOk();
            $this->get($url)->assertOk();
            $this->get($url)->assertStatus(429)->assertHeader('Retry-After')
                ->assertContent('d14:failure reason17:Too many requestse');
        }
    }
}

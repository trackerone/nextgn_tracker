<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class StatelessTrackerTest extends TestCase
{
    use RefreshDatabase;

    public function test_tracker_does_not_issue_session_or_csrf_cookies(): void
    {
        $key = User::factory()->create()->ensurePasskey();
        foreach (['announce', 'scrape'] as $endpoint) {
            $this->get('/'.$endpoint.'/'.$key.'?info_hash='.sha1('test'))
                ->assertOk()->assertCookieMissing(config('session.cookie'))->assertCookieMissing('XSRF-TOKEN');
        }
    }

    public function test_lockdown_still_covers_both_stateless_routes(): void
    {
        config(['security.lockdown' => true]);
        foreach (['announce', 'scrape'] as $endpoint) {
            $this->get('/'.$endpoint.'/test')->assertStatus(503);
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Torrent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AccessControlsTest extends TestCase
{
    use RefreshDatabase;

    public function test_console_requires_a_real_active_sysop_and_audits_the_action(): void
    {
        config(['security.admin_two_factor.required' => false]);
        $actor = User::factory()->create(['role' => User::ROLE_SYSOP]);
        $member = User::factory()->create();
        $arguments = ['kind' => 'user', 'id' => $member->id, 'operation' => 'disable', '--reason' => 'Console moderation'];
        $this->artisan('tracker:access', $arguments)
            ->expectsQuestion('Sysop email', $member->email)->expectsQuestion('Password', 'password')->assertFailed();
        $this->assertFalse($member->refresh()->isDisabled());
        $this->artisan('tracker:access', $arguments)
            ->expectsQuestion('Sysop email', $actor->email)->expectsQuestion('Password', 'password')->assertSuccessful();
        $this->assertTrue($member->refresh()->isDisabled());
        $this->assertDatabaseHas('audit_logs', ['user_id' => $actor->id, 'action' => 'access.user.disable']);
    }

    public function test_sysop_can_ban_a_member_and_all_access_paths_close(): void
    {
        $sysop = User::factory()->create(['role' => User::ROLE_SYSOP]);
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create();
        $token = $user->rotateRssToken();
        $key = $user->ensurePasskey();
        $this->actingAs($sysop)->get('/admin/users')->assertOk()->assertSee('/sysop/access');
        $this->post('/sysop/access', [
            'kind' => 'user', 'id' => $user->id, 'operation' => 'ban', 'reason' => 'Confirmed moderation case',
        ])->assertRedirect();
        $this->assertTrue($user->refresh()->isBanned());
        $entry = AuditLog::query()->where('action', 'access.user.ban')->sole();
        $this->assertSame($sysop->id, $entry->user_id);
        $this->assertSame('Confirmed moderation case', $entry->metadata['reason']);
        auth()->forgetGuards();
        $this->get('/rss/'.$token)->assertNotFound();
        $this->get('/rss/'.$token.'/download/'.$torrent->id)->assertNotFound();
        foreach (['announce', 'scrape'] as $path) {
            $this->get('/'.$path.'/'.$key.'?info_hash='.$torrent->info_hash)->assertSee('failure reason', false);
        }
        foreach (['/home', '/api/me/stats', route('torrents.download', $torrent)] as $url) {
            $this->actingAs($user)->getJson($url)->assertForbidden();
        }
    }

    public function test_protected_targets_permissions_and_reason(): void
    {
        $sysop = User::factory()->create(['role' => User::ROLE_SYSOP]);
        $user = User::factory()->create();
        $fields = ['kind' => 'user', 'id' => $user->id, 'operation' => 'disable', 'reason' => 'Review required'];
        $this->actingAs($user)->post('/sysop/access', $fields)->assertForbidden();
        $this->actingAs($sysop)->post('/sysop/access', ['id' => $sysop->id] + $fields)->assertForbidden();
        $this->post('/sysop/access', ['reason' => ' '] + $fields)->assertSessionHasErrors('reason');
        $this->assertFalse($user->refresh()->isDisabled());
        $this->post('/sysop/access', $fields)->assertRedirect();
        $this->assertTrue($user->refresh()->isDisabled());
    }

    public function test_hidden_torrent_refuses_new_member_announces(): void
    {
        $torrent = Torrent::factory()->create(['is_visible' => false]);
        $user = User::factory()->create();
        $this->get('/announce/'.$user->ensurePasskey().'?'.http_build_query([
            'info_hash' => $torrent->info_hash, 'peer_id' => bin2hex('-qB5320-abcdefghijkl'), 'port' => 6881,
            'uploaded' => 0, 'downloaded' => 0, 'left' => 0,
        ]))->assertSee('failure reason', false);
        $this->assertSame(0, $torrent->peers()->count());
    }

    public function test_torrent_can_be_disabled_and_banned_independently(): void
    {
        $torrent = Torrent::factory()->create();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SYSOP]));
        foreach (['disable', 'ban', 'unban', 'enable'] as $op) {
            $this->post('/sysop/access', [
                'kind' => 'torrent', 'id' => $torrent->id, 'operation' => $op, 'reason' => 'Moderation case',
            ])->assertRedirect();
            $this->assertSame($op === 'ban', $torrent->refresh()->isBanned());
            $this->assertSame($op === 'enable', (bool) $torrent->is_visible);
            $this->assertDatabaseHas('audit_logs', ['action' => 'access.torrent.'.$op, 'target_id' => $torrent->id]);
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Invite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class InviteRevocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_revoke_an_unused_invitation_but_strangers_cannot(): void
    {
        $owner = User::factory()->create();
        $invite = Invite::factory()->create(['inviter_user_id' => $owner->id, 'uses' => 0, 'expires_at' => null]);
        $url = '/account/invites/'.$invite->id.'/revoke';
        $this->actingAs(User::factory()->create())->post($url)->assertForbidden();
        $this->actingAs($owner)->post($url)->assertRedirect();
        $this->assertTrue($invite->refresh()->isExpired());
        $this->assertDatabaseHas('audit_logs', ['action' => 'invite.revoked', 'target_id' => $invite->id]);
        auth()->logout();
        $this->assertRejected($invite);
    }

    public function test_banned_inviter_cannot_sponsor_registration(): void
    {
        $this->inactiveInviter('is_banned');
    }

    public function test_disabled_inviter_cannot_sponsor_registration(): void
    {
        $this->inactiveInviter('is_disabled');
    }

    private function inactiveInviter(string $field): void
    {
        $owner = User::factory()->create([$field => true]);
        $this->assertRejected(Invite::factory()->create([
            'inviter_user_id' => $owner->id, 'uses' => 0, 'max_uses' => 2, 'expires_at' => null,
        ]));
    }

    private function assertRejected(Invite $invite): void
    {
        $this->post('/register', [
            'name' => 'InviteCandidate', 'email' => 'candidate@example.org', 'invite_code' => $invite->code,
            'password' => 'InviteCandidate!1234', 'password_confirmation' => 'InviteCandidate!1234',
        ])->assertSessionHasErrors('invite_code');
        $this->assertSame(0, $invite->refresh()->uses);
        $this->assertDatabaseMissing('users', ['email' => 'candidate@example.org']);
    }
}

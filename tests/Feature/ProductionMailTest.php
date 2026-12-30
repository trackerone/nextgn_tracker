<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Invite;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

final class ProductionMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_log_transport_cannot_pass_production_check(): void
    {
        $this->production();
        config(['mail.default' => 'log']);
        $this->artisan('nextgn:production-check')->assertFailed();
    }

    public function test_invalid_smtp_and_sender_cannot_pass_production_check(): void
    {
        $this->production();
        $this->artisan('nextgn:production-check')->assertSuccessful();
        foreach (['mail.mailers.smtp.host' => '', 'mail.mailers.smtp.port' => 99999,
            'mail.from.address' => 'noreply@nextgn.invalid', 'mail.mailers.smtp.username' => 'unpaired'] as $key => $value) {
            $previous = config($key);
            config([$key => $value]);
            $this->artisan('nextgn:production-check')->assertFailed();
            config([$key => $previous]);
        }
    }

    public function test_registration_and_signed_notification_link_verify_the_new_account(): void
    {
        Notification::fake();
        $invite = Invite::factory()->create(['inviter_user_id' => User::factory()->create()->id, 'uses' => 0, 'max_uses' => 1]);
        $this->get('/register')->assertOk()->assertSee('invite_code');
        $this->post('/register', [
            'name' => 'MailCandidate', 'email' => 'new@example.org', 'invite_code' => $invite->code,
            'password' => 'FreshSecret!2026', 'password_confirmation' => 'FreshSecret!2026',
        ])->assertSessionHasNoErrors();
        $user = User::query()->where('email', 'new@example.org')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertFalse($user->hasVerifiedEmail());
        $notification = Notification::sent($user, VerifyEmail::class)->first();
        $this->assertInstanceOf(VerifyEmail::class, $notification);
        $link = $notification->toMail($user)->actionUrl;
        $this->get($link.'&changed=1')->assertForbidden();
        $this->get($link)->assertRedirect(route('topics.index'));
        $this->assertTrue($user->refresh()->hasVerifiedEmail());
    }

    private function production(): void
    {
        config([
            'app.env' => 'production', 'app.debug' => false, 'security.production_hardening_enabled' => true,
            'security.api.require_nonce' => true, 'security.api.allow_legacy_keys' => false,
            'security.api.allowed_time_skew_seconds' => 120, 'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.org', 'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.username' => null, 'mail.mailers.smtp.password' => null,
            'mail.mailers.smtp.url' => null, 'mail.from.address' => 'sender@example.org',
        ]);
    }
}

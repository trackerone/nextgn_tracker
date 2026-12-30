<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

final class BrowserPasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_recovery_is_neutral_throttled_and_tokens_are_single_use(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        foreach ([$user->email, 'absent@example.org', $user->email] as $email) {
            $this->post('/forgot-password', ['email' => $email])->assertRedirect('/forgot-password')
                ->assertSessionHas('status', 'If an account exists, we will send a reset link.');
        }
        $this->post('/forgot-password', ['email' => 'another@example.org'])->assertTooManyRequests();
        Notification::assertSentToTimes($user, ResetPassword::class, 1);
        $notice = Notification::sent($user, ResetPassword::class)->first();
        $this->assertInstanceOf(ResetPassword::class, $notice);
        $this->get('/reset-password/'.$notice->token)->assertOk();
        $fields = ['token' => $notice->token, 'email' => $user->email,
            'password' => 'Changed!Password2026', 'password_confirmation' => 'Changed!Password2026'];
        $this->post('/reset-password', $fields)->assertRedirect('/login');
        $this->assertTrue(Hash::check($fields['password'], $user->refresh()->password));
        $this->post('/reset-password', $fields)->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_login_links_to_recovery(): void
    {
        $this->get('/login')->assertOk()->assertSee('/forgot-password');
        $this->get('/forgot-password')->assertOk();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PasswordSessionRevocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_change_keeps_current_browser_and_invalidates_another_login(): void
    {
        $user = User::factory()->create();
        $old = $this->loginCookie($user);
        $current = $this->loginCookie($user);
        $this->resume($current);
        $response = $this->patch('/account/settings', [
            'email' => $user->email, 'current_password' => 'password',
            'password' => 'FreshSecret!2026', 'password_confirmation' => 'FreshSecret!2026',
        ])->assertSessionHasNoErrors()->assertRedirect(route('account.settings.edit'));
        $cookie = $response->getCookie((string) config('session.cookie'), false);
        $this->assertNotNull($cookie);
        $this->resume((string) $cookie->getValue());
        $this->get('/home')->assertOk();
        $this->resume($old);
        $this->get('/home')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_reset_invalidates_an_existing_api_session(): void
    {
        $user = User::factory()->create();
        $old = $this->loginCookie($user);
        $user->forceFill(['password' => 'NewPassword!2026'])->save();
        event(new PasswordReset($user));
        $this->resume($old);
        $this->withCredentials()->getJson('/api/me/stats')->assertUnauthorized();
    }

    private function loginCookie(User $user): string
    {
        auth()->forgetGuards();
        session()->flush();
        $response = $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/home');
        $cookie = $response->getCookie((string) config('session.cookie'), false);
        $this->assertNotNull($cookie);

        return (string) $cookie->getValue();
    }

    private function resume(string $cookie): void
    {
        auth()->forgetGuards();
        session()->flush();
        $this->withUnencryptedCookie((string) config('session.cookie'), $cookie);
    }
}

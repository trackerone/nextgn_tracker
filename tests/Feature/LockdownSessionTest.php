<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class LockdownSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_use_the_login_cookie_during_lockdown(): void
    {
        config(['security.lockdown' => true, 'security.admin_two_factor.required' => false]);
        $password = 'BrowserLogin!2026';
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'password' => bcrypt($password)]);
        $login = $this->post('/login', ['email' => $user->email, 'password' => $password]);
        $login->assertRedirect('/home');
        $name = (string) config('session.cookie');
        $cookie = $login->getCookie($name, false);
        $this->assertNotNull($cookie);

        // Drop in-process authentication and unsaved session data, as on a new request.
        auth()->forgetGuards();
        session()->flush();
        $this->withUnencryptedCookie($name, $cookie->getValue());
        $this->get('/home')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_lockdown_still_blocks_members_guests_and_tracker_requests(): void
    {
        $password = 'BrowserLogin!2026';
        $user = User::factory()->create(['password' => bcrypt($password)]);
        $login = $this->post('/login', ['email' => $user->email, 'password' => $password]);
        $login->assertRedirect('/home');
        $name = (string) config('session.cookie');
        $cookie = $login->getCookie($name, false);
        $this->assertNotNull($cookie);

        // Drop in-process authentication and unsaved session data, as on a new request.
        auth()->forgetGuards();
        session()->flush();
        $this->withUnencryptedCookie($name, $cookie->getValue());
        config(['security.lockdown' => true]);
        $this->get('/home')->assertStatus(503);
        $this->get('/announce/test')->assertStatus(503);
        $this->get('/scrape/test')->assertStatus(503);
        $this->withCredentials()->getJson('/api/discovery/home')->assertStatus(503);
    }
}

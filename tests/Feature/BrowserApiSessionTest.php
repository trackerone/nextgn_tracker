<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BrowserApiSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_discovery_home_accepts_the_real_login_cookie(): void
    {
        $this->getJson('/api/discovery/home')->assertUnauthorized();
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
        $this->withCredentials()->getJson('/api/discovery/home')->assertOk();
        $this->assertAuthenticatedAs($user);
    }
}

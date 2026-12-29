<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class OpaquePasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_real_login_keeps_spaces_tags_and_protocol_text(): void
    {
        $password = '  Example<custom>javascript:Secret!  ';
        $user = User::factory()->create(['password' => bcrypt($password)]);
        $this->post('/login', ['email' => $user->email, 'password' => $password])->assertRedirect('/home');
        $this->assertAuthenticatedAs($user);
    }

    public function test_legacy_hash_accepts_only_its_exact_secret(): void
    {
        $password = 'ExistingSecret!2026';
        $user = User::factory()->create(['password' => bcrypt($password)]);
        $this->post('/login', ['email' => $user->email, 'password' => ' '.$password.' '])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/login', ['email' => $user->email, 'password' => $password])->assertRedirect('/home');
        $this->assertAuthenticatedAs($user);
    }

    public function test_all_password_fields_reach_validation_byte_for_byte(): void
    {
        $secret = '  Secret<custom>!  ';
        $fields = array_fill_keys(['password', 'password_confirmation', 'current_password'], $secret);
        $this->app['router']->post('/_test/password-fields', static function () use ($fields) {
            return response()->noContent(request()->only(array_keys($fields)) === $fields ? 204 : 422);
        });
        $this->post('/_test/password-fields', $fields)->assertNoContent();
    }
}

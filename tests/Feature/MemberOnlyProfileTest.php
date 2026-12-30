<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class MemberOnlyProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_requires_login_and_remains_available_to_members(): void
    {
        $profile = User::factory()->create();
        $url = '/users/'.$profile->public_slug;
        $this->get($url)->assertRedirect(route('login'));
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->get($url)->assertOk();
    }
}

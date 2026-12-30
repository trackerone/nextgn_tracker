<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ForumHierarchyTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_moderators_admins_and_sysops_create_forums(): void
    {
        foreach ([User::ROLE_USER, User::ROLE_UPLOADER] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get('/topics')->assertDontSee('Create forum');
            $this->post('/forums', ['name' => 'Forbidden'])->assertForbidden();
        }
        foreach ([User::ROLE_MODERATOR, User::ROLE_ADMIN, User::ROLE_SYSOP] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get('/topics')->assertSee('Create forum');
            $this->post('/forums', ['name' => 'Forum '.$role])->assertRedirect();
            $this->assertDatabaseHas('forums', ['name' => 'Forum '.$role]);
        }
    }

    public function test_members_can_start_threads_in_a_forum_without_creating_forums(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MODERATOR]))
            ->post('/forums', ['name' => 'Hardware'])->assertRedirect();
        $id = DB::table('forums')->where('name', 'Hardware')->value('id');
        $url = '/forums/'.$id.'/topics';
        $this->actingAs(User::factory()->create(['email_verified_at' => null]))
            ->post($url, ['title' => 'Not yet', 'body_md' => 'Hello'])->assertForbidden();
        foreach ([User::ROLE_USER, User::ROLE_UPLOADER, User::ROLE_MODERATOR, User::ROLE_ADMIN, User::ROLE_SYSOP] as $role) {
            $member = User::factory()->create(['role' => $role]);
            $this->actingAs($member)->get('/topics')->assertSee('Hardware');
            $this->get($url.'/create')->assertOk()->assertSee('Opening post');
            $this->post($url, ['title' => 'Thread '.$role, 'body_md' => 'Opening words'])->assertRedirect();
            $this->assertDatabaseHas('topics', ['forum_id' => $id, 'user_id' => $member->id]);
        }
        $this->get('/forums/'.$id)->assertOk()->assertSee('Thread '.User::ROLE_USER);
        $this->assertSame(5, Topic::query()->count());
    }
}

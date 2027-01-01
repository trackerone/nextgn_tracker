<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Forum;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Models\UserPermissionOverride;
use App\Models\UserStat;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('creates Staff with moderator read and write and leaves General unrestricted', function (): void {
    $staff = Forum::where('name', 'Staff')->sole();
    expect($staff->min_read_role)->toBe('moderator')->and($staff->min_write_role)->toBe('moderator');
    $general = Forum::where('name', 'General')->sole();
    expect($general->min_read_role)->toBeNull()->and($general->min_write_role)->toBeNull();
    foreach (User::ROLES as $role) {
        $actor = User::factory()->create(['role' => $role]);
        $this->actingAs($actor)->get('/forums/'.$staff->id)
            ->assertStatus($actor->isStaff() ? 200 : ($role === 'newbie' ? 403 : 404));
        if ($actor->isStaff()) {
            $this->postJson('/forums/'.$staff->id.'/topics', ['title' => 'Staff '.$role, 'body_md' => 'Welcome'])->assertCreated();
        }
    }
});

it('limits a non-sysop creator to the existing access rules', function (): void {
    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->get('/topics')->assertOk()->assertDontSee('min_read_role');
    $this->post('/forums', ['name' => 'Ordinary'])->assertRedirect();
    $forum = Forum::where('name', 'Ordinary')->sole();
    expect($forum->min_read_role)->toBeNull()->and($forum->min_write_role)->toBeNull();
    foreach (['min_read_role', 'min_write_role'] as $field) {
        $this->postJson('/forums', ['name' => 'Spoof', $field => 'user'])->assertForbidden();
    }
    $this->assertDatabaseMissing('forums', ['name' => 'Spoof']);
    $this->patchJson('/forums/'.$forum->id.'/access', ['min_read_role' => 'admin'])->assertForbidden();
    $this->actingAs(User::factory()->create())->postJson('/forums/'.$forum->id.'/topics', [
        'title' => 'Normal topic', 'body_md' => 'Still available',
    ])->assertCreated();
});

it('uses account role for an uploader forum, never earned Elite or individual moderation', function (): void {
    $this->actingAs(User::factory()->create(['role' => 'sysop']))->post('/forums', [
        'name' => 'Upload team', 'min_read_role' => 'uploader', 'min_write_role' => 'uploader', 'audit_reason' => 'Team access',
    ])->assertRedirect();
    $url = '/forums/'.Forum::where('name', 'Upload team')->sole()->id;
    $elite = User::factory()->create(['role' => 'power_user']);
    UserStat::create(['user_id' => $elite->id, 'uploaded_bytes' => 112 * 1073741824, 'downloaded_bytes' => 8 * 1073741824]);
    expect($elite->userClass())->toBe('Elite');
    UserPermissionOverride::create(['user_id' => $elite->id, 'permission' => 'forum.moderate', 'allowed' => true]);
    $this->actingAs($elite)->get($url)->assertNotFound();
    foreach (['uploader', 'moderator', 'admin', 'sysop'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role]))->get($url)->assertOk();
        $this->postJson($url.'/topics', ['title' => 'Team '.$role, 'body_md' => 'Opening words'])->assertCreated();
    }
});

it('filters before pagination and hides direct reads and mutations even from the author', function (): void {
    $this->actingAs(User::factory()->create(['role' => 'sysop']))->post('/forums', [
        'name' => 'HiddenZone', 'min_read_role' => 'admin', 'min_write_role' => 'admin', 'audit_reason' => 'Private',
    ])->assertRedirect();
    $forum = Forum::where('name', 'HiddenZone')->sole();
    $user = User::factory()->create(['role' => 'moderator']);
    $topic = Topic::factory()->create(['forum_id' => $forum->id, 'user_id' => $user->id, 'title' => 'HiddenTitle', 'slug' => 'hidden-slug']);
    $post = Post::factory()->create(['topic_id' => $topic->id, 'user_id' => $user->id, 'body_md' => 'HiddenText']);
    $removed = Post::factory()->create(['topic_id' => $topic->id]);
    $removed->delete();
    Topic::factory()->count(20)->create(['forum_id' => $forum->id]);
    Topic::factory()->create(['forum_id' => Forum::where('name', 'General')->value('id'), 'title' => 'VisibleTitle']);
    $this->actingAs($user)->get('/topics')->assertOk()->assertSee('VisibleTitle')->assertDontSee('HiddenZone')
        ->assertDontSee('HiddenTitle')->assertDontSee('hidden-slug')->assertDontSee('HiddenText');
    $this->getJson('/topics')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('meta.last_page', 1)
        ->assertJsonPath('data.0.title', 'VisibleTitle')->assertDontSee('HiddenTitle')->assertDontSee('hidden-slug');
    $this->getJson('/topics?page=2')->assertJsonCount(0, 'data');
    foreach (['/forums/'.$forum->id, '/forums/'.$forum->id.'/topics/create', '/topics/hidden-slug', '/posts/'.$post->id.'/edit'] as $url) {
        $this->get($url)->assertNotFound()->assertDontSee('HiddenZone')->assertDontSee('HiddenText')->assertDontSee('HiddenTitle');
        $this->getJson($url)->assertNotFound()->assertDontSee('HiddenZone')->assertDontSee('HiddenText')->assertDontSee('HiddenTitle');
    }
    $this->postJson('/forums/'.$forum->id.'/topics', [])->assertNotFound();
    $this->postJson('/topics/'.$topic->id.'/posts', ['body_md' => 'No access'])->assertNotFound();
    $this->patchJson('/topics/'.$topic->id, ['title' => 'No access'])->assertNotFound();
    $this->deleteJson('/topics/'.$topic->id)->assertNotFound();
    foreach (['lock', 'pin'] as $action) {
        $this->postJson('/topics/'.$topic->id.'/'.$action)->assertNotFound();
    }
    $this->patchJson('/posts/'.$post->id, ['body_md' => 'No access'])->assertNotFound();
    $this->deleteJson('/posts/'.$post->id)->assertNotFound();
    $this->postJson('/posts/'.$removed->id.'/restore')->assertNotFound();
    expect($post->refresh()->body_md)->toBe('HiddenText')->and($removed->refresh()->trashed())->toBeTrue();
});

it('allows reading but requires uploader for every write, including the General shortcut', function (): void {
    $general = Forum::where('name', 'General')->sole();
    $sysop = User::factory()->create(['role' => 'sysop']);
    $reader = User::factory()->create(['role' => 'power_user']);
    $topic = Topic::factory()->create(['forum_id' => $general->id, 'user_id' => $reader->id, 'is_locked' => false]);
    $post = Post::factory()->create(['topic_id' => $topic->id, 'user_id' => $reader->id]);
    $url = '/forums/'.$general->id;
    $limits = ['min_read_role' => null, 'min_write_role' => 'uploader', 'audit_reason' => 'Upload team writes'];
    $this->actingAs($sysop)->patch($url.'/access', $limits)->assertRedirect();
    $body = ['title' => 'Test topic', 'body_md' => 'New words'];
    $this->actingAs($reader)->get($url)->assertOk()->assertDontSee('Start a topic');
    $this->get('/topics/'.$topic->slug)->assertOk()->assertDontSee('Post reply')->assertDontSee('Rename topic')->assertDontSee('Edit post');
    $this->get('/forum/new-topic')->assertForbidden();
    $this->get($url.'/topics/create')->assertForbidden();
    $this->postJson('/topics', $body)->assertForbidden();
    $this->postJson($url.'/topics', $body)->assertForbidden();
    $this->postJson('/topics/'.$topic->id.'/posts', $body)->assertForbidden();
    $this->patchJson('/topics/'.$topic->id, $body)->assertForbidden();
    $this->patchJson('/posts/'.$post->id, $body)->assertForbidden();
    $this->deleteJson('/posts/'.$post->id)->assertForbidden();
    foreach (['uploader', 'moderator', 'admin', 'sysop'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role]))->get($url)->assertOk()->assertSee('Start a topic');
        $this->postJson('/topics/'.$topic->id.'/posts', $body)->assertCreated();
    }
    $this->actingAs($sysop)->patch($url.'/access', ['min_write_role' => null] + $limits)->assertRedirect();
    $this->actingAs($reader)->postJson('/topics', $body)->assertCreated();
    expect(AuditLog::where('action', 'forum.access_changed')->count())->toBe(2);
});

it('shows all choices only to sysop and validates rank order and audit reasons', function (): void {
    $sysop = User::factory()->create(['role' => 'sysop']);
    $url = '/forums/'.Forum::where('name', 'General')->sole()->id;
    $this->actingAs($sysop);
    foreach (['/topics', $url] as $path) {
        $page = $this->get($path)->assertOk()->assertSee('No limit')->assertSee('min_read_role')->assertSee('min_write_role');
        foreach (User::ROLES as $role) {
            $page->assertSee('value="'.$role.'"', false);
        }
    }
    $limits = ['min_read_role' => 'admin', 'min_write_role' => 'user', 'audit_reason' => 'Review'];
    $this->patchJson($url.'/access', $limits)->assertUnprocessable();
    $this->postJson('/forums', ['name' => 'Bad order'] + $limits)->assertUnprocessable();
    $this->patchJson($url.'/access', ['min_read_role' => 'Elite'] + $limits)->assertUnprocessable();
    $this->patchJson($url.'/access', ['min_read_role' => null, 'audit_reason' => ' '] + $limits)->assertUnprocessable();
    $this->from('/topics')->post('/forums', ['access_form' => 'create', 'name' => 'Keep limits', 'min_read_role' => 'uploader', 'min_write_role' => 'admin'])
        ->assertSessionHasErrors('audit_reason');
    $this->get('/topics')->assertSee('value="uploader" selected', false)->assertSee('value="admin" selected', false);
    $this->postJson('/forums', ['name' => 'No reason', 'min_write_role' => 'user'])->assertUnprocessable();
    $this->post('/forums', ['name' => 'Private', 'min_read_role' => 'admin', 'min_write_role' => 'sysop'] + $limits)->assertRedirect();
    expect(AuditLog::where('action', 'forum.access_changed')->sole()->metadata['audit_reason'])->toBe('Review');
});

it('applies access denials and role changes on the next request', function (): void {
    $staff = Forum::where('name', 'Staff')->sole();
    $actor = User::factory()->create(['role' => 'moderator']);
    $url = '/forums/'.$staff->id;
    $this->actingAs($actor)->get($url)->assertOk();
    $deny = UserPermissionOverride::create(['user_id' => $actor->id, 'permission' => 'forum.access', 'allowed' => false]);
    $this->get($url)->assertForbidden();
    $deny->delete();
    $actor->forceFill(['role' => 'uploader'])->save();
    $this->get($url)->assertNotFound();
});

it('stops before schema changes when Staff already exists', function (): void {
    $migration = require database_path('migrations/2027_01_01_000004_add_forum_access.php');
    $staff = Forum::where('name', 'Staff')->sole();
    $staff->forceFill(['min_read_role' => null, 'min_write_role' => null])->save();
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Staff');
    expect($staff->refresh()->min_read_role)->toBeNull()->and($staff->min_write_role)->toBeNull();
});

it('hides General shortcuts and legacy topics with no forum when General is restricted', function (): void {
    $general = Forum::where('name', 'General')->sole();
    $legacy = Topic::factory()->create(['forum_id' => null, 'title' => 'Legacy confidential']);
    $this->actingAs(User::factory()->create(['role' => 'sysop']))->patch('/forums/'.$general->id.'/access', [
        'min_read_role' => 'admin', 'min_write_role' => 'admin', 'audit_reason' => 'Review',
    ])->assertRedirect();
    $this->actingAs(User::factory()->create())->getJson('/topics')->assertOk()->assertJsonPath('meta.total', 0);
    $this->get('/topics/'.$legacy->slug)->assertNotFound();
    $this->get('/forum/new-topic')->assertNotFound();
    $this->postJson('/topics', ['title' => 'Attempt', 'body_md' => 'Unexpected'])->assertNotFound();
});

it('enforces explicit forum permissions even when rank is sufficient', function (): void {
    $forum = Forum::where('name', 'Staff')->sole();
    $actor = User::factory()->create(['role' => 'moderator']);
    UserPermissionOverride::create(['user_id' => $actor->id, 'permission' => 'forum.post', 'allowed' => false]);
    $url = '/forums/'.$forum->id;
    $this->actingAs($actor)->get($url)->assertOk()->assertDontSee('Start a topic');
    $this->postJson($url.'/topics', ['title' => 'No access', 'body_md' => 'No access'])->assertForbidden();
    $newbie = User::factory()->create(['role' => 'newbie']);
    UserPermissionOverride::create(['user_id' => $newbie->id, 'permission' => 'forum.access', 'allowed' => true]);
    $this->actingAs($newbie)->get('/topics')->assertOk()->assertDontSee('href="'.$url.'"', false);
    $this->get($url)->assertNotFound();
});

it('allows delegated creation only without limits', function (): void {
    $creator = User::factory()->create(['role' => 'moderator']);
    UserPermissionOverride::create(['user_id' => $creator->id, 'permission' => 'forum.create', 'allowed' => true]);
    $this->actingAs($creator)->post('/forums', ['name' => 'Community'])->assertRedirect();
    $this->assertDatabaseHas('forums', ['name' => 'Community', 'min_read_role' => null, 'min_write_role' => null]);
    $this->postJson('/forums', ['name' => 'Spoof', 'min_read_role' => 'sysop', 'min_write_role' => 'sysop'])->assertForbidden();
});

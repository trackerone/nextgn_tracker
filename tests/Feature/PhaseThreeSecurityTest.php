<?php

declare(strict_types=1);

use App\Models\Conversation;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Models\UserPermissionOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('protects sysop and unattributed denials from admin writes', function (bool $legacy, string $state): void {
    $target = User::factory()->create();
    $sysop = User::factory()->create(['role' => 'sysop']);
    $url = route('admin.users.permission.update', $target);
    $input = ['feature' => 'forum', 'audit_reason' => 'Review'];
    if ($legacy) {
        UserPermissionOverride::create(['user_id' => $target->id, 'permission' => 'forum.access', 'allowed' => false]);
    } else {
        $this->actingAs($sysop)->post($url, ['state' => 'deny'] + $input)->assertRedirect();
    }
    $this->actingAs(User::factory()->create(['role' => 'admin']))->post($url, ['state' => $state] + $input)->assertForbidden();
    $row = UserPermissionOverride::sole();
    expect($row->allowed)->toBeFalse()->and($row->set_by_user_id)->toBe($legacy ? null : $sysop->id);
    $this->actingAs($sysop)->post($url, ['state' => 'inherit'] + $input)->assertRedirect();
    expect(UserPermissionOverride::count())->toBe(0);
})->with([true, false])->with(['allow', 'inherit', 'deny']);

it('limits post author fields', function (string $operation): void {
    $user = User::factory()->create(['role' => 'moderator']);
    $topic = Topic::factory()->create(['user_id' => $user->id, 'is_locked' => false]);
    $post = Post::factory()->create(['topic_id' => $topic->id, 'user_id' => $user->id]);
    $this->actingAs($user);
    $body = ['body_md' => 'Public reply'];
    if ($operation === 'restore') {
        $post->delete();
    }
    $response = match ($operation) {
        'update' => $this->patchJson(route('posts.update', $post), $body),
        'restore' => $this->postJson(route('posts.restore', $post)),
        'store' => $this->postJson(route('topics.posts.store', $topic->id), $body),
        'show' => $this->getJson(route('topics.show', $topic->slug)),
        'topic' => $this->postJson('/topics', ['title' => 'Test conversation'] + $body),
    };
    $response->assertSuccessful()->assertDontSee($user->email);
    foreach (match ($operation) {
        'show' => ['topic.author', 'posts.data.0.author'],
        'topic' => ['author', 'posts.0.author'],
        default => ['author'],
    } as $path) {
        expect(array_keys($response->json($path)))->toEqualCanonicalizing(['id', 'name', 'public_slug']);
    }
})->with(['update', 'restore', 'store', 'show', 'topic']);

it('requires moderation for locked posts', function (string $operation): void {
    $owner = User::factory()->create();
    $topic = Topic::factory()->create(['is_locked' => true]);
    $post = Post::factory()->create(['topic_id' => $topic->id, 'user_id' => $owner->id]);
    $call = fn () => $operation === 'delete'
        ? $this->deleteJson(route('posts.destroy', $post))
        : $this->patchJson(route('posts.update', $post), ['body_md' => 'Updated reply']);
    $this->actingAs($owner);
    $call()->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'moderator']));
    $call()->assertSuccessful();
})->with(['update', 'delete']);

it('removes the demo endpoint', function (): void {
    $this->actingAs(User::factory()->create(['role' => 'moderator']))->get('/mod')->assertNotFound();
});

it('checks the recipient on both PM paths', function (bool $reply): void {
    $sender = User::factory()->create();
    $recipient = User::factory()->create();
    $this->actingAs($sender);
    $input = ['recipient_id' => $recipient->id, 'body_md' => 'Test message'];
    if ($reply) {
        $this->postJson('/pm', $input)->assertCreated();
    }
    UserPermissionOverride::create(['user_id' => $recipient->id, 'permission' => 'messages.access', 'allowed' => false]);
    $this->postJson($reply ? route('pm.messages.store', Conversation::sole()) : '/pm', $input)->assertForbidden();
    $this->assertDatabaseCount('messages', $reply ? 1 : 0);
})->with([true, false]);

it('allows only replies to staff contact for newbies and respects explicit denial', function (): void {
    $staff = User::factory()->create(['role' => 'moderator']);
    $new = User::factory()->create(['role' => 'newbie']);
    $body = ['body_md' => 'Staff contact'];
    $input = ['recipient_id' => $new->id] + $body;
    $this->actingAs($staff)->postJson('/pm', $input)->assertCreated();
    $chat = Conversation::sole();
    $this->actingAs($new)->getJson(route('pm.show', $chat))->assertOk();
    $this->get('/pm')->assertOk()->assertSee('Staff contact')->assertDontSee('New message');
    $this->postJson(route('pm.messages.store', $chat), $body)->assertCreated();
    $this->get('/pm/create')->assertForbidden();
    $this->postJson('/pm', ['recipient_id' => $staff->id] + $body)->assertForbidden();
    $this->actingAs(User::factory()->create())->postJson('/pm', $input)->assertForbidden();
    UserPermissionOverride::create(['user_id' => $new->id, 'permission' => 'messages.access', 'allowed' => false]);
    $this->actingAs($new)->getJson(route('pm.show', $chat))->assertForbidden();
    $this->postJson(route('pm.messages.store', $chat), $body)->assertForbidden();
    $this->actingAs($staff)->postJson('/pm', $input)->assertForbidden();
});

it('does not open earlier unrelated conversations to a demoted newbie', function (): void {
    $member = User::factory()->create();
    $peer = User::factory()->create();
    $staff = User::factory()->create(['role' => 'admin']);
    $this->actingAs($peer)->postJson('/pm', ['recipient_id' => $member->id, 'body_md' => 'Earlier message'])->assertCreated();
    $old = Conversation::sole();
    $member->forceFill(['role' => 'newbie'])->save();
    $this->actingAs($staff)->postJson('/pm', ['recipient_id' => $member->id, 'body_md' => 'Staff only'])->assertCreated();
    $this->actingAs($member)->getJson('/pm')->assertOk()->assertJsonCount(1)->assertDontSee('Earlier message');
    $this->getJson(route('pm.show', $old))->assertForbidden();
    $this->postJson(route('pm.messages.store', $old), ['body_md' => 'No access'])->assertForbidden();
    $staff->forceFill(['role' => 'user'])->save();
    $this->getJson('/pm')->assertForbidden();
});

it('does not let a member initiate a conversation with a newbie', function (): void {
    $new = User::factory()->create(['role' => 'newbie']);
    $this->actingAs(User::factory()->create())->post('/pm', [
        'recipient_slug' => $new->public_slug, 'body_md' => 'Not staff',
    ])->assertForbidden();
    $this->assertDatabaseCount('conversations', 0);
});

it('persists denial ownership across later role changes', function (): void {
    $actor = User::factory()->create(['role' => 'sysop']);
    $admin = User::factory()->create(['role' => 'admin']);
    $member = User::factory()->create();
    $url = route('admin.users.permission.update', $member);
    $input = ['feature' => 'messages', 'audit_reason' => 'Review'];
    $this->actingAs($actor)->post($url, ['state' => 'deny'] + $input)->assertRedirect();
    $actor->forceFill(['role' => 'user'])->save();
    $this->actingAs($admin)->post($url, ['state' => 'inherit'] + $input)->assertForbidden();
    $this->get(route('users.show', $member->publicProfileRouteKey()))->assertOk()->assertDontSee('value="messages"', false);
});

it('checks staff recipient permissions on newbie replies', function (): void {
    $staff = User::factory()->create(['role' => 'moderator']);
    $new = User::factory()->create(['role' => 'newbie']);
    $this->actingAs($staff)->post('/pm', [
        'recipient_slug' => $new->public_slug, 'body_md' => 'Contact',
    ])->assertRedirect();
    $chat = Conversation::sole();
    UserPermissionOverride::create(['user_id' => $staff->id, 'permission' => 'messages.access', 'allowed' => false]);
    $this->actingAs($new)->post(route('pm.messages.store', $chat), ['body_md' => 'Blocked reply'])->assertForbidden();
    $this->assertDatabaseCount('messages', 1);
});

it('keeps new thread and list authors public only', function (): void {
    $owner = User::factory()->create();
    $this->actingAs($owner)->postJson('/topics', ['title' => 'New topic', 'body_md' => 'First post'])->assertCreated();
    $list = $this->getJson('/topics')->assertOk();
    foreach (['data.0.author', 'data.0.latest_post.author'] as $path) {
        expect(array_keys($list->json($path)))->toEqualCanonicalizing(['id', 'name', 'public_slug']);
    }
});

it('requires forum.moderate to rename a locked topic even for its author', function (): void {
    $owner = User::factory()->create();
    $topic = Topic::factory()->create(['user_id' => $owner->id, 'is_locked' => true, 'title' => 'Original title']);
    $url = route('topics.update', $topic->id);
    $show = route('topics.show', $topic->slug);
    $change = ['title' => 'Updated title'];

    $this->actingAs($owner)->patchJson($url, $change)->assertForbidden();
    $this->patch($url, $change)->assertForbidden();
    expect($topic->refresh()->title)->toBe('Original title');
    $this->get($show)->assertOk()->assertDontSee('Rename topic');

    UserPermissionOverride::create(['user_id' => $owner->id, 'permission' => 'forum.moderate', 'allowed' => true]);
    $this->get($show)->assertOk()->assertSee('Rename topic');
    $this->patchJson($url, $change)->assertOk();
    expect($topic->refresh()->title)->toBe('Updated title')->and($topic->is_locked)->toBeTrue();
});

it('keeps newbie messages reply-only with an explicit Allow', function (): void {
    $newbie = User::factory()->create(['role' => 'newbie']);
    $staff = User::factory()->create(['role' => 'moderator']);
    $other = User::factory()->create(['role' => 'admin']);
    $override = UserPermissionOverride::create(['user_id' => $newbie->id, 'permission' => 'messages.access', 'allowed' => true]);
    $body = ['body_md' => 'Private message'];
    $this->actingAs($newbie)->get('/pm/create')->assertForbidden();
    $this->postJson('/pm', ['recipient_id' => $staff->id] + $body)->assertForbidden();
    $this->assertDatabaseCount('conversations', 0);

    $this->actingAs($staff)->postJson('/pm', ['recipient_id' => $newbie->id] + $body)->assertCreated();
    $url = route('pm.messages.store', Conversation::sole());
    $this->actingAs($newbie)->postJson($url, $body)->assertCreated();
    $this->post('/pm', ['recipient_slug' => $other->public_slug] + $body)->assertForbidden();
    $this->assertDatabaseCount('conversations', 1);
    $override->update(['allowed' => false]);
    $this->postJson($url, $body)->assertForbidden();
    $this->assertDatabaseCount('messages', 2);
});

it('explains the newbie message restriction to sysop', function (): void {
    $newbie = User::factory()->create(['role' => 'newbie']);
    $this->actingAs(User::factory()->create(['role' => 'sysop']))
        ->get(route('sysop.permissions.index'))->assertOk()
        ->assertSee('Reply only, even when enabled.')
        ->assertSee('Allow does not let newbies start conversations')
        ->assertSee('Deny also blocks staff messages and replies');
    $this->get(route('admin.users.index', ['user' => $newbie->id]))->assertOk()
        ->assertSee('Allow does not let newbies start conversations')
        ->assertSee('Deny also blocks staff messages and replies');
});

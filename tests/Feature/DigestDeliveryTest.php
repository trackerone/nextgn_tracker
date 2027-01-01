<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\User;
use App\Notifications\PrivateMessageDigestNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

final class DigestDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_frequencies_are_registered_once_in_the_running_application(): void
    {
        // Bootstrap Artisan's starting callbacks, as the production scheduler does.
        $this->artisan('schedule:list')->expectsOutputToContain('pm:digest daily')
            ->expectsOutputToContain('pm:digest weekly')->assertSuccessful();
        $events = collect(app(Schedule::class)->events());
        foreach (['daily' => '0 7 * * *', 'weekly' => '30 7 * * 1'] as $frequency => $expression) {
            $matching = $events->filter(static fn ($event): bool => str_contains((string) $event->command, 'pm:digest '.$frequency));
            $this->assertCount(1, $matching);
            $this->assertSame($expression, $matching->sole()->expression);
        }
    }

    public function test_digest_skips_inactive_recipients(): void
    {
        Notification::fake();
        $this->unread(['is_banned' => true]);
        $this->unread(['is_disabled' => true]);
        $this->artisan('pm:digest daily')->assertSuccessful();
        Notification::assertNothingSent();
    }

    public function test_denied_recipient_gets_no_digest_even_for_earlier_messages(): void
    {
        Notification::fake();
        $recipient = $this->unread();
        $this->denyMessages($recipient);
        $this->artisan('pm:digest daily')->assertSuccessful();
        Notification::assertNothingSent();
    }

    public function test_queued_message_previews_recheck_access_at_delivery(): void
    {
        $recipient = $this->unread();
        $message = \App\Models\Message::sole();
        $digest = new PrivateMessageDigestNotification(collect([$message]), 'daily');
        $notice = new \App\Notifications\NewPrivateMessageNotification($message);
        $this->assertTrue($digest->shouldSend($recipient, 'mail'));
        $this->assertTrue($notice->shouldSend($recipient, 'database'));
        $this->denyMessages($recipient);
        $this->assertFalse($digest->shouldSend($recipient, 'mail'));
        $this->assertFalse($notice->shouldSend($recipient, 'database'));
    }

    private function denyMessages(User $recipient): void
    {
        \App\Models\UserPermissionOverride::create([
            'user_id' => $recipient->id, 'permission' => 'messages.access', 'allowed' => false,
        ]);
    }

    public function test_retries_and_overlapping_frequencies_do_not_repeat_a_message(): void
    {
        Notification::fake();
        $user = $this->unread();
        foreach (['daily', 'daily', 'weekly'] as $frequency) {
            $this->artisan('pm:digest '.$frequency)->assertSuccessful();
        }
        Notification::assertSentToTimes($user, PrivateMessageDigestNotification::class, 1);
    }

    public function test_unread_message_scans_are_bounded(): void
    {
        Notification::fake();
        $this->unread();
        DB::enableQueryLog();
        $this->artisan('pm:digest weekly')->assertSuccessful();
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(static fn (string $sql): bool => str_contains($sql, 'messages') && str_starts_with($sql, 'select'));
        DB::disableQueryLog();
        $this->assertNotEmpty($queries);
        foreach ($queries as $sql) {
            $this->assertStringContainsString('limit ', strtolower($sql));
        }
    }

    /** @param array<string, bool> $state */
    private function unread(array $state = []): User
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create($state);
        $conversation = Conversation::query()->create(['user_a_id' => $sender->id, 'user_b_id' => $recipient->id, 'last_message_at' => now()]);
        $conversation->messages()->create(['sender_id' => $sender->id, 'body_md' => 'Test', 'body_html' => 'Test']);

        return $recipient;
    }
}

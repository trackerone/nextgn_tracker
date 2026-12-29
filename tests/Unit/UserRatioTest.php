<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\User;
use App\Models\UserStat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserRatioTest extends TestCase
{
    use RefreshDatabase;

    public function test_ratio_returns_null_when_no_downloads(): void
    {
        $user = User::factory()->create();

        $this->assertNull($user->ratio());
        $this->assertSame('User', $user->userClass());
    }

    public function test_ratio_calculates_uploaded_to_downloaded(): void
    {
        $user = User::factory()->create();

        UserStat::query()->updateOrCreate(['user_id' => $user->id], [
            'uploaded_bytes' => 1_000,
            'downloaded_bytes' => 500,
        ]);

        $this->assertSame(1_000, $user->totalUploaded());
        $this->assertSame(500, $user->totalDownloaded());
        $this->assertEquals(2.0, $user->ratio());
    }

    public function test_user_class_follows_ratio_thresholds(): void
    {
        $user = User::factory()->create();

        UserStat::query()->updateOrCreate(['user_id' => $user->id], [
            'uploaded_bytes' => 100,
            'downloaded_bytes' => 400,
        ]);

        $this->assertSame('Leech', $user->userClass());

        UserStat::query()->updateOrCreate(['user_id' => $user->id], [
            'uploaded_bytes' => 400,
            'downloaded_bytes' => 500,
        ]);
        $this->assertSame('User', $user->userClass());

        UserStat::query()->updateOrCreate(['user_id' => $user->id], [
            'uploaded_bytes' => 800,
            'downloaded_bytes' => 1_000,
        ]);
        $this->assertSame('Power User', $user->userClass());

        UserStat::query()->updateOrCreate(['user_id' => $user->id], [
            'uploaded_bytes' => 1_500,
            'downloaded_bytes' => 1_000,
        ]);
        $this->assertSame('Elite', $user->userClass());
    }

    public function test_staff_accounts_still_have_an_independent_earned_member_class(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_ADMIN,
        ]);

        $this->assertSame('User', $user->userClass());
        $this->assertTrue($user->isStaff());
        $this->assertSame('Admin', $user->headerClassLabel());
    }
}

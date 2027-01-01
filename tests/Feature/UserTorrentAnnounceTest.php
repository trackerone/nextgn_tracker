<?php

declare(strict_types=1);

use App\Models\Torrent;
use App\Models\User;
use App\Models\UserTorrent;
use App\Services\UserTorrentService;
use Illuminate\Support\Facades\DB;

it('initializes the counters without a second write and skips duplicate inserts on repeat announces', function () {
    $user = User::factory()->create();
    $torrent = Torrent::factory()->create();
    $service = app(UserTorrentService::class);
    $at = now()->startOfSecond();
    DB::enableQueryLog();
    $first = DB::transaction(fn () => $service->updateFromAnnounce($user, $torrent, 42, 84, 'started', $at));
    $initial = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'user_torrents'));
    DB::flushQueryLog();
    $second = DB::transaction(fn () => $service->updateFromAnnounce($user, $torrent, 9, 100, 'completed', $at->copy()->addMinute()));
    $repeat = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'user_torrents'));
    DB::disableQueryLog();
    expect($first->is($second))->toBeTrue()
        ->and($second->uploaded)->toBe(42)
        ->and($second->downloaded)->toBe(100)
        ->and($second->wasChanged('completed_at'))->toBeTrue()
        ->and($initial->count())->toBeLessThanOrEqual(2)
        ->and($repeat->contains(fn ($sql) => str_starts_with(strtolower($sql), 'insert')))->toBeFalse();
});

it('signals exactly one first completion even when the first event completes the torrent', function () {
    $user = User::factory()->create();
    $torrent = Torrent::factory()->create();
    $service = app(UserTorrentService::class);
    $at = now()->startOfSecond();
    foreach ([0, 60] as $seconds) {
        $row = DB::transaction(fn () => $service->updateFromAnnounce($user, $torrent, 1024, 512, 'completed', $at->copy()->addSeconds($seconds)));
        expect($row->wasChanged('completed_at'))->toBe($seconds === 0)
            ->and($row->completed_at->equalTo($at))->toBeTrue();
    }
    expect(UserTorrent::count())->toBe(1);
});

<?php

declare(strict_types=1);

use App\Models\SecurityEvent;
use App\Models\Torrent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('logs invalid passkey events during announce attempts', function (): void {
    $this->get('/announce/invalid-passkey?peer_id=%FF%00&info_hash=%FE')->assertOk();

    expect(SecurityEvent::where('event_type', 'tracker.invalid_passkey')->sole()->context)->toBe([]);
});

it('logs banned clients attempting to announce', function (): void {
    $user = User::factory()->create();

    Torrent::factory()->create();

    $query = http_build_query([
        'info_hash' => str_repeat('a', 20),
        'peer_id' => '-qB5320-bbbbbbbbbbbb',
        'port' => 6881,
        'uploaded' => 0,
        'downloaded' => 0,
        'left' => 1,
    ]);

    $this->withHeader('User-Agent', 'FakeClient/1.0')
        ->get('/announce/'.$user->passkey.'?'.$query)
        ->assertOk();

    expect(SecurityEvent::where('event_type', 'tracker.client_banned')->sole()->context)->toBe([]);
});

it('logs rate limit violations for repeated announces', function (): void {
    $user = User::factory()->create();

    Torrent::factory()->create([
        'info_hash' => strtolower(bin2hex(str_repeat('a', 20))),
    ]);

    $query = http_build_query([
        'info_hash' => str_repeat('a', 20),
        'peer_id' => '-qB5320-bbbbbbbbbbbb',
        'port' => 6881,
        'uploaded' => 0,
        'downloaded' => 0,
        'left' => 1,
    ]);

    $this->get('/announce/'.$user->passkey.'?'.$query)->assertOk();
    $this->get('/announce/'.$user->passkey.'?'.$query)->assertOk();

    expect(SecurityEvent::where('event_type', 'tracker.rate_limited')->count())->toBe(1);
});

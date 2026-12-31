<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Torrent;
use App\Models\User;
use App\Services\BencodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScrapeTest extends TestCase
{
    use RefreshDatabase;

    public function test_torrent_stores_canonical_info_hash(): void
    {
        $hash = str_repeat('aB', 20);
        $torrent = Torrent::factory()->create(['info_hash' => $hash]);
        $this->assertSame(strtoupper($hash), $torrent->refresh()->info_hash);
    }

    public function test_scrape_uses_one_canonical_info_hash_binding(): void
    {
        $key = User::factory()->create()->ensurePasskey();
        $hash = str_repeat('ab', 20);
        DB::enableQueryLog();
        $this->get('/scrape/'.$key.'?info_hash='.$hash.'&info_hash='.strtoupper($hash))->assertOk();
        $bindings = collect(DB::getQueryLog())->pluck('bindings')->flatten()->all();
        DB::disableQueryLog();
        $this->assertNotContains($hash, $bindings);
        $this->assertSame(1, count(array_keys($bindings, strtoupper($hash), true)));
    }

    public function test_scrape_sorts_binary_keys_and_preserves_numeric_looking_hashes(): void
    {
        $key = User::factory()->create()->ensurePasskey();
        $hashes = [
            str_repeat("\0", 20),
            '-9223372036854775808',
            '-1000000000000000000',
            '00000000000000000001',
            '12345678901234567890',
            str_repeat("\xff", 20),
        ];
        $query = implode('&', array_map(static fn (string $hash): string => 'info_hash='.rawurlencode($hash), $hashes));
        $response = $this->get('/scrape/'.$key.'?'.$query.'&info_hash='.bin2hex($hashes[1]))->assertOk();

        $expected = 'd5:filesd';
        foreach ([0, 2, 1, 3, 4, 5] as $index) {
            $expected .= '20:'.$hashes[$index].'d8:completei0e10:downloadedi0e10:incompletei0ee';
        }
        $response->assertHeader('Content-Type', 'application/octet-stream');
        $response->assertContent($expected.'ee');
        $codec = app(BencodeService::class);
        $this->assertSame($expected.'ee', $codec->encode($codec->decode($expected.'ee')));
    }

    public function test_empty_scrape_files_is_a_dictionary(): void
    {
        $this->get('/scrape/'.User::factory()->create()->ensurePasskey())
            ->assertOk()->assertContent('d5:filesdee');
    }

    public function test_hex_and_raw_requests_return_identical_binary_keys(): void
    {
        $key = User::factory()->create()->ensurePasskey();
        $raw = "\x00\xff".str_repeat('x', 17)."\x20";
        foreach ([bin2hex($raw), rawurlencode($raw)] as $hash) {
            $this->get('/scrape/'.$key.'?info_hash='.$hash)->assertOk()
                ->assertContent('d5:filesd20:'.$raw.'d8:completei0e10:downloadedi0e10:incompletei0eeee');
        }
    }

    public function test_single_info_hash_returns_expected_stats_with_valid_passkey(): void
    {
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create([
            'seeders' => 12,
            'leechers' => 4,
            'completed' => 123,
        ]);

        $binaryHash = hex2bin($torrent->info_hash);
        $this->assertIsString($binaryHash);

        $response = $this->get('/scrape/'.$user->ensurePasskey().'?info_hash='.urlencode($binaryHash));

        $response->assertOk();

        $expected = [
            'files' => [
                $binaryHash => [
                    'complete' => $torrent->seeders,
                    'incomplete' => $torrent->leechers,
                    'downloaded' => $torrent->completed,
                ],
            ],
        ];

        $this->assertSame(
            app(BencodeService::class)->encode($expected),
            $response->getContent(),
        );
    }

    public function test_multiple_info_hashes_are_returned_in_response(): void
    {
        $user = User::factory()->create();
        $first = Torrent::factory()->create([
            'seeders' => 5,
            'leechers' => 1,
            'completed' => 10,
        ]);
        $second = Torrent::factory()->create([
            'seeders' => 20,
            'leechers' => 8,
            'completed' => 55,
        ]);

        $firstBinary = hex2bin($first->info_hash);
        $secondBinary = hex2bin($second->info_hash);
        $this->assertIsString($firstBinary);
        $this->assertIsString($secondBinary);

        $query = 'info_hash='.rawurlencode($firstBinary).'&info_hash='.rawurlencode($secondBinary);

        $response = $this->get('/scrape/'.$user->ensurePasskey().'?'.$query);

        $response->assertOk();

        $expected = [
            'files' => [
                $firstBinary => [
                    'complete' => $first->seeders,
                    'incomplete' => $first->leechers,
                    'downloaded' => $first->completed,
                ],
                $secondBinary => [
                    'complete' => $second->seeders,
                    'incomplete' => $second->leechers,
                    'downloaded' => $second->completed,
                ],
            ],
        ];

        $this->assertSame(
            app(BencodeService::class)->encode($expected),
            $response->getContent(),
        );
    }

    public function test_unknown_info_hash_returns_zeroed_stats(): void
    {
        $user = User::factory()->create();
        $unknown = strtoupper(bin2hex(random_bytes(20)));
        $binary = hex2bin($unknown);
        $this->assertIsString($binary);
        $encoded = urlencode($binary);
        $requestedBinary = urldecode($encoded);

        $response = $this->get('/scrape/'.$user->ensurePasskey().'?info_hash='.$encoded);

        $response->assertOk();

        $expected = [
            'files' => [
                $requestedBinary => [
                    'complete' => 0,
                    'incomplete' => 0,
                    'downloaded' => 0,
                ],
            ],
        ];

        $this->assertSame(
            app(BencodeService::class)->encode($expected),
            $response->getContent(),
        );
    }

    public function test_pending_torrent_scrape_returns_zero_stats_for_regular_user(): void
    {
        $user = User::factory()->create();
        $torrent = Torrent::factory()->unapproved()->create([
            'seeders' => 9,
            'leechers' => 5,
            'completed' => 42,
        ]);

        $payload = $this->scrapePayload($user, $torrent);

        $this->assertSame([
            'complete' => 0,
            'downloaded' => 0,
            'incomplete' => 0,
        ], $payload['files'][(string) hex2bin($torrent->info_hash)] ?? null);
    }

    public function test_banned_torrent_scrape_returns_zero_stats_for_regular_user(): void
    {
        $user = User::factory()->create();
        $torrent = Torrent::factory()->banned()->create([
            'seeders' => 9,
            'leechers' => 5,
            'completed' => 42,
        ]);

        $payload = $this->scrapePayload($user, $torrent);

        $this->assertSame([
            'complete' => 0,
            'downloaded' => 0,
            'incomplete' => 0,
        ], $payload['files'][(string) hex2bin($torrent->info_hash)] ?? null);
    }

    public function test_rejected_and_soft_deleted_torrent_scrapes_return_zero_stats_for_regular_user(): void
    {
        $user = User::factory()->create();
        $rejected = Torrent::factory()->rejected()->create([
            'seeders' => 9,
            'leechers' => 5,
            'completed' => 42,
        ]);
        $softDeleted = Torrent::factory()->softDeleted()->create([
            'seeders' => 7,
            'leechers' => 3,
            'completed' => 21,
        ]);

        $rejectedPayload = $this->scrapePayload($user, $rejected);
        $softDeletedPayload = $this->scrapePayload($user, $softDeleted);

        $this->assertSame([
            'complete' => 0,
            'downloaded' => 0,
            'incomplete' => 0,
        ], $rejectedPayload['files'][(string) hex2bin($rejected->info_hash)] ?? null);
        $this->assertSame([
            'complete' => 0,
            'downloaded' => 0,
            'incomplete' => 0,
        ], $softDeletedPayload['files'][(string) hex2bin($softDeleted->info_hash)] ?? null);
    }

    public function test_hidden_torrent_scrape_returns_zero_stats_for_regular_user(): void
    {
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create([
            'is_visible' => false,
            'seeders' => 9,
            'leechers' => 5,
            'completed' => 42,
        ]);

        $payload = $this->scrapePayload($user, $torrent);

        $this->assertSame([
            'complete' => 0,
            'downloaded' => 0,
            'incomplete' => 0,
        ], $payload['files'][(string) hex2bin($torrent->info_hash)] ?? null);
    }

    public function test_staff_can_scrape_non_public_torrent_stats(): void
    {
        $staff = User::factory()->staff()->create();
        $torrent = Torrent::factory()->unapproved()->create([
            'is_visible' => false,
            'seeders' => 9,
            'leechers' => 5,
            'completed' => 42,
        ]);

        $payload = $this->scrapePayload($staff, $torrent);

        $this->assertSame([
            'complete' => 9,
            'downloaded' => 42,
            'incomplete' => 5,
        ], $payload['files'][(string) hex2bin($torrent->info_hash)] ?? null);
    }

    public function test_scrape_rejects_more_than_fifty_info_hash_values(): void
    {
        $user = User::factory()->create();

        $hashes = [];

        for ($i = 0; $i < 51; $i++) {
            $hashes[] = rawurlencode(random_bytes(20));
        }

        $response = $this->get('/scrape/'.$user->ensurePasskey().'?'.implode('&', array_map(
            static fn (string $hash): string => 'info_hash='.$hash,
            $hashes,
        )));

        $response->assertOk();

        $this->assertSame(
            app(BencodeService::class)->encode(['failure reason' => 'Too many info_hash values requested.']),
            $response->getContent(),
        );
    }

    public function test_scrape_accepts_fifty_info_hash_values(): void
    {
        $user = User::factory()->create();

        $torrents = Torrent::factory()->count(50)->create();
        $query = $torrents
            ->map(static fn (Torrent $torrent): string => 'info_hash='.rawurlencode((string) hex2bin($torrent->info_hash)))
            ->implode('&');

        $response = $this->get('/scrape/'.$user->ensurePasskey().'?'.$query);
        $response->assertOk();

        $payload = app(BencodeService::class)->decode((string) $response->getContent());
        $this->assertIsArray($payload);
        $this->assertCount(50, $payload['files'] ?? []);
    }

    public function test_scrape_uses_bounded_query_count_for_many_hashes(): void
    {
        $user = User::factory()->create();

        $torrents = Torrent::factory()->count(50)->create();
        $query = $torrents
            ->map(static fn (Torrent $torrent): string => 'info_hash='.rawurlencode((string) hex2bin($torrent->info_hash)))
            ->implode('&');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->get('/scrape/'.$user->ensurePasskey().'?'.$query);
        $response->assertOk();

        $torrentQueries = collect(DB::getQueryLog())
            ->filter(static fn (array $entry): bool => str_contains(strtolower((string) ($entry['query'] ?? '')), 'from "torrents"'));

        $this->assertLessThanOrEqual(1, $torrentQueries->count());
    }

    public function test_invalid_passkey_is_rejected_for_scrape(): void
    {
        $response = $this->get('/scrape/invalid-passkey');

        $response->assertOk();

        $this->assertSame(
            app(BencodeService::class)->encode(['failure reason' => 'Invalid passkey.']),
            $response->getContent(),
        );
    }

    public function test_scrape_payload_exposes_only_stats(): void
    {
        $user = User::factory()->create();
        $torrent = Torrent::factory()->create([
            'name' => 'Sensitive torrent title',
            'description' => 'Sensitive metadata',
            'seeders' => 7,
            'leechers' => 3,
            'completed' => 11,
        ]);

        $binaryHash = hex2bin($torrent->info_hash);
        $this->assertIsString($binaryHash);

        $response = $this->get('/scrape/'.$user->ensurePasskey().'?info_hash='.urlencode($binaryHash));

        $response->assertOk();

        $payload = app(BencodeService::class)->decode((string) $response->getContent());

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('files', $payload);
        $this->assertArrayNotHasKey('name', $payload);
        $this->assertArrayNotHasKey('description', $payload);
        $this->assertArrayNotHasKey('category', $payload);
        $this->assertArrayNotHasKey('uploader', $payload);
        $this->assertArrayNotHasKey('release', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function scrapePayload(User $user, Torrent $torrent): array
    {
        $binaryHash = hex2bin($torrent->info_hash);
        $this->assertIsString($binaryHash);

        $response = $this->get('/scrape/'.$user->ensurePasskey().'?info_hash='.urlencode($binaryHash));
        $response->assertOk();

        $decoded = app(BencodeService::class)->decode((string) $response->getContent());
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}

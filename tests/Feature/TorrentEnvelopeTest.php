<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Torrent;
use App\Models\User;
use App\Services\BencodeService;
use App\Services\TorrentDownloadService;
use App\Services\Torrents\TorrentIngestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class TorrentEnvelopeTest extends TestCase
{
    use RefreshDatabase;

    private const INFO = 'd6:lengthi12e4:name5:Movie12:piece lengthi16384e6:pieces20:abcdefghijklmnopqrst7:privatei1e7:unknowndee';

    public function test_ingest_strips_outer_fields_and_hashes_original_info(): void
    {
        $disk = Storage::fake('torrents');
        $torrent = app(TorrentIngestService::class)->ingest(User::factory()->create(),
            UploadedFile::fake()->createWithContent('movie.torrent', $this->payload()), ['type' => 'movie']);
        $this->assertClean((string) $disk->get($torrent->torrentStoragePath()));
        $this->assertSame(strtoupper(sha1(self::INFO)), $torrent->info_hash);
    }

    public function test_personalization_filters_legacy_files_without_mutating_info_or_storage(): void
    {
        $disk = Storage::fake('torrents');
        $torrent = Torrent::factory()->create();
        $disk->put($torrent->torrentStoragePath(), $this->payload());
        $this->assertClean(app(TorrentDownloadService::class)->buildPersonalizedPayload($torrent, User::factory()->create()));
        $this->assertSame($this->payload(), $disk->get($torrent->torrentStoragePath()));
    }

    private function payload(): string
    {
        return 'd8:announce3:old7:comment3:old9:httpseedsl3:olde4:info'.self::INFO.'5:nodesle8:url-list3:olde';
    }

    private function assertClean(string $payload): void
    {
        $data = app(BencodeService::class)->decode($payload);
        foreach (['comment', 'httpseeds', 'nodes', 'url-list'] as $key) {
            $this->assertArrayNotHasKey($key, $data);
        }
        $this->assertStringContainsString('4:info'.self::INFO, $payload);
    }
}

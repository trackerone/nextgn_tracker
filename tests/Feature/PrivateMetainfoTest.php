<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Torrent;
use App\Models\User;
use App\Services\BencodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PrivateMetainfoTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_private_uploads_are_rejected_before_storage(): void
    {
        Storage::fake('torrents');
        Storage::fake('nfo');
        $this->actingAs(User::factory()->create(['role' => User::ROLE_UPLOADER]));
        $category = Category::factory()->create();
        foreach ([[], ['private' => 0], ['private' => '1']] as $flags) {
            $this->post(route('torrents.store'), [
                'name' => 'Feature Upload', 'category_id' => $category->id,
                'type' => 'movie', 'description' => 'Test upload', 'source' => 'bluray',
                'resolution' => '1080p', 'codecs' => ['video' => 'x264', 'audio' => 'DTS'],
                'nfo_text' => 'IMDB: tt1234567',
                'torrent_file' => UploadedFile::fake()->createWithContent('feature.torrent', $this->payload($flags)),
            ])->assertSessionHasErrors(['torrent_file' => 'Torrent must have info.private=1.']);
            $this->assertDatabaseCount('torrents', 0);
            $this->assertSame([], Storage::disk('torrents')->allFiles());
        }
    }

    public function test_audit_reports_existing_files_without_changes(): void
    {
        $disk = Storage::fake('torrents');
        $bad = Torrent::factory()->create();
        $good = Torrent::factory()->create();
        $missing = Torrent::factory()->create();
        $disk->put($bad->torrentStoragePath(), $this->payload([]));
        $disk->put($good->torrentStoragePath(), $this->payload(['private' => 1]));
        $this->artisan('tracker:audit-private')->expectsOutput('Non-private: '.$bad->id)
            ->expectsOutput('Unreadable: '.$missing->id)
            ->expectsOutput('Checked 3, non-private 1, unreadable 1')->assertSuccessful();
        $this->assertSame($this->payload([]), $disk->get($bad->torrentStoragePath()));
        $this->assertDatabaseCount('torrents', 3);
    }

    /** @param array<string, int|string> $flags */
    private function payload(array $flags): string
    {
        return app(BencodeService::class)->encode(['announce' => 'http://localhost/announce', 'info' => $flags + [
            'name' => 'Feature.Upload.2024.1080p.WEB-DL.x264-GRP', 'piece length' => 16384,
            'length' => 2048, 'pieces' => str_repeat('a', 20),
        ]]);
    }
}

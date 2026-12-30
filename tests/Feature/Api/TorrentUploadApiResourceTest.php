<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\TorrentStatus;
use App\Models\Torrent;
use App\Models\TorrentMetadata;
use App\Models\User;
use App\Services\BencodeService;
use App\Services\Torrents\UploadPreflightContext;
use App\Services\Torrents\UploadPreflightContextBuilderContract;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

final class TorrentUploadApiResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_submission_response_is_minimal_and_stable(): void
    {
        Storage::fake('torrents');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);

        $response = $this->actingAs($user)->postJson('/api/uploads', [
            'name' => 'API Upload',
            'type' => 'movie',
            'torrent_file' => UploadedFile::fake()->createWithContent(
                'api-upload.torrent',
                $this->sampleTorrentPayload(),
                'application/x-bittorrent'
            ),
        ]);

        $response->assertCreated();
        $response->assertJsonStructure([
            'data' => ['id', 'slug', 'name', 'status'],
        ]);
        $data = $response->json('data');
        $this->assertIsArray($data);
        $this->assertSame(
            ['id', 'slug', 'name', 'status'],
            array_keys($data)
        );
        $response->assertJsonPath('data.name', 'API Upload');
        $response->assertJsonPath('data.status', TorrentStatus::Pending->value);
        $this->assertIsString($response->json('data.status'));
        $response->assertJsonMissingPath('data.info_hash');
        $response->assertJsonMissingPath('data.storage_path');
        $response->assertJsonMissingPath('data.user_id');
        $response->assertJsonPath('metadata_enrichment_applied_fields', []);
        $response->assertJsonPath('metadata_enrichment_conflicts', []);
    }

    public function test_upload_submission_storage_failure_removes_database_row(): void
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')
            ->once()
            ->with(Mockery::type('string'), Mockery::type('string'))
            ->andReturnFalse();
        $disk->shouldReceive('delete')
            ->once()
            ->with(Mockery::type('string'))
            ->andReturnTrue();

        Storage::shouldReceive('disk')->with('torrents')->twice()->andReturn($disk);

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);

        $response = $this->actingAs($user)->postJson('/api/uploads', [
            'name' => 'API Broken Storage',
            'type' => 'movie',
            'torrent_file' => UploadedFile::fake()->createWithContent(
                'api-broken-storage.torrent',
                $this->sampleTorrentPayload('API Broken Storage'),
                'application/x-bittorrent'
            ),
        ]);

        $response->assertStatus(500);
        $this->assertDatabaseCount('torrents', 0);
    }

    public function test_html_like_language_metadata_is_rejected(): void
    {
        Storage::fake('torrents');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);

        $response = $this->actingAs($user)->postJson(route('api.uploads.store'), [
            'name' => 'API Unsafe Metadata Upload',
            'type' => 'movie',
            'language' => '<script>alert(1)</script>',
            'torrent_file' => UploadedFile::fake()->createWithContent(
                'api-unsafe-metadata.torrent',
                $this->sampleTorrentPayload('API Unsafe Metadata Upload'),
                'application/x-bittorrent'
            ),
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['language']);

        $this->assertDatabaseCount('torrents', 0);
    }

    public function test_my_uploads_response_exposes_only_expected_fields(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);

        $torrent = Torrent::factory()->create([
            'user_id' => $user->id,
            'status' => Torrent::STATUS_REJECTED,
            'is_approved' => false,
            'moderated_reason' => 'Metadata mismatch',
        ]);

        $response = $this->actingAs($user)->getJson('/api/my/uploads');

        $response->assertOk();
        $response->assertJsonPath('data.0.id', $torrent->id);
        $response->assertJsonPath('data.0.slug', $torrent->slug);
        $response->assertJsonPath('data.0.name', $torrent->name);
        $response->assertJsonPath('data.0.status', TorrentStatus::Rejected->value);
        $response->assertJsonPath('data.0.moderation_reason', 'Metadata mismatch');
        $this->assertIsString($response->json('data.0.status'));

        $response->assertJsonMissingPath('data.0.info_hash');
        $response->assertJsonMissingPath('data.0.storage_path');
        $response->assertJsonMissingPath('data.0.user_id');
    }

    public function test_duplicate_upload_returns_conflict_with_machine_readable_error_payload(): void
    {
        Storage::fake('torrents');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $payload = $this->sampleTorrentPayload();

        $this->actingAs($user)->postJson('/api/uploads', [
            'name' => 'API Upload',
            'type' => 'movie',
            'torrent_file' => UploadedFile::fake()->createWithContent(
                'api-upload.torrent',
                $payload,
                'application/x-bittorrent'
            ),
        ])->assertCreated();

        $response = $this->actingAs($user)->postJson('/api/uploads', [
            'name' => 'API Upload Duplicate',
            'type' => 'movie',
            'torrent_file' => UploadedFile::fake()->createWithContent(
                'api-upload-duplicate.torrent',
                $payload,
                'application/x-bittorrent'
            ),
        ]);
        $existing = Torrent::query()->firstOrFail();

        $response->assertStatus(409);
        $response->assertJsonPath('message', 'Torrent already exists.');
        $response->assertJsonPath('error', 'duplicate_torrent');
        $response->assertJsonPath('duplicate', true);
        $response->assertJsonPath('existing_torrent.id', $existing->getKey());
        $response->assertJsonPath('existing_torrent.slug', $existing->slug);
    }

    public function test_ingest_duplicate_conflict_uses_same_api_contract_as_preflight_duplicate(): void
    {
        Storage::fake('torrents');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $payload = $this->sampleTorrentPayload();

        $this->actingAs($user)->postJson('/api/uploads', [
            'name' => 'API Upload',
            'type' => 'movie',
            'torrent_file' => UploadedFile::fake()->createWithContent(
                'api-upload.torrent',
                $payload,
                'application/x-bittorrent'
            ),
        ])->assertCreated();

        $this->mock(UploadPreflightContextBuilderContract::class, function ($mock): void {
            $mock->shouldReceive('forPayload')->andReturn(new UploadPreflightContext(
                category: null,
                type: 'movie',
                resolution: null,
                scene: null,
                duplicate: false,
                size: 1024,
                isBanned: false,
                isDisabled: false,
                metadataComplete: true,
                infoHash: null,
                existingTorrentId: null,
            ));
        });

        $response = $this->actingAs($user)->postJson('/api/uploads', [
            'name' => 'API Upload Duplicate',
            'type' => 'movie',
            'torrent_file' => UploadedFile::fake()->createWithContent(
                'api-upload-duplicate.torrent',
                $payload,
                'application/x-bittorrent'
            ),
        ]);

        $existing = Torrent::query()->firstOrFail();

        $response->assertStatus(409);
        $response->assertJsonPath('message', 'Torrent already exists.');
        $response->assertJsonPath('error', 'duplicate_torrent');
        $response->assertJsonPath('duplicate', true);
        $response->assertJsonPath('existing_torrent.id', $existing->getKey());
        $response->assertJsonPath('existing_torrent.slug', $existing->slug);
    }

    public function test_preflight_duplicate_response_includes_release_advice(): void
    {
        Storage::fake('torrents');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $payload = $this->sampleTorrentPayload(
            infoName: 'Api.Upload.2024.1080p.WEB-DL-GRP',
            piecesSeed: 'a',
        );

        $existing = Torrent::factory()->create([
            'type' => 'movie',
            'status' => Torrent::STATUS_PUBLISHED,
            'is_approved' => true,
            'is_banned' => false,
            'info_hash' => $this->infoHashForPayload($payload),
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $existing->id,
            'title' => 'Api Upload',
            'type' => 'movie',
            'year' => 2024,
            'resolution' => '2160p',
            'source' => 'BLURAY',
        ]);

        $response = $this->actingAs($user)->postJson('/api/uploads', [
            'name' => 'API Upload Duplicate',
            'type' => 'movie',
            'source' => 'WEB-DL',
            'resolution' => '1080p',
            'torrent_file' => UploadedFile::fake()->createWithContent(
                'api-upload-duplicate.torrent',
                $payload,
                'application/x-bittorrent'
            ),
        ]);

        $response->assertStatus(409);
        $response->assertJsonPath('release_advice.family_exists', true);
        $response->assertJsonPath('release_advice.better_version_exists', true);
        $response->assertJsonPath('release_advice.upgrade_available', true);
        $response->assertJsonPath('release_advice.best_version_is_current_upload', false);
        $response->assertJsonPath('release_advice.best_version_torrent_id', $existing->id);
        $response->assertJsonPath('release_advice.upgrade_reason', 'A technically better version already exists in this release family.');
        $response->assertJsonPath('release_advice.same_quality_exists', false);
        $response->assertJsonPath('release_advice.best_torrent_id', $existing->id);
        $response->assertJsonPath('release_advice.warnings.0', 'same_family_exists');
        $response->assertJsonPath('release_advice.warnings.1', 'same_title_year_different_version');
        $response->assertJsonPath('metadata_enrichment_applied_fields', []);
        $response->assertJsonPath('metadata_enrichment_conflicts', []);
    }

    public function test_upload_submit_is_not_blocked_by_release_advice_warnings(): void
    {
        Storage::fake('torrents');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);

        $existing = Torrent::factory()->create([
            'type' => 'movie',
            'status' => Torrent::STATUS_PUBLISHED,
            'is_approved' => true,
            'is_banned' => false,
        ]);

        TorrentMetadata::query()->create([
            'torrent_id' => $existing->id,
            'title' => 'Api Upload Advisory',
            'type' => 'movie',
            'year' => 2024,
            'resolution' => '2160p',
            'source' => 'BLURAY',
        ]);

        $response = $this->actingAs($user)->postJson('/api/uploads', [
            'name' => 'API Upload Advisory',
            'type' => 'movie',
            'source' => 'WEB-DL',
            'resolution' => '1080p',
            'torrent_file' => UploadedFile::fake()->createWithContent(
                'api-upload-advisory.torrent',
                $this->sampleTorrentPayload(
                    infoName: 'Api.Upload.Advisory.2024.1080p.WEB-DL-GRP',
                    piecesSeed: 'b',
                ),
                'application/x-bittorrent'
            ),
        ]);

        $response->assertCreated();
        $response->assertJsonPath('data.name', 'API Upload Advisory');
        $response->assertJsonPath('release_advice.family_exists', true);
        $response->assertJsonPath('release_advice.better_version_exists', true);
        $response->assertJsonPath('release_advice.upgrade_available', true);
        $response->assertJsonPath('release_advice.best_version_is_current_upload', false);
        $response->assertJsonPath('release_advice.best_version_torrent_id', $existing->id);
        $response->assertJsonPath('release_advice.upgrade_reason', 'A technically better version already exists in this release family.');
        $response->assertJsonPath('release_advice.same_quality_exists', false);
        $response->assertJsonPath('release_advice.best_torrent_id', $existing->id);
        $response->assertJsonPath('release_advice.warnings.0', 'same_family_exists');
        $response->assertJsonPath('release_advice.warnings.1', 'same_title_year_different_version');
        $response->assertJsonPath('metadata_enrichment_applied_fields', []);
        $response->assertJsonPath('metadata_enrichment_conflicts', []);
    }

    public function test_upload_responses_include_metadata_enrichment_outcome_from_preflight_context(): void
    {
        Storage::fake('torrents');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);

        $this->mock(UploadPreflightContextBuilderContract::class, function ($mock): void {
            $mock->shouldReceive('forPayload')->andReturn(new UploadPreflightContext(
                category: null,
                type: 'movie',
                resolution: '1080p',
                scene: null,
                duplicate: false,
                size: 1024,
                isBanned: false,
                isDisabled: false,
                metadataComplete: true,
                infoHash: null,
                existingTorrentId: null,
                releaseAdvice: [
                    'family_exists' => false,
                    'same_quality_exists' => false,
                    'better_version_exists' => false,
                    'warnings' => [],
                ],
                metadataEnrichmentAppliedFields: ['imdb_id', 'tmdb_id'],
                metadataEnrichmentConflicts: ['title'],
            ));
        });

        $response = $this->actingAs($user)->postJson('/api/uploads', [
            'name' => 'API Upload Enrichment',
            'type' => 'movie',
            'torrent_file' => UploadedFile::fake()->createWithContent(
                'api-upload-enrichment.torrent',
                $this->sampleTorrentPayload(infoName: 'API Upload Enrichment', piecesSeed: 'z'),
                'application/x-bittorrent'
            ),
        ]);

        $response->assertCreated();
        $response->assertJsonPath('metadata_enrichment_applied_fields', ['imdb_id', 'tmdb_id']);
        $response->assertJsonPath('metadata_enrichment_conflicts', ['title']);
        $response->assertJsonPath('release_advice.family_exists', false);
    }

    public function test_api_upload_endpoint_throttles_failed_uploads(): void
    {
        config()->set('security.rate_limits.torrent_upload', '1,1');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        RateLimiter::clear(sprintf('torrent-upload:user:%s', (string) $user->id));

        $this->actingAs($user)
            ->postJson(route('api.uploads.store'), [])
            ->assertUnprocessable();

        $this->actingAs($user)
            ->postJson(route('api.uploads.store'), [])
            ->assertTooManyRequests();
    }

    private function sampleTorrentPayload(string $infoName = 'API Upload', string $piecesSeed = 'a'): string
    {
        return app(BencodeService::class)->encode([
            'announce' => 'http://localhost/announce',
            'info' => [
                'name' => $infoName,
                'private' => 1,
                'piece length' => 16384,
                'length' => 1024,
                'pieces' => str_repeat($piecesSeed, 20),
            ],
        ]);
    }

    private function infoHashForPayload(string $payload): string
    {
        $decoded = app(BencodeService::class)->decode($payload);
        $this->assertIsArray($decoded);
        $this->assertIsArray($decoded['info'] ?? null);

        return strtoupper(sha1(app(BencodeService::class)->encode($decoded['info'])));
    }
}

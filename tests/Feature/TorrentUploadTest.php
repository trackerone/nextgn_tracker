<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Torrents\PublishTorrentAction;
use App\Http\Resources\Support\TorrentMetadataView;
use App\Models\Category;
use App\Models\NotificationWatchPreset;
use App\Models\Torrent;
use App\Models\TorrentWatchNotification;
use App\Models\User;
use App\Models\UserStat;
use App\Services\Torrents\UploadPreflightContext;
use App\Services\Torrents\UploadPreflightContextBuilderContract;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use Mockery;
use Tests\TestCase;

class TorrentUploadTest extends TestCase
{
    use RefreshDatabase;

    public static function uploadCollisions(): array
    {
        return [
            ['torrents.store', true], ['api.uploads.store', true],
            ['torrents.store', false], ['api.uploads.store', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('uploadCollisions')]
    public function test_concurrent_upload_collision(string $route, bool $sameHash): void
    {
        Storage::fake('torrents');
        Storage::fake('nfo');
        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $payload = $this->sampleTorrentPayload('Race', 2048);
        $hash = strtoupper(sha1(app(\App\Services\BencodeService::class)->torrentEnvelope($payload)['info']));
        $winner = null;
        // Interleave a competing insert after the last slug lookup, before the transaction.
        \Illuminate\Support\Facades\DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$winner, $sameHash, $hash, $user): void {
            if ($winner === null && str_contains($query->sql, 'exists') && in_array('race', $query->bindings, true)) {
                $winner = Torrent::factory()->create([
                    'user_id' => $user->id, 'slug' => $sameHash ? 'winner' : 'race',
                    'info_hash' => $sameHash ? $hash : str_repeat('B', 40),
                ]);
            }
        });

        $response = $this->actingAs($user)->postJson(route($route), [
            'name' => 'Race', 'type' => 'movie', 'nfo_text' => 'Test NFO',
            'torrent_file' => UploadedFile::fake()->createWithContent('race.torrent', $payload),
        ]);
        $this->assertNotNull($winner);
        if ($sameHash) {
            if ($route === 'torrents.store') {
                $response->assertRedirect(route('torrents.show', 'winner'))->assertSessionHas('status', 'Exact duplicate found; you were redirected to the existing torrent entry.');
            } else {
                $response->assertConflict()->assertJsonPath('error', 'duplicate_torrent');
            }
            $this->assertDatabaseCount('torrents', 1);
            $this->assertSame([], Storage::disk('torrents')->allFiles());
            $this->assertSame([], Storage::disk('nfo')->allFiles());
        } else {
            $response->assertStatus($route === 'torrents.store' ? 302 : 201);
            $saved = Torrent::query()->where('info_hash', $hash)->sole();
            $this->assertSame('race-1', $saved->slug);
            $this->assertSame([$saved->torrentStoragePath()], Storage::disk('torrents')->allFiles());
            $this->assertSame([$saved->nfoStoragePath()], Storage::disk('nfo')->allFiles());
        }
    }

    public function test_nfo_art_survives_text_and_file_uploads(): void
    {
        Storage::fake('torrents');
        Storage::fake('nfo');
        $this->actingAs(User::factory()->create(['role' => User::ROLE_UPLOADER]));
        $art = "  <ART>  █ <x>\n   </pre><b>hello</b>  ";
        foreach (['torrents.store' => ['nfo_text' => $art], 'api.uploads.store' => [
            'nfo_file' => UploadedFile::fake()->createWithContent('art.nfo', $art)->mimeType('text/plain'),
        ]] as $route => $input) {
            $this->postJson(route($route), $input + [
                'name' => $route, 'type' => 'movie',
                'torrent_file' => UploadedFile::fake()->createWithContent('art.torrent', $this->sampleTorrentPayload($route, 1024)),
            ])->assertStatus($route === 'torrents.store' ? 302 : 201);
            $torrent = Torrent::query()->where('name', $route)->sole();
            $this->assertSame($art, $torrent->nfo_text);
            $this->assertSame($art, Storage::disk('nfo')->get($torrent->nfoStoragePath()));
            $this->get(route('torrents.show', $torrent->slug))->assertOk()->assertSee($art)->assertDontSee('<b>hello</b>', false);
        }
    }

    public function test_both_upload_routes_limit_descriptions_without_truncating(): void
    {
        Storage::fake('torrents');
        $this->actingAs(User::factory()->create(['role' => User::ROLE_UPLOADER]));
        foreach (['torrents.store', 'api.uploads.store'] as $route) {
            $data = ['name' => 'Description', 'type' => 'movie',
                'torrent_file' => UploadedFile::fake()->createWithContent('description.torrent', $this->sampleTorrentPayload($route, 1024)),
            ];
            $this->postJson(route($route), $data + ['description' => str_repeat('ø', 12001)])
                ->assertUnprocessable()->assertJsonValidationErrors('description');
        }

        $description = str_repeat('ø', 12000);
        $this->postJson(route('api.uploads.store'), $data + ['description' => $description])->assertCreated();
        $this->assertSame($description, Torrent::query()->sole()->description);
    }

    public function test_total_size_overflow_is_a_validation_error(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_UPLOADER]));
        $payload = app(\App\Services\BencodeService::class)->encode(['info' => [
            'name' => 'Overflow', 'private' => 1, 'files' => [
                ['path' => ['first'], 'length' => PHP_INT_MAX],
                ['path' => ['second'], 'length' => 1],
            ],
        ]]);
        foreach (['api.uploads.store', 'torrents.store', 'torrents.upload.analyse'] as $route) {
            $this->postJson(route($route), [
                'name' => 'Overflow', 'type' => 'movie',
                'torrent_file' => UploadedFile::fake()->createWithContent('overflow.torrent', $payload),
            ])->assertUnprocessable()->assertJsonValidationErrors('torrent_file');
        }
    }

    public function test_duplicate_private_keys_are_validation_errors_on_both_upload_routes(): void
    {
        Storage::fake('torrents');
        $this->actingAs(User::factory()->create(['role' => User::ROLE_UPLOADER]));
        $payload = str_replace('7:privatei1e', '7:privatei0e7:privatei1e', $this->sampleTorrentPayload('Ambiguous', 1024));
        foreach (['torrents.store', 'api.uploads.store'] as $route) {
            $this->postJson(route($route), [
                'name' => 'Ambiguous',
                'type' => 'movie',
                'torrent_file' => UploadedFile::fake()->createWithContent('bad.torrent', $payload),
            ])->assertUnprocessable()->assertJsonValidationErrors('torrent_file');
        }
        $this->assertDatabaseCount('torrents', 0);
        $this->assertSame([], Storage::disk('torrents')->allFiles());
    }

    public function test_authentication_is_required(): void
    {
        $response = $this->get(route('torrents.upload'));
        $response->assertStatus(302);
        $this->assertStringContainsString('/login', (string) $response->headers->get('Location'));

        $postResponse = $this->post(route('torrents.store'));
        $postResponse->assertStatus(302);
        $this->assertStringContainsString('/login', (string) $postResponse->headers->get('Location'));
    }

    public function test_successful_upload_persists_torrent_and_file(): void
    {
        Storage::fake('torrents');
        Storage::fake('nfo');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $category = Category::factory()->create();
        $payload = $this->sampleTorrentPayload('Feature.Upload.2024.1080p.WEB-DL.x264-GRP', 2048);

        $response = $this->actingAs($user)->post(route('torrents.store'), [
            'name' => 'Feature Upload',
            'category_id' => $category->id,
            'type' => 'movie',
            'description' => 'Plot with **markdown**',
            'tags_input' => 'action, thriller',
            'source' => 'bluray',
            'resolution' => '1080p',
            'codecs' => ['video' => 'x264', 'audio' => 'DTS'],
            'torrent_file' => UploadedFile::fake()->createWithContent('feature.torrent', $payload, 'application/x-bittorrent'),
            'nfo_text' => "IMDB: tt1234567\nhttps://www.themoviedb.org/movie/9988",
        ]);

        $torrent = Torrent::query()->first();

        $this->assertNotNull($torrent);
        $response->assertRedirect(route('torrents.show', $torrent->slug));
        $response->assertSessionHas('status', 'Torrent submitted for moderation and hidden until any required approval is complete.');
        $this->assertSame('movie', $torrent->type);
        $this->assertSame($category->id, $torrent->category_id);
        $this->assertSame('tt1234567', $torrent->imdb_id);
        $this->assertSame(9988, $torrent->tmdb_id);
        $this->assertSame(2048, $torrent->size_bytes);
        $this->assertSame(1, $torrent->file_count);

        $this->assertDatabaseHas('torrent_metadata', [
            'torrent_id' => $torrent->id,
            'type' => 'movie',
            'imdb_id' => 'tt1234567',
            'tmdb_id' => 9988,
            'resolution' => '1080p',
            'source' => 'WEB-DL',
        ]);
        Storage::disk('torrents')->assertExists($torrent->torrentStoragePath());
        $this->assertNotNull($torrent->nfoStoragePath());
        Storage::disk('nfo')->assertExists($torrent->nfoStoragePath());
    }

    public function test_torrent_storage_failure_removes_database_row_and_nfo_file(): void
    {
        $nfoDisk = Mockery::mock(Filesystem::class);
        $nfoDisk->shouldReceive('put')
            ->once()
            ->with(Mockery::type('string'), 'PRIVATE NFO')
            ->andReturnTrue();
        $nfoDisk->shouldReceive('delete')
            ->once()
            ->with(Mockery::type('string'))
            ->andReturnTrue();

        $torrentDisk = Mockery::mock(Filesystem::class);
        $torrentDisk->shouldReceive('put')
            ->once()
            ->with(Mockery::type('string'), Mockery::type('string'))
            ->andReturnFalse();
        $torrentDisk->shouldReceive('delete')
            ->once()
            ->with(Mockery::type('string'))
            ->andReturnTrue();

        Storage::shouldReceive('disk')->with('nfo')->twice()->andReturn($nfoDisk);
        Storage::shouldReceive('disk')->with('torrents')->twice()->andReturn($torrentDisk);

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $payload = $this->sampleTorrentPayload('Failure Cleanup', 2048);

        $response = $this->actingAs($user)->post(route('torrents.store'), [
            'name' => 'Failure Cleanup',
            'type' => 'movie',
            'torrent_file' => UploadedFile::fake()->createWithContent(
                'failure-cleanup.torrent',
                $payload,
                'application/x-bittorrent'
            ),
            'nfo_text' => 'PRIVATE NFO',
        ]);

        $response->assertStatus(500);
        $this->assertDatabaseCount('torrents', 0);
    }

    public function test_successful_upload_displays_normalized_metadata_feedback_on_confirmation_page(): void
    {
        Storage::fake('torrents');
        Storage::fake('nfo');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $category = Category::factory()->create();
        $payload = $this->sampleTorrentPayload('Feedback.Release.2024.1080p.WEB-DL.x264-GRP', 3072);

        $response = $this->actingAs($user)
            ->followingRedirects()
            ->post(route('torrents.store'), [
                'name' => 'Feedback Release',
                'category_id' => $category->id,
                'type' => 'movie',
                'torrent_file' => UploadedFile::fake()->createWithContent('feedback.torrent', $payload, 'application/x-bittorrent'),
            ]);

        $response->assertOk();
        $response->assertSee('Normalized metadata extracted');
        $response->assertSee('Movie');
        $response->assertSee('1080p');
        $response->assertSee('WEB-DL');
        $response->assertSee('2024');
    }

    public function test_successful_upload_feedback_hides_empty_metadata_fields(): void
    {
        Storage::fake('torrents');
        Storage::fake('nfo');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $payload = $this->sampleTorrentPayload('Feedback.Partial', 1024);

        $response = $this->actingAs($user)
            ->followingRedirects()
            ->post(route('torrents.store'), [
                'name' => 'Feedback Partial',
                'type' => 'movie',
                'torrent_file' => UploadedFile::fake()->createWithContent('feedback-partial.torrent', $payload, 'application/x-bittorrent'),
            ]);

        $response->assertOk();
        $response->assertSee('Normalized metadata extracted');
        $response->assertSee('Movie');
        $response->assertDontSee('Release group');
        $response->assertDontSee('Year');
    }

    public function test_upload_prefers_extracted_source_over_request_source(): void
    {
        Storage::fake('torrents');
        Storage::fake('nfo');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);

        $payload = $this->sampleTorrentPayload('Priority.Title.2024.1080p.WEB-DL.x264-GRP', 1536);

        $this->actingAs($user)->post(route('torrents.store'), [
            'name' => 'Priority Title',
            'type' => 'movie',
            'source' => 'bluray',
            'resolution' => '1080p',
            'torrent_file' => UploadedFile::fake()->createWithContent('priority.torrent', $payload, 'application/x-bittorrent'),
        ])->assertRedirect();

        $torrent = Torrent::query()->latest('id')->firstOrFail();

        $this->assertDatabaseHas('torrent_metadata', [
            'torrent_id' => $torrent->id,
            'source' => 'WEB-DL',
        ]);
    }

    public function test_successful_upload_persists_full_release_metadata(): void
    {
        Storage::fake('torrents');
        Storage::fake('nfo');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $payload = $this->sampleTorrentPayload('Uploaded.Metadata.2025.1080p.WEB-DL.x264-GRP', 2048);

        $this->actingAs($user)->post(route('torrents.store'), [
            'name' => 'Uploaded Metadata Release',
            'title' => 'Uploaded Metadata',
            'year' => '2025',
            'type' => 'movie',
            'source' => 'WEB-DL',
            'resolution' => '1080p',
            'release_group' => 'GRP',
            'imdb_id' => 'tt7654321',
            'tmdb_id' => '12345',
            'language' => 'en',
            'audio_language' => 'da',
            'subtitle_language' => 'no',
            'subtitles' => 'da, no, sv',
            'torrent_file' => UploadedFile::fake()->createWithContent('metadata.torrent', $payload, 'application/x-bittorrent'),
            'nfo_text' => 'Uploaded NFO',
        ])->assertRedirect();

        $torrent = Torrent::query()->latest('id')->firstOrFail();

        $this->assertDatabaseHas('torrent_metadata', [
            'torrent_id' => $torrent->id,
            'title' => 'Uploaded Metadata',
            'year' => 2025,
            'type' => 'movie',
            'resolution' => '1080p',
            'source' => 'WEB-DL',
            'release_group' => 'GRP',
            'imdb_id' => 'tt7654321',
            'tmdb_id' => 12345,
            'language' => 'en',
            'audio_language' => 'da',
            'subtitle_language' => 'no',
            'subtitles' => 'da,no,sv',
            'nfo' => 'Uploaded NFO',
        ]);

        self::assertSame('da', TorrentMetadataView::forTorrent($torrent->load('metadata'))['audio_language']);
        self::assertSame('da,no,sv', TorrentMetadataView::forTorrent($torrent)['subtitles']);
    }

    public function test_blank_optional_upload_metadata_preserves_detected_values(): void
    {
        Storage::fake('torrents');
        Storage::fake('nfo');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $payload = $this->sampleTorrentPayload('Blank.Metadata.Upload', 2048);

        $this->actingAs($user)->post(route('torrents.store'), [
            'name' => 'Blank Metadata Upload',
            'title' => ' ',
            'year' => '',
            'type' => 'movie',
            'release_group' => '',
            'imdb_id' => '',
            'tmdb_id' => '',
            'language' => '',
            'audio_language' => '',
            'subtitle_language' => '',
            'subtitles' => '',
            'torrent_file' => UploadedFile::fake()->createWithContent('blank-metadata.torrent', $payload, 'application/x-bittorrent'),
        ])->assertRedirect();

        $metadata = Torrent::query()->latest('id')->firstOrFail()->metadata()->firstOrFail();

        self::assertSame('Blank Metadata Upload', $metadata->title);
        self::assertNull($metadata->year);
        self::assertNull($metadata->release_group);
        self::assertNull($metadata->imdb_id);
        self::assertNull($metadata->tmdb_id);
        self::assertNull($metadata->language);
        self::assertNull($metadata->audio_language);
        self::assertNull($metadata->subtitle_language);
        self::assertNull($metadata->subtitles);
    }

    public function test_html_like_language_metadata_is_rejected(): void
    {
        Storage::fake('torrents');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $payload = $this->sampleTorrentPayload('Unsafe.Metadata.Upload', 2048);

        $this->actingAs($user)
            ->from(route('torrents.upload'))
            ->post(route('torrents.store'), [
                'name' => 'Unsafe Metadata Upload',
                'type' => 'movie',
                'language' => '<script>alert(1)</script>',
                'torrent_file' => UploadedFile::fake()->createWithContent('unsafe-metadata.torrent', $payload, 'application/x-bittorrent'),
            ])
            ->assertRedirect(route('torrents.upload'))
            ->assertSessionHasErrors(['language']);

        $this->assertDatabaseCount('torrents', 0);
    }

    public function test_valid_language_metadata_variations_are_accepted_and_normalized(): void
    {
        Storage::fake('torrents');
        Storage::fake('nfo');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $payload = $this->sampleTorrentPayload('Valid.Language.Metadata.Upload', 2048);

        $this->actingAs($user)->post(route('torrents.store'), [
            'name' => 'Valid Language Metadata Upload',
            'type' => 'movie',
            'language' => 'da',
            'audio_language' => 'da,no,sv',
            'subtitle_language' => 'da, no, sv',
            'subtitles' => 'da, no, sv',
            'torrent_file' => UploadedFile::fake()->createWithContent('valid-language-metadata.torrent', $payload, 'application/x-bittorrent'),
        ])->assertRedirect();

        $torrent = Torrent::query()->latest('id')->firstOrFail();

        $this->assertDatabaseHas('torrent_metadata', [
            'torrent_id' => $torrent->id,
            'language' => 'da',
            'audio_language' => 'da,no,sv',
            'subtitle_language' => 'da,no,sv',
            'subtitles' => 'da,no,sv',
        ]);
    }

    public function test_uploaded_audio_and_subtitle_metadata_powers_rss_and_watch_matching(): void
    {
        Storage::fake('torrents');
        Storage::fake('nfo');

        $uploader = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $moderator = User::factory()->staff()->create();
        $watcher = $this->rssUser();
        NotificationWatchPreset::factory()->create([
            'user_id' => $watcher->id,
            'name' => 'Danish subtitles',
            'filters' => ['subtitles' => 'da'],
        ]);
        $payload = $this->sampleTorrentPayload('Nordic.Upload.2026.1080p.WEB-DL.x264-GRP', 2048);

        $this->actingAs($uploader)->post(route('torrents.store'), [
            'name' => 'Nordic Upload',
            'title' => 'Nordic Upload',
            'type' => 'movie',
            'audio_language' => 'da',
            'subtitles' => 'da,no,sv',
            'torrent_file' => UploadedFile::fake()->createWithContent('nordic-upload.torrent', $payload, 'application/x-bittorrent'),
        ])->assertRedirect();

        $torrent = Torrent::query()->latest('id')->firstOrFail();
        app(PublishTorrentAction::class)->execute($torrent, $moderator);

        $response = $this->get(route('rss.feed', [
            'token' => $watcher->rss_token,
            'audio_language' => 'da',
        ]));

        $response->assertOk();
        $response->assertSee('Nordic Upload');
        $response->assertSee('Audio language: da');
        $this->assertDatabaseHas('torrent_watch_notifications', [
            'user_id' => $watcher->id,
            'torrent_id' => $torrent->id,
        ]);
        self::assertSame(1, TorrentWatchNotification::query()->count());
    }

    public function test_duplicate_info_hash_redirects_to_existing_record(): void
    {
        Storage::fake('torrents');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $payload = $this->sampleTorrentPayload('Duplicate Upload', 4096);

        $this->actingAs($user)->post(route('torrents.store'), [
            'name' => 'Duplicate Upload',
            'type' => 'movie',
            'torrent_file' => UploadedFile::fake()->createWithContent('dup.torrent', $payload, 'application/x-bittorrent'),
        ])->assertRedirect();

        $existing = Torrent::query()->firstOrFail();

        $response = $this->actingAs($user)->post(route('torrents.store'), [
            'name' => 'Duplicate Upload 2',
            'type' => 'movie',
            'torrent_file' => UploadedFile::fake()->createWithContent('dup2.torrent', $payload, 'application/x-bittorrent'),
        ]);

        $response->assertRedirect(route('torrents.show', $existing->slug));
        $response->assertSessionHas('status', 'Exact duplicate found; you were redirected to the existing torrent entry.');
    }

    public function test_ingest_duplicate_conflict_redirects_with_same_feedback_as_preflight_duplicate(): void
    {
        Storage::fake('torrents');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $payload = $this->sampleTorrentPayload('Duplicate Upload', 4096);

        $this->actingAs($user)->post(route('torrents.store'), [
            'name' => 'Duplicate Upload',
            'type' => 'movie',
            'torrent_file' => UploadedFile::fake()->createWithContent('dup.torrent', $payload, 'application/x-bittorrent'),
        ])->assertRedirect();

        $existing = Torrent::query()->firstOrFail();

        $this->mock(UploadPreflightContextBuilderContract::class, function ($mock): void {
            $mock->shouldReceive('forPayload')->andReturn(
                new UploadPreflightContext(
                    category: null,
                    type: 'movie',
                    resolution: null,
                    scene: null,
                    duplicate: false,
                    size: 4096,
                    isBanned: false,
                    isDisabled: false,
                    metadataComplete: true,
                    infoHash: null,
                    existingTorrentId: null,
                )
            );
        });

        $response = $this->actingAs($user)->post(route('torrents.store'), [
            'name' => 'Duplicate Upload 2',
            'type' => 'movie',
            'torrent_file' => UploadedFile::fake()->createWithContent('dup2.torrent', $payload, 'application/x-bittorrent'),
        ]);

        $response->assertRedirect(route('torrents.show', $existing->slug));
        $response->assertSessionHas('status', 'Exact duplicate found; you were redirected to the existing torrent entry.');
    }

    public function test_validation_errors_are_reported(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);

        $response = $this->actingAs($user)->post(route('torrents.store'), [
            'name' => '',
            'type' => 'movie',
        ]);

        $response->assertSessionHasErrors(['name', 'torrent_file']);
    }

    public function test_upload_page_renders_upgrade_warning_when_preflight_has_upgrade_available(): void
    {
        $response = $this->view('torrents.upload', [
            'categories' => collect(),
            'errors' => new ViewErrorBag,
            'releaseAdvice' => [
                'upgrade_available' => true,
                'best_version_torrent_id' => 1234,
                'best_version_is_current_upload' => false,
            ],
        ]);

        $response->assertSee('Possible upgrade already exists.');
        $response->assertSee('A technically stronger version is already visible in this release family.');
        $response->assertSee('Best current torrent ID: 1234');
    }

    public function test_upload_page_hides_upgrade_warning_when_preflight_has_no_upgrade(): void
    {
        $response = $this->view('torrents.upload', [
            'categories' => collect(),
            'errors' => new ViewErrorBag,
            'releaseAdvice' => [
                'upgrade_available' => false,
                'best_version_is_current_upload' => false,
            ],
        ]);

        $response->assertDontSee('Possible upgrade already exists.');
    }

    public function test_upload_page_shows_readiness_guide(): void
    {
        $response = $this->view('torrents.upload', [
            'categories' => collect(),
            'errors' => new ViewErrorBag,
            'releaseAdvice' => [],
        ]);

        $response->assertSeeText('Upload readiness guide');
        $response->assertSeeText('Metadata expected');
        $response->assertSeeText('After submit');
    }

    public function test_web_upload_endpoint_throttles_failed_uploads(): void
    {
        config()->set('security.rate_limits.torrent_upload', '1,1');

        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        RateLimiter::clear(sprintf('torrent-upload:user:%s', (string) $user->id));

        $this->actingAs($user)
            ->from(route('torrents.upload'))
            ->post(route('torrents.store'), [])
            ->assertRedirect(route('torrents.upload'));

        $this->actingAs($user)
            ->from(route('torrents.upload'))
            ->post(route('torrents.store'), [])
            ->assertTooManyRequests();
    }

    private function rssUser(int $uploadedBytes = 1_000_000, int $downloadedBytes = 1): User
    {
        $user = User::factory()->create(['role' => User::ROLE_UPLOADER]);
        $user->rotateRssToken();

        UserStat::query()->create([
            'user_id' => $user->id,
            'uploaded_bytes' => $uploadedBytes,
            'downloaded_bytes' => $downloadedBytes,
        ]);

        return $user->refresh();
    }

    private function sampleTorrentPayload(string $name, int $length): string
    {
        $bencode = app(\App\Services\BencodeService::class);

        return $bencode->encode([
            'announce' => 'http://localhost/announce',
            'info' => [
                'name' => $name,
                'private' => 1,
                'piece length' => 16384,
                'length' => $length,
                'pieces' => str_repeat('a', 20),
            ],
        ]);
    }
}

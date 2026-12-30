<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class ReleaseMigrationTest extends TestCase
{
    public function test_release_has_a_single_explicit_noninteractive_migration_step(): void
    {
        $this->assertFileExists(base_path('tools/release.sh'));
        $release = (string) file_get_contents(base_path('tools/release.sh'));
        $this->assertStringContainsString('set -eu', $release);
        $this->assertSame(1, substr_count($release, 'php artisan migrate --force --no-interaction'));
        $this->assertStringNotContainsString('migrate:fresh', $release);
        $this->assertStringNotContainsString('artisan migrate', (string) file_get_contents(base_path('tools/entrypoint.sh')));
    }
}

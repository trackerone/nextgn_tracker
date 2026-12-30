<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class ProductionWorkerTest extends TestCase
{
    public function test_worker_runs_as_a_dedicated_process(): void
    {
        $script = (string) file_get_contents(base_path('tools/entrypoint.sh'));
        $this->assertMatchesRegularExpression('/worker\)\s+exec php artisan queue:work\b/', $script);
        $this->assertStringContainsString('exec php artisan schedule:work', $script);
        $this->assertStringContainsString('exec frankenphp run', $script);
    }

    public function test_production_does_not_default_to_sync_jobs(): void
    {
        $script = (string) file_get_contents(base_path('tools/entrypoint.sh'));
        $this->assertStringContainsString('QUEUE_CONNECTION:-database', $script);
        $this->assertStringContainsString('export QUEUE_CONNECTION', $script);
        $this->assertLessThan(strpos($script, 'php artisan config:cache'), strpos($script, 'export QUEUE_CONNECTION'));
    }
}

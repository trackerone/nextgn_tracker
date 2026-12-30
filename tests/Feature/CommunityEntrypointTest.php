<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class CommunityEntrypointTest extends TestCase
{
    public function test_live_routes_use_blade_without_the_old_application_mount(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->assertFileDoesNotExist(resource_path('views/welcome.blade.php'));
        $this->assertFileExists(resource_path('views/forum/index.blade.php'));
    }

    public function test_the_shared_browser_bundle_does_not_import_inactive_community_clients(): void
    {
        $entry = (string) file_get_contents(resource_path('js/app.tsx'));
        $this->assertStringNotContainsString('components/forum/', $entry);
        $this->assertStringNotContainsString('components/pm/', $entry);
        $this->assertStringNotContainsString("getElementById('app')", $entry);
        $this->assertStringContainsString('RssDiscoverySuggestions', $entry);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Security;

use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class RequestGuardTest extends TestCase
{
    private string $logDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logDirectory = sys_get_temp_dir().'/nextgn-security-'.bin2hex(random_bytes(12));
        config(['logging.channels.security.path' => $this->logDirectory.'/security.log']);
        Log::forgetChannel('security');
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('security');
        File::deleteDirectory($this->logDirectory);

        parent::tearDown();
    }

    public function test_it_sanitizes_incoming_payloads(): void
    {
        $this->registerRequestGuardRoute('/__test/request-guard-sanitize');

        $response = $this->postJson('/__test/request-guard-sanitize', [
            'content' => "<script>alert('x')</script><strong>safe</strong>",
        ]);

        $response->assertOk()
            ->assertJson([
                'content' => '<strong>safe</strong>',
            ]);
    }

    public function test_it_rejects_malicious_payloads(): void
    {
        $this->registerRequestGuardRoute('/__test/request-guard-reject');

        $response = $this->postJson('/__test/request-guard-reject', [
            'content' => 'javascript:alert(1)',
        ]);

        $response->assertStatus(400);
    }

    public function test_password_is_opaque_and_never_appears_in_logs(): void
    {
        $this->registerRequestGuardRoute('/__test/request-guard-password-redaction');
        $marker = 'password-secret-'.bin2hex(random_bytes(12));
        $password = 'javascript:alert("'.$marker.'")';
        $messages = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$messages): void {
            $messages[] = [$event->message, $event->context];
        });

        $this->postJson('/__test/request-guard-password-redaction', ['password' => $password])
            ->assertOk()->assertJsonPath('password', $password);

        // A separate incident must still be logged without including the password.
        $this->postJson('/__test/request-guard-password-redaction', [
            'password' => $password,
            'content' => 'javascript:alert(1)',
        ])->assertStatus(400);

        $this->assertContains('request_guard.malicious_payload_detected', array_column($messages, 0));
        $this->assertStringNotContainsString($marker, print_r($messages, true));
        $this->assertStringNotContainsString($marker, $this->readSecurityLog());
    }

    #[DataProvider('sensitiveMaliciousPayloadProvider')]
    public function test_it_redacts_malicious_sensitive_payloads_from_security_logs(string $field): void
    {
        $this->registerRequestGuardRoute('/__test/request-guard-'.$field.'-redaction');

        $maliciousValue = 'javascript:alert("'.$field.'-secret")';

        $response = $this->postJson('/__test/request-guard-'.$field.'-redaction', [
            $field => $maliciousValue,
        ]);

        $response->assertStatus(400);

        $securityLog = $this->readSecurityLog();

        $this->assertStringNotContainsString($maliciousValue, $securityLog);
        $this->assertStringContainsString('"key":"'.$field.'"', $securityLog);
        $this->assertStringContainsString('"value":"[REDACTED]"', $securityLog);
        $this->assertStringContainsString('"redacted":true', $securityLog);
        $this->assertStringContainsString('sha256:'.hash('sha256', $maliciousValue), $securityLog);
        $this->assertStringContainsString('"length":'.strlen($maliciousValue), $securityLog);
    }

    public function test_it_preserves_truncated_non_sensitive_malicious_payload_logging(): void
    {
        $this->registerRequestGuardRoute('/__test/request-guard-non-sensitive-logging');

        $maliciousValue = 'javascript:'.str_repeat('a', 160);

        $response = $this->postJson('/__test/request-guard-non-sensitive-logging', [
            'content' => $maliciousValue,
        ]);

        $response->assertStatus(400);

        $securityLog = $this->readSecurityLog();

        $this->assertStringContainsString('"key":"content"', $securityLog);
        $this->assertStringContainsString(substr($maliciousValue, 0, 117).'...', $securityLog);
        $this->assertStringNotContainsString('"redacted":true', $securityLog);
        $this->assertStringNotContainsString(hash('sha256', $maliciousValue), $securityLog);
    }

    public function test_it_redacts_nested_sensitive_malicious_payloads_from_security_logs(): void
    {
        $this->registerRequestGuardRoute('/__test/request-guard-nested-redaction');

        $maliciousValue = 'javascript:alert("nested-token")';

        $response = $this->postJson('/__test/request-guard-nested-redaction', [
            'profile' => [
                'api_key' => $maliciousValue,
            ],
        ]);

        $response->assertStatus(400);

        $securityLog = $this->readSecurityLog();

        $this->assertStringContainsString('"key":"profile.api_key"', $securityLog);
        $this->assertStringNotContainsString($maliciousValue, $securityLog);
        $this->assertStringContainsString('"value":"[REDACTED]"', $securityLog);
        $this->assertStringContainsString('sha256:'.hash('sha256', $maliciousValue), $securityLog);
        $this->assertStringContainsString('"length":'.strlen($maliciousValue), $securityLog);
    }

    #[DataProvider('torrentUploadRouteProvider')]
    public function test_it_preserves_torrent_upload_language_metadata_for_validation_only(string $uri, string $routeName): void
    {
        $this->registerRequestGuardRoute($uri, $routeName);

        $response = $this->postJson($uri, [
            'language' => '<script>alert(1)</script>',
            'audio_language' => '<script>alert(1)</script>',
            'subtitle_language' => '<script>alert(1)</script>',
            'subtitles' => '<script>alert(1)</script>',
            'nested' => ['language' => '<script>alert(1)</script><strong>safe</strong>'],
            'description' => '<script>alert(1)</script><strong>safe</strong>',
        ]);

        $response->assertOk()
            ->assertJson([
                'language' => '<script>alert(1)</script>',
                'audio_language' => '<script>alert(1)</script>',
                'subtitle_language' => '<script>alert(1)</script>',
                'subtitles' => '<script>alert(1)</script>',
                'nested' => ['language' => '<strong>safe</strong>'],
                'description' => '<strong>safe</strong>',
            ]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function torrentUploadRouteProvider(): array
    {
        return [
            'web upload' => ['/torrents', 'torrents.store'],
            'api upload' => ['/api/uploads', 'api.uploads.store'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sensitiveMaliciousPayloadProvider(): array
    {
        return [
            'token' => ['token'],
            'secret' => ['secret'],
            'api_key' => ['api_key'],
            'passkey' => ['passkey'],
            'invite_code' => ['invite_code'],
        ];
    }

    private function registerRequestGuardRoute(string $uri, ?string $name = null): void
    {
        $route = Route::post($uri, function (Request $request) {
            return response()->json($request->all());
        });

        if ($name !== null) {
            $route->name($name);
        }
    }

    private function readSecurityLog(): string
    {
        $files = File::glob($this->logDirectory.'/security-*.log');
        $this->assertCount(1, $files);

        return File::get($files[0]);
    }
}

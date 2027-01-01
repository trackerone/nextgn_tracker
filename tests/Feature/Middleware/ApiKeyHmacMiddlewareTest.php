<?php

declare(strict_types=1);

namespace Tests\Feature\Middleware;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ApiKeyHmacMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_settings_are_absent(): void
    {
        $this->assertNull(config('security.api.allow_legacy_keys'));
        $this->assertNull(config('security.api.hmac_secret'));
    }

    public function test_query_is_bound_to_the_exact_request_target(): void
    {
        $key = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($key)->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();
        $target = '/api/user?b=1&a=x%20y&a=z';

        foreach (['/api/user', '/api/user?b=2&a=x%20y&a=z', '/api/user?a=x%20y&a=z&b=1', '/api/user?b=1&a=x+y&a=z'] as $signed) {
            $this->withHeaders($this->signedHeaders($key, $timestamp, target: $signed))
                ->getJson($target)->assertUnauthorized();
        }

        $this->withHeaders($this->signedHeaders($key, $timestamp, target: $target))
            ->getJson($target)->assertOk();
    }

    public function test_signed_request_allows_access(): void
    {
        $plainKey = ApiKey::generateKey();
        $apiKey = ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();

        $response = $this->withHeaders($this->signedHeaders($plainKey, $timestamp))
            ->getJson('/api/user');

        $response->assertOk();
        $this->assertSame($apiKey->user_id, $response->json('id'));
    }

    public function test_key_a_secret_cannot_sign_requests_for_key_b(): void
    {
        $plainKeyA = ApiKey::generateKey();
        $plainKeyB = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($plainKeyA)->for(User::factory())->create();
        ApiKey::factory()->withPlainKey($plainKeyB)->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();
        $keyASecret = ApiKey::hmacSigningSecretForPlaintext($plainKeyA);

        $this->assertIsString($keyASecret);

        $response = $this->withHeaders($this->signedHeaders($plainKeyB, $timestamp, $keyASecret))
            ->getJson('/api/user');

        $response->assertStatus(401)
            ->assertJson(['message' => 'Unauthorized.']);
    }

    public function test_invalid_api_key_is_rejected(): void
    {
        $plainKey = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();

        $response = $this->withHeaders($this->signedHeaders(ApiKey::generateKey(), $timestamp))
            ->getJson('/api/user');

        $response->assertStatus(401)
            ->assertJson(['message' => 'Unauthorized.']);
    }

    public function test_global_hmac_cannot_be_reenabled(): void
    {
        config(['security.api.hmac_secret' => 'test-secret', 'security.api.allow_legacy_keys' => true]);

        $plainKey = $this->legacyStructuredKey();
        [, , $prefix, $secret] = explode('_', $plainKey);
        ApiKey::factory()->for(User::factory())->create([
            'key_prefix' => $prefix, 'key_hash' => hash('sha256', $secret),
            'hmac_secret_hash' => null, 'hmac_version' => 'legacy-global',
        ]);
        $timestamp = (string) now()->getTimestamp();

        $response = $this->withHeaders($this->signedHeaders($plainKey, $timestamp, 'test-secret'))
            ->getJson('/api/user');

        $response->assertUnauthorized();
    }

    public function test_legacy_global_hmac_signature_format_is_rejected_when_legacy_compatibility_is_disabled(): void
    {
        config([
            'security.api.hmac_secret' => 'test-secret',
            'security.api.allow_legacy_keys' => false,
        ]);

        $plainKey = $this->legacyStructuredKey();
        [, , $prefix, $secret] = explode('_', $plainKey);
        ApiKey::factory()->for(User::factory())->create([
            'key_prefix' => $prefix, 'key_hash' => hash('sha256', $secret),
            'hmac_secret_hash' => null, 'hmac_version' => 'legacy-global',
        ]);
        $timestamp = (string) now()->getTimestamp();

        $this->withHeaders($this->signedHeaders($plainKey, $timestamp, 'test-secret'))
            ->getJson('/api/user')
            ->assertStatus(401)
            ->assertJson(['message' => 'Unauthorized.']);
    }

    public function test_prefix_lookup_and_hash_verification_allow_access(): void
    {
        $plainKey = ApiKey::generateKey();
        $attributes = ApiKey::hashedAttributesForPlaintext($plainKey);
        $hmacAttributes = ApiKey::hmacAttributesForPlaintext($plainKey);
        $apiKey = ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();

        $this->assertSame($attributes['key_prefix'], $apiKey->key_prefix);
        $this->assertSame($attributes['key_hash'], $apiKey->key_hash);
        $this->assertSame($hmacAttributes['hmac_secret_hash'], $apiKey->hmac_secret_hash);
        $this->assertSame('per-key', $apiKey->hmac_version);

        $response = $this->withHeaders($this->signedHeaders($plainKey, $timestamp))
            ->getJson('/api/user');

        $response->assertOk();
    }

    public function test_plaintext_key_is_rejected_without_upgrade(): void
    {
        config(['security.api.hmac_secret' => 'test-secret', 'security.api.allow_legacy_keys' => true]);

        $plainKey = bin2hex(random_bytes(32));
        $apiKey = ApiKey::factory()->state(['key' => $plainKey, 'key_prefix' => null, 'key_hash' => null, 'hmac_secret_hash' => null, 'hmac_version' => 'legacy-global'])->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();

        $response = $this->withHeaders($this->signedHeaders($plainKey, $timestamp, 'test-secret'))
            ->getJson('/api/user');

        $response->assertUnauthorized();

        $apiKey->refresh();
        $this->assertSame($plainKey, $apiKey->key);
        $this->assertNull($apiKey->key_hash);
    }

    public function test_legacy_plaintext_key_is_rejected_when_legacy_compatibility_is_disabled(): void
    {
        config([
            'security.api.hmac_secret' => 'test-secret',
            'security.api.allow_legacy_keys' => false,
        ]);

        $plainKey = bin2hex(random_bytes(32));
        ApiKey::factory()->state(['key' => $plainKey, 'key_prefix' => null, 'key_hash' => null, 'hmac_secret_hash' => null, 'hmac_version' => 'legacy-global'])->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();

        $this->withHeaders($this->signedHeaders($plainKey, $timestamp, 'test-secret'))
            ->getJson('/api/user')
            ->assertStatus(401)
            ->assertJson(['message' => 'Unauthorized.']);
    }

    public function test_rejected_plaintext_key_is_redacted_in_security_telemetry(): void
    {
        Log::spy();
        Log::shouldReceive('channel')->with('security')->andReturnSelf();
        config(['security.api.hmac_secret' => 'test-secret', 'security.api.allow_legacy_keys' => true]);

        $plainKey = bin2hex(random_bytes(32));
        ApiKey::factory()->state(['key' => $plainKey, 'key_prefix' => null, 'key_hash' => null, 'hmac_secret_hash' => null, 'hmac_version' => 'legacy-global'])->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();

        $this->withHeaders($this->signedHeaders($plainKey, $timestamp, 'test-secret'))
            ->getJson('/api/user')
            ->assertUnauthorized();

        Log::shouldHaveReceived('channel')->with('security')->atLeast()->once();
        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $context) use ($plainKey): bool {
                return $context['event_type'] === 'api_hmac_unknown_key_prefix'
                    && ! str_contains($message.json_encode($context, JSON_THROW_ON_ERROR), $plainKey);
            })->once();
    }

    public function test_old_timestamp_is_rejected(): void
    {
        config(['security.api.allowed_time_skew_seconds' => 300]);

        $plainKey = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = (string) now()->subSeconds(301)->getTimestamp();

        $response = $this->withHeaders($this->signedHeaders($plainKey, $timestamp))
            ->getJson('/api/user');

        $response->assertStatus(401)
            ->assertJson(['message' => 'Unauthorized.']);
    }

    public function test_future_timestamp_is_rejected(): void
    {
        // Freeze the clock so crossing a second boundary cannot make 301 seconds appear as 300.
        $this->freezeTime();

        config(['security.api.allowed_time_skew_seconds' => 300]);

        $plainKey = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = (string) now()->addSeconds(301)->getTimestamp();

        $response = $this->withHeaders($this->signedHeaders($plainKey, $timestamp))
            ->getJson('/api/user');

        $response->assertStatus(401)
            ->assertJson(['message' => 'Unauthorized.']);
    }

    public function test_missing_timestamp_is_rejected(): void
    {
        $plainKey = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();
        $headers = $this->signedHeaders($plainKey, $timestamp);
        unset($headers['X-Api-Timestamp']);

        $response = $this->withHeaders($headers)->getJson('/api/user');

        $response->assertStatus(401)
            ->assertJson(['message' => 'Unauthorized.']);
    }

    public function test_non_numeric_timestamp_is_rejected(): void
    {
        $plainKey = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = 'not-a-timestamp';

        $response = $this->withHeaders($this->signedHeaders($plainKey, $timestamp))
            ->getJson('/api/user');

        $response->assertStatus(401)
            ->assertJson(['message' => 'Unauthorized.']);
    }

    public function test_invalid_signature_is_rejected(): void
    {
        $plainKey = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();

        $response = $this->withHeaders([
            'X-Api-Key' => $plainKey,
            'X-Api-Timestamp' => $timestamp,
            'X-Api-Signature' => 'invalid',
        ])->getJson('/api/user');

        $response->assertStatus(401)
            ->assertJson(['message' => 'Unauthorized.']);
    }

    public function test_revoked_key_fails_authentication(): void
    {
        $plainKey = ApiKey::generateKey();
        $apiKey = ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();

        $apiKey->delete();

        $response = $this->withHeaders($this->signedHeaders($plainKey, $timestamp))
            ->getJson('/api/user');

        $response->assertStatus(401)
            ->assertJson(['message' => 'Unauthorized.']);
    }

    public function test_reused_nonce_is_rejected_for_same_api_key(): void
    {
        $plainKey = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();
        $headers = $this->signedHeaders($plainKey, $timestamp);

        $this->withHeaders($headers)->getJson('/api/user')->assertOk();
        $this->withHeaders($headers)->getJson('/api/user')
            ->assertStatus(401)
            ->assertJson(['message' => 'Unauthorized.']);
    }

    public function test_nonce_covers_inclusive_future_timestamp_window(): void
    {
        $this->freezeTime();
        config(['security.api.allowed_time_skew_seconds' => 300]);
        $key = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($key)->for(User::factory())->create();
        $headers = $this->signedHeaders($key, (string) now()->addSeconds(300)->timestamp);
        $this->withHeaders($headers)->getJson('/api/user')->assertOk();
        $this->travel(600)->seconds();
        $this->withHeaders($headers)->getJson('/api/user')->assertUnauthorized();
    }

    public function test_unhashed_key_counter_reports_remaining_keys(): void
    {
        ApiKey::factory()->state(['key' => bin2hex(random_bytes(32)), 'key_hash' => null])->for(User::factory())->create();
        ApiKey::factory()->state(['key' => bin2hex(random_bytes(32)), 'key_hash' => null])->for(User::factory())->create();
        ApiKey::factory()->withPlainKey(ApiKey::generateKey())->for(User::factory())->create();

        $this->assertSame(2, ApiKey::countUnhashedKeys());
    }

    public function test_same_request_with_different_nonce_is_accepted(): void
    {
        $plainKey = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();

        $this->withHeaders($this->signedHeaders($plainKey, $timestamp))->getJson('/api/user')->assertOk();
        $this->withHeaders($this->signedHeaders($plainKey, $timestamp))->getJson('/api/user')->assertOk();
    }

    public function test_missing_nonce_is_rejected(): void
    {
        $plainKey = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();
        $headers = $this->signedHeaders($plainKey, $timestamp);
        unset($headers['X-Api-Nonce']);

        $this->withHeaders($headers)->getJson('/api/user')
            ->assertStatus(401)
            ->assertJson(['message' => 'Unauthorized.']);
    }

    public function test_replay_protection_is_scoped_per_api_key(): void
    {
        $nonce = bin2hex(random_bytes(12));
        $timestamp = (string) now()->getTimestamp();

        $plainKeyA = ApiKey::generateKey();
        $plainKeyB = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($plainKeyA)->for(User::factory())->create();
        ApiKey::factory()->withPlainKey($plainKeyB)->for(User::factory())->create();

        $this->withHeaders($this->signedHeaders($plainKeyA, $timestamp, null, $nonce))->getJson('/api/user')->assertOk();
        $this->withHeaders($this->signedHeaders($plainKeyB, $timestamp, null, $nonce))->getJson('/api/user')->assertOk();
    }

    public function test_removed_nonce_setting_cannot_disable_replay_protection(): void
    {
        config(['security.api.require_nonce' => false]);

        $plainKey = ApiKey::generateKey();
        ApiKey::factory()->withPlainKey($plainKey)->for(User::factory())->create();
        $timestamp = (string) now()->getTimestamp();
        $signingSecret = ApiKey::hmacSigningSecretForPlaintext($plainKey);

        $this->assertIsString($signingSecret);

        $canonical = implode("\n", ['GET', '/api/user', $timestamp, '']);

        $this->withHeaders([
            'X-Api-Key' => $plainKey,
            'X-Api-Timestamp' => $timestamp,
            'X-Api-Signature' => hash_hmac('sha256', $canonical, $signingSecret),
        ])->getJson('/api/user')->assertUnauthorized();
    }

    /**
     * @return array<string, string>
     */
    private function signedHeaders(string $plainKey, string $timestamp, ?string $secret = null, ?string $nonce = null, string $target = '/api/user'): array
    {
        $nonce ??= bin2hex(random_bytes(12));
        $canonical = implode("\n", ['GET', $target, $timestamp, $nonce, '']);
        $signingSecret = $secret ?? ApiKey::hmacSigningSecretForPlaintext($plainKey);

        $this->assertIsString($signingSecret);

        return [
            'X-Api-Key' => $plainKey,
            'X-Api-Timestamp' => $timestamp,
            'X-Api-Nonce' => $nonce,
            'X-Api-Signature' => hash_hmac('sha256', $canonical, $signingSecret),
        ];
    }

    private function legacyStructuredKey(): string
    {
        return sprintf('ngn_live_%s_%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(32)));
    }
}

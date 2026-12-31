<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApiKey extends Model
{
    use HasFactory;

    private const KEY_ENVIRONMENT = 'live';

    private const PREFIX_BYTES = 4;

    private const KEY_SECRET_BYTES = 32;

    private const HMAC_SECRET_BYTES = 32;

    /** @var list<string>
     */
    protected $fillable = [
        'user_id',
        'key',
        'key_prefix',
        'key_hash',
        'hmac_secret_hash',
        'hmac_secret_fingerprint',
        'hmac_version',
        'label',
        'last_used_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'key',
        'key_hash',
        'hmac_secret_hash',
        'hmac_secret_fingerprint',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'last_used_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function generateKey(): string
    {
        return sprintf(
            'ngn_%s_%s_%s_%s',
            self::KEY_ENVIRONMENT,
            bin2hex(random_bytes(self::PREFIX_BYTES)),
            bin2hex(random_bytes(self::KEY_SECRET_BYTES)),
            bin2hex(random_bytes(self::HMAC_SECRET_BYTES)),
        );
    }

    /**
     * @return array{key_prefix: string, key_hash: string}
     */
    public static function hashedAttributesForPlaintext(string $plainKey): array
    {
        $parsed = self::parseStructuredKey($plainKey);

        if ($parsed === null) {
            throw new \InvalidArgumentException('Malformed API key.');
        }

        return [
            'key_prefix' => $parsed['prefix'],
            'key_hash' => self::hashSecret($parsed['key_secret']),
        ];
    }

    /**
     * @return array{hmac_secret_hash: string, hmac_secret_fingerprint: string, hmac_version: string}
     */
    public static function hmacAttributesForPlaintext(string $plainKey): array
    {
        $hmacSecret = self::hmacSigningSecretForPlaintext($plainKey);

        if ($hmacSecret === null) {
            throw new \InvalidArgumentException('Missing per-key signing secret.');
        }

        $secretHash = self::hashSecret($hmacSecret);

        return [
            'hmac_secret_hash' => $secretHash,
            'hmac_secret_fingerprint' => substr($secretHash, 0, 16),
            'hmac_version' => 'per-key',
        ];
    }

    public static function storageKeyForPlaintext(string $plainKey): string
    {
        return 'sha256:'.hash('sha256', $plainKey);
    }

    public static function findForPlaintext(string $plainKey): ?self
    {
        $parsed = self::parseStructuredKey($plainKey);
        if ($parsed === null) {
            return null;
        }
        $hash = self::hashSecret($parsed['key_secret']);

        /** @var iterable<self> $apiKeys */
        $apiKeys = self::query()
            ->where('key_prefix', $parsed['prefix'])
            ->where('hmac_version', 'per-key')
            ->get();

        foreach ($apiKeys as $apiKey) {
            if (is_string($apiKey->key_hash) && hash_equals($apiKey->key_hash, $hash)) {
                return $apiKey;
            }
        }

        return null;
    }

    public static function countUnhashedKeys(): int
    {
        return self::query()->whereNull('key_hash')->count();
    }

    public static function prefixForPlaintext(string $plainKey): ?string
    {
        return self::parseStructuredKey($plainKey)['prefix'] ?? null;
    }

    public static function hmacSigningSecretForPlaintext(string $plainKey): ?string
    {
        $parsed = self::parseStructuredKey($plainKey);

        return $parsed['hmac_secret'] ?? null;
    }

    public function hmacSecretMatchesPlaintext(string $plainKey): bool
    {
        $hmacSecret = self::hmacSigningSecretForPlaintext($plainKey);

        if ($hmacSecret === null || ! is_string($this->hmac_secret_hash)) {
            return false;
        }

        return hash_equals($this->hmac_secret_hash, self::hashSecret($hmacSecret));
    }

    private static function hashSecret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * @return array{prefix: string, key_secret: string, hmac_secret: string}|null
     */
    private static function parseStructuredKey(string $plainKey): ?array
    {
        $matches = [];
        if (preg_match('/^ngn_'.self::KEY_ENVIRONMENT.'_([a-f0-9]{8})_([a-f0-9]{64})_([a-f0-9]{64})$/D', $plainKey, $matches) !== 1) {
            return null;
        }

        return [
            'prefix' => $matches[1],
            'key_secret' => $matches[2],
            'hmac_secret' => $matches[3],
        ];
    }
}

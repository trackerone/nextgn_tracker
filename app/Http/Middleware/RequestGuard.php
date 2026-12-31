<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Security\SanitizationService;
use App\Support\Uploads\TorrentUploadRules;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class RequestGuard
{
    private const MALICIOUS_PATTERNS = [
        'javascript\s*:',
        'data\s*:\s*(?:text|application)/(?:html|javascript)\s*;base64',
        '"__proto__"\s*:',
        '(\{|\[)\s*\"(?:__proto__|constructor)\"',
    ];

    private const UPLOAD_METADATA_PRESERVED_FIELDS = [
        'nfo_text',
        'language',
        'audio_language',
        'subtitle_language',
        'subtitles',
    ];

    private const TRACKER_BINARY_FIELDS = [
        'info_hash',
        'peer_id',
    ];

    private const SENSITIVE_KEY_TERMS = [
        'password',
        'token',
        'secret',
        'api_key',
        'key',
        'credential',
        'invite',
        'invite_code',
        'passkey',
    ];

    public function __construct(
        private readonly SanitizationService $sanitizer,
    ) {}

    /**
     * @param  Closure(Request):Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        [$sanitized, $incidents] = $this->sanitizePayload(
            $request->all(),
            preserveUploadMetadata: $this->isTorrentUploadRequest($request),
            preserveTrackerBinaryFields: $this->isTrackerProtocolRequest($request),
        );

        if ($incidents !== []) {
            $this->logIncident($request, $incidents);

            abort(Response::HTTP_BAD_REQUEST, 'Malicious payload detected.');
        }

        $request->merge($sanitized);

        return $next($request);
    }

    /**
     * @param  array<mixed>  $payload
     * @param  array<int, string>  $keyPath
     * @return array{0: array<mixed>, 1: array<int, array<string, bool|int|string>>}
     */
    private function sanitizePayload(
        array $payload,
        array $keyPath = [],
        bool $sensitiveAncestor = false,
        bool $preserveUploadMetadata = false,
        bool $preserveTrackerBinaryFields = false,
    ): array {
        $sanitized = [];
        $incidents = [];

        foreach ($payload as $key => $value) {
            $currentKey = (string) $key;
            $currentPath = [...$keyPath, $currentKey];
            $isSensitive = $sensitiveAncestor || $this->isSensitiveKey($currentKey);

            if ($value instanceof UploadedFile) {
                $sanitized[$key] = $value;

                continue;
            }

            if (is_array($value)) {
                [$childSanitized, $childIncidents] = $this->sanitizePayload(
                    $value,
                    $currentPath,
                    $isSensitive,
                    $preserveUploadMetadata,
                    $preserveTrackerBinaryFields,
                );

                $sanitized[$key] = $childSanitized;
                $incidents = array_merge($incidents, $childIncidents);

                continue;
            }

            if (is_string($value)) {
                // Passwords are opaque. Even a sanitized verification fallback
                // would make multiple different strings valid for one hash.
                if (in_array($currentKey, ['password', 'password_confirmation', 'current_password'], true)) {
                    $sanitized[$key] = $value;

                    continue;
                }

                if ($this->shouldPreserveTrackerBinaryField($currentPath, $preserveTrackerBinaryFields)) {
                    $sanitized[$key] = $value;

                    continue;
                }

                if ($this->containsMaliciousPayload($value)) {
                    $incidents[] = $this->incidentForValue($currentPath, $value, $isSensitive);
                }

                if ($preserveUploadMetadata && $currentPath === ['description']
                    && mb_strlen($value) > TorrentUploadRules::descriptionLimit()) {
                    // Let the upload validator reject the original length before truncation.
                    $sanitized[$key] = $value;

                    continue;
                }

                if ($this->shouldPreserveUploadMetadataField($currentPath, $preserveUploadMetadata)) {
                    $sanitized[$key] = $value;

                    continue;
                }

                $sanitized[$key] = $this->sanitizer->sanitizeString($value);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return [$sanitized, $incidents];
    }

    private function isTorrentUploadRequest(Request $request): bool
    {
        if ($request->routeIs('torrents.store') || $request->routeIs('api.uploads.store')) {
            return true;
        }

        return $request->isMethod('POST')
            && ($request->is('torrents') || $request->is('api/uploads'));
    }

    private function isTrackerProtocolRequest(Request $request): bool
    {
        if ($request->routeIs('announce', 'scrape')) {
            return true;
        }

        return $request->isMethod('GET')
            && ($request->is('announce/*') || $request->is('scrape/*'));
    }

    /**
     * @param  array<int, string>  $keyPath
     */
    private function shouldPreserveUploadMetadataField(array $keyPath, bool $preserveUploadMetadata): bool
    {
        if (! $preserveUploadMetadata) {
            return false;
        }

        if (count($keyPath) !== 1) {
            return false;
        }

        return in_array($keyPath[0], self::UPLOAD_METADATA_PRESERVED_FIELDS, true);
    }

    /**
     * BitTorrent clients send these protocol values as percent-encoded binary.
     * They are length-validated by the tracker pipeline and must not be UTF-8 normalized.
     *
     * @param  array<int, string>  $keyPath
     */
    private function shouldPreserveTrackerBinaryField(array $keyPath, bool $preserveTrackerBinaryFields): bool
    {
        if (! $preserveTrackerBinaryFields || count($keyPath) !== 1) {
            return false;
        }

        return in_array($keyPath[0], self::TRACKER_BINARY_FIELDS, true);
    }

    private function containsMaliciousPayload(string $value): bool
    {
        foreach (self::MALICIOUS_PATTERNS as $pattern) {
            if (preg_match('~'.$pattern.'~i', $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $keyPath
     * @return array<string, bool|int|string>
     */
    private function incidentForValue(array $keyPath, string $value, bool $isSensitive): array
    {
        $incident = [
            'key' => implode('.', $keyPath),
        ];

        if (! $isSensitive) {
            $incident['value'] = $this->truncateForLog($value);

            return $incident;
        }

        $incident['value'] = '[REDACTED]';
        $incident['redacted'] = true;
        $incident['fingerprint'] = 'sha256:'.hash('sha256', $value);
        $incident['length'] = strlen($value);

        return $incident;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = Str::lower($key);

        foreach (self::SENSITIVE_KEY_TERMS as $term) {
            if (str_contains($normalized, $term)) {
                return true;
            }
        }

        return false;
    }

    private function truncateForLog(string $value): string
    {
        return Str::limit($value, 117, '...');
    }

    /**
     * @param  array<int, array<string, bool|int|string>>  $incidents
     */
    private function logIncident(Request $request, array $incidents): void
    {
        Log::channel('security')->warning('request_guard.malicious_payload_detected', [
            'path' => $request->path(),
            'method' => $request->method(),
            'ip' => $request->ip(),
            'incidents' => $incidents,
        ]);
    }
}

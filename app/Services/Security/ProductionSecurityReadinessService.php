<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\ApiKey;

final class ProductionSecurityReadinessService
{
    /**
     * @return array{passed: bool, checks: list<array{label: string, passed: bool, details: string}>}
     */
    public function evaluate(): array
    {
        $legacyPlaintextKeys = ApiKey::countLegacyPlaintextKeys();

        $sender = (string) config('mail.from.address');
        $host = trim((string) config('mail.mailers.smtp.host'));
        $port = filter_var(config('mail.mailers.smtp.port'), FILTER_VALIDATE_INT);
        $url = config('mail.mailers.smtp.url');
        $credentials = filled(config('mail.mailers.smtp.username')) === filled(config('mail.mailers.smtp.password'));
        if (filled($url)) {
            $parts = parse_url((string) $url);
            $host = $parts['host'] ?? '';
            $port = $parts['port'] ?? 587;
            $credentials = in_array($parts['scheme'] ?? '', ['smtp', 'smtps'], true)
                && filled($parts['user'] ?? null) === filled($parts['pass'] ?? null);
        }

        $checks = [
            $this->check(
                label: 'Production mail uses SMTP',
                passed: config('mail.default') === 'smtp' && config('mail.mailers.smtp.transport') === 'smtp',
                details: 'Set MAIL_MAILER=smtp. Log and array transports cannot deliver email.'
            ),
            $this->check(
                label: 'SMTP endpoint and credentials are configured',
                passed: $host !== '' && (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
                    || filter_var($host, FILTER_VALIDATE_IP) !== false)
                    && $port !== false && $port > 0 && $port <= 65535 && $credentials,
                details: 'Check MAIL_HOST, MAIL_PORT and credential pairing, or set a valid MAIL_URL.'
            ),
            $this->check(
                label: 'Mail sender is configured',
                passed: filter_var($sender, FILTER_VALIDATE_EMAIL) !== false
                    && ! str_ends_with(strtolower($sender), '.invalid') && filled(config('mail.from.name')),
                details: 'Set MAIL_FROM_ADDRESS and MAIL_FROM_NAME to a valid sender.'
            ),
            $this->check(
                label: 'Production hardening toggle is enabled',
                passed: (bool) config('security.production_hardening_enabled', false),
                details: 'Set NEXTGN_PRODUCTION_HARDENING=true for production deployments.'
            ),
            $this->check(
                label: 'Application environment is production',
                passed: (string) config('app.env') === 'production',
                details: sprintf('APP_ENV must be production, current value: %s.', (string) config('app.env'))
            ),
            $this->check(
                label: 'Debug mode is disabled',
                passed: (bool) config('app.debug') === false,
                details: 'APP_DEBUG must be false in production.'
            ),
            $this->check(
                label: 'API nonce protection is required',
                passed: (bool) config('security.api.require_nonce', true),
                details: 'Set API_REQUIRE_NONCE=true.'
            ),
            $this->check(
                label: 'Legacy API keys are disabled',
                passed: (bool) config('security.api.allow_legacy_keys', true) === false,
                details: 'Set SECURITY_API_ALLOW_LEGACY_KEYS=false.'
            ),
            $this->check(
                label: 'HMAC allowed skew is 120 seconds or less',
                passed: (int) config('security.api.allowed_time_skew_seconds', 120) <= 120,
                details: sprintf(
                    'Set API_ALLOWED_TIME_SKEW to 120 or lower, current value: %d.',
                    (int) config('security.api.allowed_time_skew_seconds', 120)
                )
            ),
            $this->check(
                label: 'No legacy plaintext API keys remain',
                passed: $legacyPlaintextKeys === 0,
                details: sprintf('Found %d legacy plaintext API key(s). Rotate or migrate them before production exposure.', $legacyPlaintextKeys)
            ),
        ];

        return [
            'passed' => collect($checks)->every(fn (array $check): bool => $check['passed']),
            'checks' => $checks,
        ];
    }

    /**
     * @return array{label: string, passed: bool, details: string}
     */
    private function check(string $label, bool $passed, string $details): array
    {
        return [
            'label' => $label,
            'passed' => $passed,
            'details' => $details,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Tracker;

use App\Data\TrackerClientInfo;

class ClientValidator
{
    /**
     * @var array<string, string>
     */
    private const CODE_MAP = [
        'UT' => 'uTorrent',
        'qB' => 'qBittorrent',
        'TR' => 'Transmission',
        'DE' => 'Deluge',
        'lt' => 'rTorrent',
        'BI' => 'BiglyBT',
    ];

    public function validateClient(string $peerId, string $userAgent = ''): TrackerClientInfo
    {
        [$clientName, $clientVersion] = $this->extractClient($peerId);
        $clientName = $clientName !== '' ? $clientName : 'Unknown';

        $signature = trim($clientName.($clientVersion ? '/'.$clientVersion : ''));

        $allowedPatterns = config('tracker_clients.allowed_clients', []);
        $bannedPatterns = config('tracker_clients.banned_clients', []);
        $minVersions = config('tracker_clients.min_client_version', []);

        $isBanned = $this->matchesAny($signature, $bannedPatterns)
            || $this->matchesAny($peerId, $bannedPatterns)
            || $this->matchesAny($userAgent, $bannedPatterns);
        $isAllowed = $allowedPatterns === [] || $this->matchesAny($signature, $allowedPatterns);

        foreach ($minVersions as $product => $minimum) {
            if ($clientName === $product && ($clientVersion === null || version_compare($clientVersion, (string) $minimum, '<'))) {
                $isBanned = true;
            }

            // A newer User-Agent must never override an obsolete peer fingerprint.
            $pattern = '~^'.preg_quote((string) $product, '~').'/([0-9]+(?:\.[0-9]+)*)~i';
            if (preg_match($pattern, $userAgent, $match) === 1 && version_compare($match[1], (string) $minimum, '<')) {
                $isBanned = true;
            }
        }

        if ($isBanned) {
            $isAllowed = false;
        }

        return new TrackerClientInfo(
            clientName: $clientName,
            clientVersion: $clientVersion,
            isAllowed: $isAllowed,
            isBanned: $isBanned,
        );
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function extractClient(string $peerId): array
    {
        // Only the eight-byte fingerprint is text. The suffix is opaque binary.
        if (strlen($peerId) !== 20 || preg_match('/^-([A-Za-z]{2})([0-9][0-9A-Za-z]{3})-/', $peerId, $matches) !== 1) {
            return ['', null];
        }

        $code = $matches[1];
        $name = self::CODE_MAP[$code] ?? '';
        if ($name === '') {
            return ['', null];
        }

        $digits = $matches[2];
        if ($code === 'lt') {
            if (! ctype_xdigit($digits)) {
                return ['', null];
            }

            // Rakshasa libtorrent uses hex minor and patch bytes.
            return [$name, '0.'.hexdec(substr($digits, 0, 2)).'.'.hexdec(substr($digits, 2))];
        }

        // Transmission, Deluge and uTorrent reserve the final byte for a release marker.
        $version = in_array($code, ['TR', 'DE', 'UT'], true) ? substr($digits, 0, 3) : $digits;
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $parts = array_map(static fn (string $digit): int => (int) strpos($alphabet, $digit), str_split($version));

        return [$name, implode('.', $parts)];
    }

    /**
     * @param  array<int, string>  $patterns
     */
    private function matchesAny(string $value, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (@preg_match($pattern, $value) === 1) {
                return true;
            }
        }

        return false;
    }
}

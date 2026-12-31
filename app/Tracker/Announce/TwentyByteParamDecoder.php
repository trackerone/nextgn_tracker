<?php

declare(strict_types=1);

namespace App\Tracker\Announce;

final class TwentyByteParamDecoder
{
    public function decode(string $value): ?string
    {
        // Laravel already decoded the query. A binary ID can contain literal %XX bytes.
        if (strlen($value) === 20) {
            return $value;
        }

        if (preg_match('/\A[0-9a-fA-F]{40}\z/', $value) === 1) {
            $bin = hex2bin($value);

            return $bin === false ? null : $bin;
        }

        if (preg_match('/%[0-9A-Fa-f]{2}/', $value) === 1) {
            $decoded = rawurldecode($value);

            return strlen($decoded) === 20 ? $decoded : null;
        }

        return null;
    }
}

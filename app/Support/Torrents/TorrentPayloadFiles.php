<?php

declare(strict_types=1);

namespace App\Support\Torrents;

use App\Support\Uploads\UploadTextEncoding;
use InvalidArgumentException;

final class TorrentPayloadFiles
{
    /**
     * @param  array<string, mixed>  $info
     * @return array{count: int, size: int}
     */
    public static function stats(array $info): array
    {
        foreach (['name', 'name.utf-8'] as $key) {
            if (array_key_exists($key, $info)) {
                self::validatePath([$info[$key]]);
            }
        }

        if (array_key_exists('length', $info)) {
            if (array_key_exists('files', $info) || ! is_int($info['length']) || $info['length'] < 0) {
                throw new InvalidArgumentException('Invalid single-file torrent length.');
            }

            return ['count' => 1, 'size' => $info['length']];
        }

        $files = $info['files'] ?? null;
        if (! is_array($files) || ! array_is_list($files) || $files === []) {
            throw new InvalidArgumentException('Torrent files metadata is missing.');
        }

        $count = 0;
        $size = 0;

        foreach ($files as $file) {
            if (! is_array($file) || ! is_int($file['length'] ?? null) || $file['length'] < 0) {
                throw new InvalidArgumentException('Invalid torrent file length.');
            }

            self::validatePath($file['path'] ?? null);
            if (array_key_exists('path.utf-8', $file)) {
                self::validatePath($file['path.utf-8']);
            }

            if (! self::isPadding($file)) {
                if ($file['length'] > PHP_INT_MAX - $size) {
                    throw new InvalidArgumentException('Torrent size exceeds supported range.');
                }
                $count++;
                $size += $file['length'];
            }
        }

        return ['count' => $count, 'size' => $size];
    }

    private static function validatePath(mixed $path): void
    {
        if (! is_array($path) || ! array_is_list($path) || $path === []) {
            throw new InvalidArgumentException('Invalid torrent file path.');
        }
        foreach ($path as $part) {
            if (! is_string($part) || $part === '' || $part === '.' || $part === '..'
                || strpbrk($part, "/\\\0") !== false) {
                throw new InvalidArgumentException('Invalid torrent path segment.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $info
     * @return list<array{path: string, size: int}>
     */
    public static function listing(array $info): array
    {
        self::stats($info);
        $files = $info['files'] ?? [['path' => [$info['name.utf-8'] ?? $info['name'] ?? null], 'length' => $info['length'] ?? null]];
        $listing = [];

        foreach (is_array($files) ? $files : [] as $file) {
            if (! is_array($file) || self::isPadding($file) || ! is_int($file['length'] ?? null)) {
                continue;
            }

            $path = $file['path.utf-8'] ?? $file['path'] ?? null;
            if (! is_array($path) || $path === [] || count(array_filter($path, 'is_string')) !== count($path)) {
                continue;
            }

            $listing[] = ['path' => UploadTextEncoding::toUtf8(implode('/', $path)), 'size' => $file['length']];
        }

        return $listing;
    }

    /** @param  array<array-key, mixed>  $file */
    private static function isPadding(array $file): bool
    {
        $attributes = $file['attr'] ?? '';
        $path = $file['path'] ?? [];

        return (is_string($attributes) && str_contains($attributes, 'p'))
            || (is_array($path) && count($path) === 2 && ($path[0] ?? null) === '.pad'
                && is_string($path[1] ?? null) && ctype_digit($path[1]));
    }
}

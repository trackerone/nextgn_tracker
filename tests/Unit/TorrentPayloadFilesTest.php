<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Torrents\TorrentPayloadFiles;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TorrentPayloadFilesTest extends TestCase
{
    public static function invalidFiles(): iterable
    {
        $file = ['path' => ['ok'], 'length' => 1];
        yield 'negative' => [['length' => -1]];
        yield 'oversized numeric string' => [['length' => '9223372036854775808']];
        yield 'negative file' => [['files' => [['length' => -1] + $file]]];
        yield 'overflow' => [['files' => [['length' => PHP_INT_MAX] + $file, $file]]];
        yield 'empty' => [['files' => []]];
        yield 'both modes' => [['length' => 1, 'files' => [$file]]];
        yield 'empty path' => [['files' => [['path' => []] + $file]]];
        yield 'hidden traversal' => [['files' => [['path' => ['..'], 'path.utf-8' => ['ok']] + $file]]];
        yield 'bad alternate path' => [['files' => [['path.utf-8' => ['..']] + $file]]];
        yield 'padding traversal' => [['files' => [['attr' => 'p', 'path' => ['..']] + $file, $file]]];
        yield 'unsafe root' => [['name' => '../root', 'length' => 1]];
        foreach (['.', '..', '', 'a/b', 'a\\b', "a\0b"] as $segment) {
            yield [['files' => [['path' => ['dir', $segment]] + $file]]];
        }
    }

    #[DataProvider('invalidFiles')]
    public function test_invalid_file_metadata_is_rejected(array $info): void
    {
        $this->expectException(InvalidArgumentException::class);
        TorrentPayloadFiles::stats($info);
    }

    public function test_listing_rejects_traversal(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TorrentPayloadFiles::listing(['files' => [['path' => ['..'], 'length' => 0]]]);
    }
}

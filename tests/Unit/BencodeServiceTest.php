<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\BencodeService;
use PHPUnit\Framework\TestCase;

class BencodeServiceTest extends TestCase
{
    public static function oversizedNumbers(): array
    {
        return [['i9223372036854775808e'], ['i-9223372036854775809e'], ['999999999999999999999:x']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('oversizedNumbers')]
    public function test_oversized_numbers_are_rejected(string $payload): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new BencodeService)->decode($payload);
    }

    public function test_integer_boundaries_round_trip(): void
    {
        $codec = new BencodeService;
        foreach ([PHP_INT_MIN, PHP_INT_MAX] as $limit) {
            $this->assertSame($limit, $codec->decode($codec->encode($limit)));
        }
    }

    public function test_duplicate_private_keys_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new BencodeService)->decode('d4:infod7:privatei0e7:privatei1eee');
    }

    public function test_it_encodes_scalars_and_lists(): void
    {
        $service = new BencodeService;

        $this->assertSame('i42e', $service->encode(42));
        $this->assertSame('4:test', $service->encode('test'));
        $this->assertSame('li1ei2ei3ee', $service->encode([1, 2, 3]));
    }

    public function test_it_encodes_dictionaries_sorted_by_key(): void
    {
        $service = new BencodeService;

        $payload = [
            'peers' => [],
            'interval' => 60,
            'complete' => 1,
        ];

        $this->assertSame('d8:completei1e8:intervali60e5:peerslee', $service->encode($payload));
    }

    public function test_decode_dictionary(): void
    {
        $service = new BencodeService;
        $payload = 'd4:name5:hello6:numberi42e4:listl5:items4:moreee';

        $decoded = $service->decode($payload);

        $this->assertSame([
            'name' => 'hello',
            'number' => 42,
            'list' => ['items', 'more'],
        ], $decoded);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\BencodeService;
use InvalidArgumentException;
use Tests\TestCase;

final class BencodeRoundTripTest extends TestCase
{
    public function test_empty_dictionary_remains_distinct_from_empty_list(): void
    {
        $codec = new BencodeService;
        foreach (['de', 'le', 'd1:ade1:blee'] as $wire) {
            $this->assertSame($wire, $codec->encode($codec->decode($wire)));
        }
    }

    public function test_numeric_v2_file_names_stay_dictionary_keys(): void
    {
        $codec = new BencodeService;
        foreach (['d9:file treed1:0d0:d6:lengthi7eeeee', 'd1:01:a1:11:be', 'd2:101:a1:21:be'] as $wire) {
            $this->assertSame($wire, $codec->encode($codec->decode($wire)));
        }
    }

    public function test_decode_depth_limit(): void
    {
        $codec = new BencodeService;
        $wire = str_repeat('l', 64).'i1e'.str_repeat('e', 64);
        $this->assertSame($wire, $codec->encode($codec->decode($wire)));
        $this->expectException(InvalidArgumentException::class);
        $codec->decode('d1:x'.$wire.'e');
    }

    public function test_encode_depth_limit(): void
    {
        $value = [];
        for ($i = 0; $i < 64; $i++) {
            $value = ['x' => $value];
        }
        $this->expectException(InvalidArgumentException::class);
        (new BencodeService)->encode($value);
    }
}

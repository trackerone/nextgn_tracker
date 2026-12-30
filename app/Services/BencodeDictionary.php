<?php

declare(strict_types=1);

namespace App\Services;

final readonly class BencodeDictionary
{
    /** @param array<array-key, mixed> $entries */
    public function __construct(public array $entries) {}
}

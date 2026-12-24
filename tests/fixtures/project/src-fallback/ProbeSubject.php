<?php

declare(strict_types=1);

namespace Fixture\Fallback;

// For phpunit.fallback-probe*.xml: the bootstrap calls either() and a data provider pick(), each so that the line runs
// but its comparison does not; the data provider of a class whose tests all run in processes of their own calls later().
final class ProbeSubject
{
    public function either(bool $first, int $n): bool
    {
        return $first || $n > 1;
    }

    public function pick(bool $first, int $n): bool
    {
        return $first && $n > 2;
    }

    public function later(int $n): int
    {
        return $n + 7;
    }

    public function add(int $a, int $b): int
    {
        return $a + $b;
    }
}

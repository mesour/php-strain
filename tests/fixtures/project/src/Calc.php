<?php

declare(strict_types=1);

namespace Fixture;

final class Calc
{
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }

    public function max(int $a, int $b): int
    {
        if ($a > $b) {
            return $a;
        }

        return $b;
    }

    public function both(bool $a, bool $b): bool
    {
        return $a && $b;
    }
}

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
        return $a && ($b === true);
    }

    // Reached only from a data provider of CalcTest.
    public function double(int $a): int
    {
        return $a * 2;
    }

    // Several mutants of the decrement (e.g. `-=` to `+=`) never leave the loop.
    public function spin(int $n): int
    {
        $steps = 0;
        while ($n > 0) {
            $n -= 1;
            $steps++;
        }

        return $steps;
    }

    // Negating the condition ends the whole process while a test is running.
    public function quit(bool $stop): string
    {
        if ($stop) {
            exit(0);
        }

        return 'running';
    }

    // Moving the index past the end only triggers a warning and yields null.
    public function head(array $items): mixed
    {
        return $items[0];
    }
}

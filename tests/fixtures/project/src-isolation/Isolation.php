<?php

declare(strict_types=1);

namespace Fixture;

// The source of the tests-isolation/ suites, which run its tests in separate processes.
final class Isolation
{
    // Called by tests-isolation/bootstrap.php with 1: negating the condition makes the bootstrap throw.
    public function boot(int $n): int
    {
        if ($n < 0) {
            throw new \LogicException('negative');
        }

        return $n;
    }

    public function add(int $a, int $b): int
    {
        return $a + $b;
    }

    // The tests never compare equal numbers, so `>` to `>=` escapes.
    public function max(int $a, int $b): int
    {
        if ($a > $b) {
            return $a;
        }

        return $b;
    }

    // Called by setUpBeforeClass() of the tests-isolation/BeforeClass*Test classes with 1: negating the condition
    // makes it throw.
    public function prepare(int $n): int
    {
        if ($n > 9) {
            throw new \LogicException('too large');
        }

        return $n;
    }

    // No test reaches it.
    public function unused(int $a): int
    {
        return $a - 1;
    }
}

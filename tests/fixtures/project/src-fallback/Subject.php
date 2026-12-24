<?php

declare(strict_types=1);

namespace Fixture\Fallback;

// The source of the tests-fallback/ suites, some of whose tests run in a separate PHPUnit process.
final class Subject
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

    public function double(int $n): int
    {
        return $n * 2;
    }

    // Reached only by the PHPT test tests-fallback/phpt/triple.phpt (and by the PHPUnit test of phpunit.fallback-phpt-twin.xml).
    public function triple(int $n): int
    {
        return $n * 3;
    }

    // Called by tests-fallback/outside/bootstrap.php with 1.
    public function boot(int $n): int
    {
        return $n - 1;
    }

    // Called by the data provider of tests-fallback/outside/OutsideTest.php.
    public function provide(int $n): int
    {
        return $n + 10;
    }
}

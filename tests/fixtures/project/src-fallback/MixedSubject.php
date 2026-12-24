<?php

declare(strict_types=1);

namespace Fixture\Fallback;

// The source of tests-fallback/mutate/ (phpunit.fallback-mutate.xml), whose mutants are decided by shared tests, by
// fallback tests or by both (tests/Cli/FallbackRunTest.php).
final class MixedSubject
{
    // The shared test kills Plus; fallback tests of both isolated classes reach it too.
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }

    // The shared test never passes 0, so only IsolatedMethodTest kills LessThan (<=).
    public function isNegative(int $n): bool
    {
        return $n < 0;
    }

    // Every test passes 0: Multiplication escapes the shared test and both isolated classes.
    public function twice(int $n): int
    {
        return $n * 2;
    }

    // Decrement ($n++) loops forever in the shared test and in IsolatedClassTest.
    public function countdown(int $n): int
    {
        while ($n > 0) {
            $n--;
        }

        return $n;
    }

    // Reached only by IsolatedClassTest.
    public function previous(int $n): int
    {
        return $n - 1;
    }

    // Called by the data provider of SharedTest only, outside of any test.
    public function seed(int $n): int
    {
        return $n + 100;
    }
}

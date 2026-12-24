<?php

declare(strict_types=1);

namespace Fixture\TestsWarm;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

final class WarmTest extends TestCase
{
    private static bool $registered = false;

    // Passes only the first time in a process, as a test registering something global would.
    public function testAddRegistersOnce(): void
    {
        // With FIXTURE_FALLBACK_FDS, also where the mutation phase records it after moving it to the fallback run.
        require_once dirname(__DIR__) . '/fallback-descriptors.php';
        \fixture_fallback_descriptors();
        if (self::$registered) {
            throw new \LogicException('already registered');
        }
        self::$registered = true;

        // Weak on purpose: no mutant of add() can fail it.
        self::assertIsInt((new Calc())->add(2, 3));
    }
}

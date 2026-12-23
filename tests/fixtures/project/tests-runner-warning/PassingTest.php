<?php

declare(strict_types=1);

namespace Fixture\TestsRunnerWarning;

use PHPUnit\Framework\TestCase;

/** A passing test, so that only what PHPUnit says about the configuration or the suite can fail the run. */
final class PassingTest extends TestCase
{
    public function testPasses(): void
    {
        self::assertTrue(true);
    }
}

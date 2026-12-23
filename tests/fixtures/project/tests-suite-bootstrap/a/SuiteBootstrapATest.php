<?php

declare(strict_types=1);

namespace Fixture\TestsSuiteBootstrap;

use PHPUnit\Framework\TestCase;

final class SuiteBootstrapATest extends TestCase
{
    /** The main bootstrap, then the bootstrap of this test's suite; not that of a suite that does not run. */
    public function testBootstrapsRanInOrder(): void
    {
        self::assertSame(['main', 'a'], $GLOBALS['fixtureBootstraps'] ?? []);
    }
}

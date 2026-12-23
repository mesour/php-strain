<?php

declare(strict_types=1);

namespace Fixture\TestsSuiteBootstrap;

use PHPUnit\Framework\TestCase;

/** In a test suite the configurations leave out (defaultTestSuite), so it never runs. */
final class SuiteBootstrapBTest extends TestCase
{
    public function testNeverRuns(): void
    {
        self::fail('the test suite "b" is not selected');
    }
}

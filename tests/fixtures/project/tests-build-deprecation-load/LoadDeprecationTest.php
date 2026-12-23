<?php

declare(strict_types=1);

namespace Fixture\TestsBuildDeprecationLoad;

use PHPUnit\Framework\TestCase;

// Raised while PHPUnit loads the test file, before any test runs.
trigger_error('deprecated while the test file is loaded', E_USER_DEPRECATED);

final class LoadDeprecationTest extends TestCase
{
    public function testFirst(): void
    {
        self::assertTrue(true);
    }

    public function testSecond(): void
    {
        self::assertTrue(true);
    }
}

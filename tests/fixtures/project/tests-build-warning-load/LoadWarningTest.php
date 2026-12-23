<?php

declare(strict_types=1);

namespace Fixture\TestsBuildWarningLoad;

use PHPUnit\Framework\TestCase;

// Raised while PHPUnit loads the test file, before any test runs.
trigger_error('warning while the test file is loaded', E_USER_WARNING);

final class LoadWarningTest extends TestCase
{
    public function testPasses(): void
    {
        self::assertTrue(true);
    }
}

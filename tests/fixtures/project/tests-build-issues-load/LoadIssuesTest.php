<?php

declare(strict_types=1);

namespace Fixture\TestsBuildIssuesLoad;

use PHPUnit\Framework\TestCase;

// Raised while PHPUnit loads the test file, before any test runs: a notice and a PHP warning.
trigger_error('notice while the test file is loaded', E_USER_NOTICE);
(static fn (array $values): mixed => $values['missing'])([]);

final class LoadIssuesTest extends TestCase
{
    public function testPasses(): void
    {
        self::assertTrue(true);
    }
}

<?php

declare(strict_types=1);

namespace Fixture\TestsBaseline;

use PHPUnit\Framework\TestCase;

/** A test whose deprecation is listed in the baseline (baseline.xml), so PHPUnit reports it as passing. */
final class BaselineTest extends TestCase
{
    public function testDeprecationInTheBaseline(): void
    {
        trigger_error('deprecation in the baseline', E_USER_DEPRECATED);

        self::assertTrue(true);
    }
}

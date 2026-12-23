<?php

declare(strict_types=1);

namespace Fixture\TestsErrorHandlerMutant;

use Fixture\WarningSource;
use PHPUnit\Framework\TestCase;

/** Runs under bootstrap-error-handler.php; unmutated, WarningSource raises no warning for these calls. */
final class WarningSourceTest extends TestCase
{
    public function testCheckOfOne(): void
    {
        WarningSource::check(1);

        self::assertTrue(true);
    }

    public function testFirstOfOne(): void
    {
        WarningSource::first([7]);

        self::assertTrue(true);
    }
}

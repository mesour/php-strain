<?php

declare(strict_types=1);

namespace Fixture\TestsSuppressedDeprecation;

use PHPUnit\Framework\TestCase;

/** A deprecation suppressed with @: PHPUnit drops it unless the configuration says to ignore the suppression. */
final class SuppressedDeprecationTest extends TestCase
{
    public function testSuppressedDeprecation(): void
    {
        @trigger_error('suppressed deprecation', E_USER_DEPRECATED);

        self::assertTrue(true);
    }
}

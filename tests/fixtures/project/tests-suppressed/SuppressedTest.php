<?php

declare(strict_types=1);

namespace Fixture\TestsSuppressed;

use PHPUnit\Framework\TestCase;

/** Warnings suppressed with @: PHPUnit drops them unless the configuration says to ignore the suppression. */
final class SuppressedTest extends TestCase
{
    public function testSuppressedUserWarning(): void
    {
        @trigger_error('suppressed user warning', E_USER_WARNING);

        self::assertTrue(true);
    }

    public function testSuppressedPhpWarning(): void
    {
        $values = [];

        self::assertNull(@$values['missing']);
    }
}

<?php

declare(strict_types=1);

namespace Fixture\TestsRestrictDeprecations;

use Fixture\Legacy;
use PHPUnit\Framework\TestCase;

/** One deprecation raised in this file, outside <source>, and one raised in src/, inside it. */
final class RestrictDeprecationsTest extends TestCase
{
    public function testDeprecationOutsideTheSource(): void
    {
        trigger_error('deprecation outside the source', E_USER_DEPRECATED);

        self::assertTrue(true);
    }

    public function testDeprecationInsideTheSource(): void
    {
        self::assertSame(6, Legacy::capped(3));
    }
}

<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackFilter;

use PHPUnit\Framework\TestCase;

// Its name has FooTest's as a prefix, and it has a method FooTest has too.
final class FooTestCase extends TestCase
{
    public function testSame(): void
    {
        self::assertTrue(true);
    }

    public function testValue(): void
    {
        self::assertTrue(true);
    }
}

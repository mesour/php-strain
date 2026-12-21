<?php

declare(strict_types=1);

namespace Fixture\TestsOutcomes;

use PHPUnit\Framework\TestCase;

final class BrokenClassTearDownTest extends TestCase
{
    public static function tearDownAfterClass(): void
    {
        throw new \RuntimeException('class teardown broke');
    }

    public function testFirst(): void
    {
        self::assertTrue(true);
    }

    public function testSecond(): void
    {
        self::assertTrue(true);
    }
}

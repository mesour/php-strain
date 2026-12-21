<?php

declare(strict_types=1);

namespace Fixture\TestsOutcomes;

use PHPUnit\Framework\TestCase;

final class BrokenClassSetUpTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        throw new \RuntimeException('class fixture broke');
    }

    public function testNeverReached(): void
    {
        self::assertTrue(true);
    }
}

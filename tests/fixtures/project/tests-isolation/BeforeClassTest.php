<?php

declare(strict_types=1);

namespace Fixture\TestsIsolation;

use Fixture\Isolation;
use PHPUnit\Framework\TestCase;

// A class whose setUpBeforeClass() calls into the source, its tests run in PHPUnit's process.
final class BeforeClassTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        (new Isolation())->prepare(1);
    }

    public function testAdd(): void
    {
        self::assertSame(5, (new Isolation())->add(2, 3));
    }

    public function testMax(): void
    {
        self::assertSame(3, (new Isolation())->max(3, 2));
    }
}

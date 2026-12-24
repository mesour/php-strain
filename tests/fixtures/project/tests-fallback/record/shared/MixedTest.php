<?php

declare(strict_types=1);

namespace Fixture\TestsFallbackRecord;

use Fixture\Fallback\Subject;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;

// The classes of tests-fallback/record/isolated/ without process isolation, so the shared process runs every test.
final class MixedTest extends TestCase
{
    public function testAddAlone(): void
    {
        self::assertSame(2, (new Subject())->add(1, 1));
    }

    public function testMax(): void
    {
        self::assertSame(3, (new Subject())->max(3, 2));
    }

    // In tests-fallback/record/isolated/ it depends on a test of a separate process.
    #[Depends('testAddAlone')]
    public function testDoubleAfterAdd(): void
    {
        self::assertSame(6, (new Subject())->double(3));
    }

    #[Depends('testMax')]
    public function testDoubleAfterMax(): void
    {
        self::assertSame(8, (new Subject())->double(4));
    }
}

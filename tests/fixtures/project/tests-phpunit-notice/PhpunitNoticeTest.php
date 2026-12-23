<?php

declare(strict_types=1);

namespace Fixture\TestsPhpunitNotice;

use PHPUnit\Framework\TestCase;

/** PHPUnit 12 raises a PHPUnit notice for a mock object without expectations; PHPUnit 11 does not. */
final class PhpunitNoticeTest extends TestCase
{
    public function testMockWithoutExpectations(): void
    {
        $countable = $this->createMock(\Countable::class);

        self::assertSame(0, $countable->count());
    }

    public function testWithoutNotice(): void
    {
        self::assertTrue(true);
    }
}

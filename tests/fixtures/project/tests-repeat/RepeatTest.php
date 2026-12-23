<?php

declare(strict_types=1);

namespace Fixture\TestsRepeat;

use PHPUnit\Framework\Attributes\Repeat;
use PHPUnit\Framework\TestCase;

/** #[Repeat] is new in PHPUnit 13; older majors ignore the unknown attribute and run the test once. */
final class RepeatTest extends TestCase
{
    #[Repeat(3)]
    public function testRepeated(): void
    {
        self::assertTrue(true);
    }

    public function testOnce(): void
    {
        self::assertTrue(true);
    }
}

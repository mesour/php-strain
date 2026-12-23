<?php

declare(strict_types=1);

namespace Fixture\TestsIgnorePhpunitWarnings;

use PHPUnit\Framework\Attributes\IgnorePhpunitWarnings;
use PHPUnit\Framework\TestCase;

/**
 * Two output expectations make PHPUnit 12 raise a PHPUnit warning, comparing closures makes PHPUnit 13 raise one.
 * #[IgnorePhpunitWarnings] is new in PHPUnit 12; older majors ignore the unknown attribute.
 */
final class IgnorePhpunitWarningsTest extends TestCase
{
    #[IgnorePhpunitWarnings]
    public function testIgnoresItsPhpunitWarning(): void
    {
        $this->expectOutputString('out');
        $this->expectOutputString('out');
        self::assertEquals(self::closure(), self::closure());

        echo 'out';
    }

    public function testKeepsItsPhpunitWarning(): void
    {
        $this->expectOutputString('out');
        $this->expectOutputString('out');
        self::assertEquals(self::closure(), self::closure());

        echo 'out';
    }

    /** A new closure object at each call; two of them are equal. */
    private static function closure(): \Closure
    {
        return static fn (): int => 1;
    }
}

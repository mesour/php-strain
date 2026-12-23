<?php

declare(strict_types=1);

namespace Fixture\TestsIgnorePhpunitWarnings;

use PHPUnit\Framework\Attributes\IgnorePhpunitWarnings;
use PHPUnit\Framework\TestCase;

/**
 * Two output expectations make PHPUnit raise a PHPUnit warning. #[IgnorePhpunitWarnings] is new in PHPUnit 12;
 * older majors ignore the unknown attribute.
 */
final class IgnorePhpunitWarningsTest extends TestCase
{
    #[IgnorePhpunitWarnings]
    public function testIgnoresItsPhpunitWarning(): void
    {
        $this->expectOutputString('out');
        $this->expectOutputString('out');

        echo 'out';
    }

    public function testKeepsItsPhpunitWarning(): void
    {
        $this->expectOutputString('out');
        $this->expectOutputString('out');

        echo 'out';
    }
}

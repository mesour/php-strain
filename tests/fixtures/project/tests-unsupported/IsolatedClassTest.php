<?php

declare(strict_types=1);

namespace Fixture\TestsUnsupported;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[RunClassInSeparateProcess]
final class IsolatedClassTest extends TestCase
{
    public function testAdd(): void
    {
        self::assertSame(5, (new Calc())->add(2, 3));
    }
}

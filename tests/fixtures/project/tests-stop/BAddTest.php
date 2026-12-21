<?php

declare(strict_types=1);

namespace Fixture\TestsStop;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

final class BAddTest extends TestCase
{
    public function testAdd(): void
    {
        self::assertSame(5, (new Calc())->add(2, 3));
    }
}

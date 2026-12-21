<?php

declare(strict_types=1);

namespace Fixture\TestsUnsupported;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class IsolatedTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testAddInItsOwnProcess(): void
    {
        self::assertSame(5, (new Calc())->add(2, 3));
    }

    public function testAdd(): void
    {
        self::assertSame(5, (new Calc())->add(2, 3));
    }
}

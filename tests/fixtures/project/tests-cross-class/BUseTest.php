<?php

declare(strict_types=1);

namespace Fixture\TestsCrossClass;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\DependsExternal;
use PHPUnit\Framework\TestCase;

/**
 * Quick, but declares a dependency on the slow test of another class, so it is left out with it. Its class is
 * the cheaper one; PHPUnit skips it unless the dependency's class ran before it in the same process.
 */
final class BUseTest extends TestCase
{
    #[DependsExternal(ADepTest::class, 'testSlow')]
    public function testQuick(): void
    {
        self::assertSame(3, (new Calc())->max(3, 1));
        self::assertSame(4, (new Calc())->max(1, 4));
    }
}

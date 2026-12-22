<?php

declare(strict_types=1);

namespace Fixture\TestsWarmSlow;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Marker.php';

final class SlowTest extends TestCase
{
    public function testSlow(): void
    {
        Marker::note('slow');
        usleep(250_000);

        self::assertSame(5, (new Calc())->add(2, 3));
    }

    #[Depends('testSlow')]
    public function testDependsOnSlow(): void
    {
        Marker::note('dependent');

        self::assertSame(7, (new Calc())->add(3, 4));
    }
}

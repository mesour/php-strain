<?php

declare(strict_types=1);

namespace Fixture\TestsWarmSlow;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Marker.php';

final class FastTest extends TestCase
{
    public function testFast(): void
    {
        Marker::note('fast');

        self::assertIsInt((new Calc())->add(1, 1));
    }
}

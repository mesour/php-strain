<?php

declare(strict_types=1);

namespace Fixture\TestsWarmupFails;

use Fixture\Calc;
use PHPUnit\Framework\TestCase;

final class FailsWhenMutatingTest extends TestCase
{
    // Stands for a mutation variant that misbehaves with no mutant active: it fails only in the mutation run.
    public function testAdd(): void
    {
        self::assertNotContains('mutate', $_SERVER['argv'] ?? []);
        self::assertSame(5, (new Calc())->add(2, 3));
    }
}

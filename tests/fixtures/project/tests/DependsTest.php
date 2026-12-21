<?php

declare(strict_types=1);

namespace Fixture\Tests;

use Fixture\Calc;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;

final class DependsTest extends TestCase
{
    public function testProducer(): int
    {
        $sum = (new Calc())->add(1, 2);
        self::assertSame(3, $sum);

        return $sum;
    }

    #[Depends('testProducer')]
    public function testConsumer(int $sum): int
    {
        self::assertSame(3, $sum);

        return $sum * 2;
    }

    #[Depends('testConsumer')]
    public function testSecondConsumer(int $doubled): void
    {
        self::assertSame(6, $doubled);
    }

    public function testIndependent(): void
    {
        self::assertSame(1, (new Calc())->max(1, 0));
    }
}

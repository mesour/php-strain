<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use Strain\Runtime\M;

final class MTest extends TestCase
{
    protected function tearDown(): void
    {
        M::$id = 0;
        M::takeHits();
        M::takeProbes();
    }

    public function testHitReturnsFalseAndRecordsUniqueIdsOnce(): void
    {
        self::assertFalse(M::hit(3, 5));
        self::assertFalse(M::hit(3));

        self::assertSame([3, 5], M::takeHits());
        self::assertSame([], M::takeHits());
    }

    public function testProbesAreRecordedUniqueAndDrained(): void
    {
        M::probe(7);
        M::probe(2);
        M::probe(7);

        self::assertSame([7, 2], M::takeProbes());
        self::assertSame([], M::takeProbes());
    }

    public function testHitsAndProbesAreIndependent(): void
    {
        M::hit(1);
        M::probe(2);

        self::assertSame([1], M::takeHits());
        self::assertSame([2], M::takeProbes());
    }

    public function testNoMutantIsActiveByDefault(): void
    {
        self::assertSame(0, M::$id);
    }
}

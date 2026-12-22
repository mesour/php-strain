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
        M::take();
    }

    public function testTakeReturnsSortedUniqueHitsAndProbesAndEmptiesTheArray(): void
    {
        self::assertFalse(M::$r[5] = M::$r[3] = false);
        M::$r[-7] = true;
        self::assertFalse(M::$r[3] = false);
        M::$r[-2] = true;
        M::$r[-7] = true;

        self::assertSame(['hits' => [3, 5], 'probes' => [2, 7]], M::take());
        self::assertSame([], M::$r);
        self::assertSame(['hits' => [], 'probes' => []], M::take());
    }

    public function testHitsAndProbesOfTheSameNumberAreIndependent(): void
    {
        M::$r[1] = false;
        M::$r[-2] = true;
        M::$r[-1] = true;

        self::assertSame(['hits' => [1], 'probes' => [1, 2]], M::take());
    }

    /** A reference bound before take() (a function still on the stack) must write into what the next take() sees. */
    public function testReferenceBoundBeforeTakeKeepsWritingIntoTheArray(): void
    {
        $r = &M::$r;
        $r[4] = false;
        self::assertSame(['hits' => [4], 'probes' => []], M::take());

        $r[9] = false;
        $r[-3] = true;
        self::assertSame(['hits' => [9], 'probes' => [3]], M::take());

        $suspended = (static function (): \Generator {
            $r = &M::$r;
            $r[-1] = true;
            yield;
            $r[-2] = true;
        })();
        $suspended->current();
        self::assertSame(['hits' => [], 'probes' => [1]], M::take());
        $suspended->next();
        self::assertSame(['hits' => [], 'probes' => [2]], M::take());
    }

    public function testNoMutantIsActiveByDefault(): void
    {
        self::assertSame(0, M::$id);
    }
}

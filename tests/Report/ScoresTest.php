<?php

declare(strict_types=1);

namespace Strain\Tests\Report;

use PHPUnit\Framework\TestCase;
use Strain\Report\Scores;

final class ScoresTest extends TestCase
{
    public function testFormulas(): void
    {
        $states = array_merge(
            array_fill(0, 6, 'killed'), array_fill(6, 2, 'escaped'), ['timeout'], ['uncovered'],
            array_fill(10, 3, 'unsupported'), ['out-of-reach'],
        );

        $scores = Scores::from($states);

        self::assertSame(10, $scores->total);
        self::assertSame(6, $scores->killed);
        self::assertSame(2, $scores->escaped);
        self::assertSame(1, $scores->timedOut);
        self::assertSame(0, $scores->errored);
        self::assertSame(1, $scores->notCovered);
        self::assertSame(3, $scores->unsupported);
        self::assertSame(1, $scores->outOfReach);
        self::assertSame(70.0, $scores->msi);
        self::assertSame(77.78, $scores->coveredMsi);
        self::assertSame(90.0, $scores->mutationCodeCoverage);
    }

    public function testErrorsCountAsDetected(): void
    {
        self::assertSame(50.0, Scores::from(['error', 'escaped'])->msi);
    }

    public function testEmptyAndAllSkippedInputGiveZeros(): void
    {
        foreach ([[], ['unsupported', 'out-of-reach']] as $states) {
            $scores = Scores::from($states);
            self::assertSame(0, $scores->total);
            self::assertSame(0.0, $scores->msi);
            self::assertSame(0.0, $scores->coveredMsi);
            self::assertSame(0.0, $scores->mutationCodeCoverage);
        }
    }

    public function testNothingCoveredGivesZeroCoveredMsi(): void
    {
        $scores = Scores::from(['uncovered', 'uncovered']);

        self::assertSame(0.0, $scores->coveredMsi);
        self::assertSame(0.0, $scores->mutationCodeCoverage);
    }
}

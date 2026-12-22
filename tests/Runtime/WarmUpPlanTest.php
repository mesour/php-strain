<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use Strain\Runtime\WarmUpPlan;

final class WarmUpPlanTest extends TestCase
{
    /**
     * @param list<string> $depends
     * @return array<string, mixed>
     */
    private static function test(string $class, float $ms, array $depends = []): array
    {
        return ['class' => $class, 'ms' => $ms, 'points' => [], 'probes' => [], 'depends' => $depends];
    }

    /**
     * @param array<string, array<string, mixed>> $tests
     * @param array<string, float> $overheads class => overheadMs
     * @return array<string, mixed>
     */
    private static function recording(array $tests, array $overheads = []): array
    {
        $classes = [];
        foreach ($tests as $test) {
            $classes[$test['class']] = ['overheadMs' => $overheads[$test['class']] ?? 0.0];
        }

        return ['tests' => $tests, 'classes' => $classes, 'outsidePoints' => []];
    }

    public function testTheDefaultThresholdIsOneSecond(): void
    {
        self::assertSame(1.0, WarmUpPlan::MAX_TEST_SECONDS);
    }

    public function testATestOverTheThresholdIsLeftOut(): void
    {
        $recording = self::recording([
            'A::fast' => self::test('A', 10.0),
            'A::slow' => self::test('A', 1000.5),
            'A::alsoFast' => self::test('A', 999.0),
        ]);

        self::assertSame(['A' => ['A::fast', 'A::alsoFast']], WarmUpPlan::select($recording));
    }

    public function testATestExactlyAtTheThresholdIsKept(): void
    {
        $recording = self::recording(['A::edge' => self::test('A', 1000.0)]);

        self::assertSame(['A' => ['A::edge']], WarmUpPlan::select($recording));
    }

    public function testTheThresholdIsInSeconds(): void
    {
        $recording = self::recording([
            'A::t50' => self::test('A', 50.0),
            'A::t250' => self::test('A', 250.0),
        ]);

        self::assertSame(['A' => ['A::t50']], WarmUpPlan::select($recording, 0.2));
    }

    public function testTestsDependingOnALeftOutTestAreLeftOutEvenIndirectly(): void
    {
        $recording = self::recording([
            'A::slow' => self::test('A', 5000.0),
            'A::direct' => self::test('A', 1.0, ['A::slow']),
            // Only its direct dependency is named: the chain must still be followed.
            'B::indirect' => self::test('B', 1.0, ['A::direct']),
            'B::other' => self::test('B', 1.0),
            'B::onFast' => self::test('B', 1.0, ['B::other']),
        ]);

        self::assertSame(['B' => ['B::other', 'B::onFast']], WarmUpPlan::select($recording));
    }

    public function testADependencyListedBeforeTheSlowTestStillFollowsIt(): void
    {
        $recording = self::recording([
            'A::first' => self::test('A', 1.0, ['A::middle']),
            'A::middle' => self::test('A', 1.0, ['A::slow']),
            'A::slow' => self::test('A', 5000.0),
            'A::fine' => self::test('A', 1.0),
        ]);

        self::assertSame(['A' => ['A::fine']], WarmUpPlan::select($recording));
    }

    public function testAClassWithOverheadOverTheThresholdIsLeftOutWhole(): void
    {
        $recording = self::recording([
            'A::t' => self::test('A', 1.0),
            'B::t' => self::test('B', 1.0),
            'C::t' => self::test('C', 1.0, ['A::t']),
        ], ['A' => 1500.0, 'B' => 1000.0]);

        self::assertSame(['B' => ['B::t']], WarmUpPlan::select($recording));
    }

    public function testAClassWithNoTestLeftIsNotInTheResult(): void
    {
        $recording = self::recording([
            'A::slow' => self::test('A', 2000.0),
            'B::fast' => self::test('B', 1.0),
        ]);

        $selected = WarmUpPlan::select($recording);

        self::assertSame(['B' => ['B::fast']], $selected);
        self::assertArrayNotHasKey('A', $selected);
    }

    public function testAnEmptyRecordingSelectsNothing(): void
    {
        self::assertSame([], WarmUpPlan::select(['tests' => [], 'classes' => [], 'outsidePoints' => []]));
    }
}

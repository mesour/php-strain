<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use Strain\Runtime\MutationPlan;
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

    /** Fallback tests run in PHPUnit processes of their own, never in the shared process: the warm-up leaves them out. */
    public function testFallbackTestsAreLeftOut(): void
    {
        $recording = self::recording([
            'A::shared' => self::test('A', 1.0),
            'A::isolated' => self::test('A', 300.0) + ['fallback' => 'process isolation'],
            'B::isolated' => self::test('B', 300.0) + ['fallback' => 'process isolation'],
        ]);

        self::assertSame(['A' => ['A::shared']], WarmUpPlan::select($recording));
    }

    /** The checks run the shared tests only: the fallback recording checked the fallback ones with no mutant active. */
    public function testChecksLeaveOutTheFallbackTestsOfThePlan(): void
    {
        $recording = self::recording([
            'A::shared' => self::test('A', 1.0),
            'F::isolated' => self::test('F', 300.0) + ['fallback' => 'process isolation'],
        ]);
        $recording['tests']['A::shared']['points'] = [1];
        $recording['tests']['F::isolated']['points'] = [1, 2];
        $plan = MutationPlan::build([
            ['id' => 1, 'probe' => 0, 'state' => 'ok'],
            ['id' => 2, 'probe' => 0, 'state' => 'ok'],
        ], $recording, false, 10.0);

        $checks = WarmUpPlan::checks($recording, $plan['toRun'], WarmUpPlan::select($recording));

        self::assertSame([['id' => 0, 'timeout' => 60.01, 'classes' => [['class' => 'A', 'tests' => ['A::shared']]], 'alone' => null]], $checks);
    }

    public function testAnEmptyRecordingSelectsNothing(): void
    {
        self::assertSame([], WarmUpPlan::select(['tests' => [], 'classes' => [], 'outsidePoints' => []]));
    }

    /**
     * @param list<string> $tests
     * @return array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>}
     */
    private static function mutant(int $id, array $tests, array $recording): array
    {
        return ['id' => $id, 'timeout' => 1.0, 'classes' => MutationPlan::classesFor($tests, $recording)['classes']];
    }

    public function testChecksOfAnEmptyPlanAreEmpty(): void
    {
        self::assertSame([], WarmUpPlan::checks(self::recording([]), [], []));
    }

    public function testChecksWithNothingLeftOutAreTheNullMutantOnly(): void
    {
        $recording = self::recording(['A::a' => self::test('A', 100.0), 'B::b' => self::test('B', 200.0)], ['A' => 10.0, 'B' => 20.0]);
        $toRun = [self::mutant(1, ['A::a'], $recording), self::mutant(2, ['B::b', 'A::a'], $recording)];

        $checks = WarmUpPlan::checks($recording, $toRun, ['A' => ['A::a'], 'B' => ['B::b']]);

        self::assertCount(1, $checks);
        self::assertSame(0, $checks[0]['id']);
        self::assertNull($checks[0]['alone']);
        self::assertSame([['class' => 'A', 'tests' => ['A::a']], ['class' => 'B', 'tests' => ['B::b']]], $checks[0]['classes']);
        self::assertEqualsWithDelta(10 * 330 / 1000 + 60.0, $checks[0]['timeout'], 1e-9);
    }

    public function testALeftOutSelectedTestGetsItsOwnCheck(): void
    {
        $recording = self::recording(['A::a' => self::test('A', 100.0), 'S::s' => self::test('S', 1500.0)], ['S' => 100.0]);
        $toRun = [self::mutant(1, ['A::a'], $recording), self::mutant(2, ['S::s'], $recording)];

        $checks = WarmUpPlan::checks($recording, $toRun, ['A' => ['A::a']]);

        self::assertCount(2, $checks);
        self::assertSame([['class' => 'A', 'tests' => ['A::a']]], $checks[0]['classes']);
        self::assertSame(-1, $checks[1]['id']);
        self::assertSame('S::s', $checks[1]['alone']);
        self::assertSame([['class' => 'S', 'tests' => ['S::s']]], $checks[1]['classes']);
        self::assertEqualsWithDelta(76.0, $checks[1]['timeout'], 1e-9);
    }

    public function testNoNullMutantWhenEverySelectedTestIsLeftOut(): void
    {
        $recording = self::recording(['S::s' => self::test('S', 1500.0)]);

        $checks = WarmUpPlan::checks($recording, [self::mutant(1, ['S::s'], $recording)], []);

        self::assertCount(1, $checks);
        self::assertSame(-1, $checks[0]['id']);
    }

    public function testALeftOutTestSelectedOnlyAsADependencyHasItsOwnCheck(): void
    {
        $recording = self::recording([
            'S::dep' => self::test('S', 1500.0),
            'A::a' => self::test('A', 100.0, ['S::dep']),
        ]);
        $toRun = [self::mutant(1, ['A::a'], $recording)];

        // A::a is warmed here, so only its dependency is left out: no mutant selects S::dep on its own.
        $checks = WarmUpPlan::checks($recording, $toRun, ['A' => ['A::a']]);

        self::assertSame([0, -1], array_column($checks, 'id'));
        self::assertSame([null, 'S::dep'], array_column($checks, 'alone'));
        self::assertSame([['class' => 'S', 'tests' => ['S::dep']]], $checks[1]['classes']);
    }

    public function testALeftOutTestAndItsLeftOutDependencyEachHaveACheck(): void
    {
        $recording = self::recording([
            'S::dep' => self::test('S', 1500.0),
            'A::a' => self::test('A', 100.0, ['S::dep']),
        ]);
        $toRun = [self::mutant(1, ['A::a'], $recording)];

        $checks = WarmUpPlan::checks($recording, $toRun, []);

        self::assertSame([-1, -2], array_column($checks, 'id'));
        // A::a's own check also runs its dependency, so it is the longer one.
        self::assertSame(['A::a', 'S::dep'], array_column($checks, 'alone'));
    }

    public function testALeftOutTestWithADependencyInAnotherClassKeepsBothClasses(): void
    {
        $recording = self::recording([
            'B::dep' => self::test('B', 50.0),
            'S::s' => self::test('S', 1500.0, ['B::dep']),
        ]);
        $toRun = [self::mutant(1, ['S::s'], $recording)];

        $checks = WarmUpPlan::checks($recording, $toRun, ['B' => ['B::dep']]);

        $alone = array_values(array_filter($checks, static fn (array $c): bool => $c['alone'] === 'S::s'));
        self::assertSame([['class' => 'B', 'tests' => ['B::dep']], ['class' => 'S', 'tests' => ['S::s']]], $alone[0]['classes']);
        self::assertNull($checks[0]['alone']);
        self::assertSame([['class' => 'B', 'tests' => ['B::dep']]], $checks[0]['classes']);
    }

    public function testALeftOutTestNoMutantSelectsHasNoCheck(): void
    {
        $recording = self::recording(['A::a' => self::test('A', 100.0), 'S::s' => self::test('S', 1500.0)]);

        $checks = WarmUpPlan::checks($recording, [self::mutant(1, ['A::a'], $recording)], ['A' => ['A::a']]);

        self::assertSame([0], array_column($checks, 'id'));
    }

    public function testLeftOutChecksStartWithTheLongest(): void
    {
        $recording = self::recording(['S::two' => self::test('S', 2000.0), 'T::five' => self::test('T', 5000.0)]);
        $toRun = [self::mutant(1, ['S::two'], $recording), self::mutant(2, ['T::five'], $recording)];

        $checks = WarmUpPlan::checks($recording, $toRun, []);

        self::assertSame([-1, -2], array_column($checks, 'id'));
        self::assertSame(['T::five', 'S::two'], array_column($checks, 'alone'));
    }

    public function testLeftOutChecksOfEqualTimeoutsKeepTheRecordingOrder(): void
    {
        $recording = self::recording(['X::first' => self::test('X', 2000.0), 'Y::second' => self::test('Y', 2000.0)]);
        // The plan names them in the other order: the recording decides.
        $toRun = [self::mutant(1, ['Y::second'], $recording), self::mutant(2, ['X::first'], $recording)];

        $checks = WarmUpPlan::checks($recording, $toRun, []);

        self::assertSame($checks[0]['timeout'], $checks[1]['timeout']);
        self::assertSame(['X::first', 'Y::second'], array_column($checks, 'alone'));
    }
}

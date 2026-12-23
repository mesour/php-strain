<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use Strain\Runtime\MutationPlan;

final class MutationPlanTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function mutant(int $id, int $probe = 0, string $state = 'ok'): array
    {
        return ['id' => $id, 'file' => 'a.php', 'line' => 1, 'mutator' => 'X', 'probe' => $probe, 'state' => $state, 'reason' => '', 'diff' => ''];
    }

    /**
     * @param list<int> $points
     * @param list<int> $probes
     * @param list<string> $depends
     * @return array<string, mixed>
     */
    private static function test(string $class, float $ms, array $points, array $probes = [], array $depends = []): array
    {
        return ['class' => $class, 'ms' => $ms, 'points' => $points, 'probes' => $probes, 'depends' => $depends];
    }

    public function testUnsupportedWinsOverEverything(): void
    {
        $recording = ['tests' => ['A::t' => self::test('A', 1.0, [1], [1])], 'outsidePoints' => [1]];
        $plan = MutationPlan::build([self::mutant(1, 1, 'unsupported')], $recording, false, 10.0);

        self::assertSame([1 => 'unsupported'], $plan['decided']);
        self::assertSame([], $plan['toRun']);
    }

    public function testOutsidePointIsOutOfReach(): void
    {
        $recording = ['tests' => ['A::t' => self::test('A', 1.0, [], [5])], 'outsidePoints' => [1]];
        $plan = MutationPlan::build([self::mutant(1, 5)], $recording, false, 10.0);

        self::assertSame([1 => 'out-of-reach'], $plan['decided']);
    }

    public function testUnhitPointWithHitProbeEscapesWhenNotPrecise(): void
    {
        $recording = ['tests' => ['A::t' => self::test('A', 1.0, [], [5])], 'outsidePoints' => []];
        $plan = MutationPlan::build([self::mutant(1, 5)], $recording, false, 10.0);

        self::assertSame([1 => 'escaped'], $plan['decided']);
        self::assertSame([], $plan['toRun']);
    }

    public function testPreciseTurnsLineCoveredIntoUncovered(): void
    {
        $recording = ['tests' => ['A::t' => self::test('A', 1.0, [], [5])], 'outsidePoints' => []];
        $plan = MutationPlan::build([self::mutant(1, 5)], $recording, true, 10.0);

        self::assertSame([1 => 'uncovered'], $plan['decided']);
    }

    public function testUnhitPointWithoutHitProbeIsUncovered(): void
    {
        $recording = ['tests' => ['A::t' => self::test('A', 1.0, [], [6])], 'outsidePoints' => []];
        $plan = MutationPlan::build([self::mutant(1, 5), self::mutant(2, 0)], $recording, false, 10.0);

        self::assertSame([1 => 'uncovered', 2 => 'uncovered'], $plan['decided']);
    }

    public function testMutantIdAndProbeIdSpacesAreSeparate(): void
    {
        // Test hit probe 3 and point 7; mutant 3 has probe 9, mutant 7 has probe 3.
        $recording = ['tests' => ['A::t' => self::test('A', 1.0, [7], [3])], 'outsidePoints' => []];
        $plan = MutationPlan::build([self::mutant(3, 9), self::mutant(7, 3)], $recording, false, 10.0);

        self::assertSame([3 => 'uncovered'], $plan['decided']);
        self::assertSame([7], array_column($plan['toRun'], 'id'));
    }

    public function testProbeZeroIsNeverHit(): void
    {
        $recording = ['tests' => ['A::t' => self::test('A', 1.0, [], [0])], 'outsidePoints' => []];
        $plan = MutationPlan::build([self::mutant(1, 0)], $recording, false, 10.0);

        self::assertSame([1 => 'uncovered'], $plan['decided']);
    }

    public function testClassesOrderedBySmallestMsSumAndTestsKeepOriginalOrder(): void
    {
        $recording = ['tests' => [
            'Big::a' => self::test('Big', 100.0, [1]),
            'Small::a' => self::test('Small', 5.0, [1]),
            'Big::b' => self::test('Big', 100.0, [1]),
            'Small::b' => self::test('Small', 5.0, [1]),
            'Other::a' => self::test('Other', 1.0, []),
        ], 'outsidePoints' => []];
        $plan = MutationPlan::build([self::mutant(1)], $recording, false, 100.0);

        self::assertSame([], $plan['decided']);
        self::assertSame([
            ['class' => 'Small', 'tests' => ['Small::a', 'Small::b']],
            ['class' => 'Big', 'tests' => ['Big::a', 'Big::b']],
        ], $plan['toRun'][0]['classes']);
    }

    public function testDependenciesAreAddedOnce(): void
    {
        $recording = ['tests' => [
            'A::setup' => self::test('A', 10.0, []),
            'A::one' => self::test('A', 10.0, [1], [], ['A::setup']),
            'A::two' => self::test('A', 10.0, [1], [], ['A::setup', 'A::one', 'A::missing']),
        ], 'outsidePoints' => []];
        $plan = MutationPlan::build([self::mutant(1)], $recording, false, 100.0);

        self::assertSame([['class' => 'A', 'tests' => ['A::setup', 'A::one', 'A::two']]], $plan['toRun'][0]['classes']);
        // 30 ms in total, each test counted once.
        self::assertEqualsWithDelta(5 * 30 / 1000 + 1.0, $plan['toRun'][0]['timeout'], 1e-9);
    }

    public function testClassOverheadOfEverySelectedClassIsAddedToTheTimeout(): void
    {
        $recording = [
            'tests' => ['A::t' => self::test('A', 10.0, [1]), 'B::t' => self::test('B', 20.0, [1]), 'C::t' => self::test('C', 5.0, [2])],
            'classes' => ['A' => ['overheadMs' => 300.0], 'B' => ['overheadMs' => 100.0], 'C' => ['overheadMs' => 2000.0]],
            'outsidePoints' => [],
        ];
        $plan = MutationPlan::build([self::mutant(1)], $recording, false, 10.0);

        self::assertEqualsWithDelta(5 * (10 + 20 + 300 + 100) / 1000 + 1.0, $plan['toRun'][0]['timeout'], 1e-9);
    }

    public function testTimeoutIsCappedByMax(): void
    {
        $recording = ['tests' => ['A::t' => self::test('A', 10000.0, [1])], 'outsidePoints' => []];
        $plan = MutationPlan::build([self::mutant(1)], $recording, false, 10.0);

        self::assertSame(10.0, $plan['toRun'][0]['timeout']);
    }

    /** `recorded` is what the timeout is derived from: the tests and the overhead of their classes, in seconds, before the factor and the cap. */
    public function testRecordedIsTheTimeOfTheTestsAndTheirClassesBeforeTheFactorAndTheCap(): void
    {
        $recording = [
            'tests' => ['A::one' => self::test('A', 300.0, [1]), 'A::two' => self::test('A', 200.0, [1]), 'B::t' => self::test('B', 20000.0, [2])],
            'classes' => ['A' => ['overheadMs' => 100.0]],
            'outsidePoints' => [],
        ];
        $plan = MutationPlan::build([self::mutant(1), self::mutant(2)], $recording, false, 10.0);

        self::assertEqualsWithDelta(0.6, $plan['toRun'][0]['recorded'], 1e-9);
        self::assertEqualsWithDelta(4.0, $plan['toRun'][0]['timeout'], 1e-9);
        self::assertEqualsWithDelta(20.0, $plan['toRun'][1]['recorded'], 1e-9);
        self::assertSame(10.0, $plan['toRun'][1]['timeout']);
    }

    public function testTimeoutFloor(): void
    {
        $recording = ['tests' => ['A::t' => self::test('A', 2.0, [1])], 'outsidePoints' => []];
        $plan = MutationPlan::build([self::mutant(1)], $recording, false, 10.0);

        self::assertEqualsWithDelta(1.01, $plan['toRun'][0]['timeout'], 1e-9);
    }

    public function testClassesForATestWithNoDependencies(): void
    {
        $recording = ['tests' => ['A::t' => self::test('A', 30.0, [])], 'classes' => ['A' => ['overheadMs' => 5.0]]];

        $plan = MutationPlan::classesFor(['A::t'], $recording);

        self::assertSame([['class' => 'A', 'tests' => ['A::t']]], $plan['classes']);
        self::assertEqualsWithDelta(35.0, $plan['ms'], 1e-9);
    }

    public function testClassesForPutsADependencyInTheSameClassBeforeTheTest(): void
    {
        $recording = ['tests' => [
            'A::dep' => self::test('A', 10.0, []),
            'A::t' => self::test('A', 20.0, [], [], ['A::dep']),
        ]];

        $plan = MutationPlan::classesFor(['A::t'], $recording);

        self::assertSame([['class' => 'A', 'tests' => ['A::dep', 'A::t']]], $plan['classes']);
        self::assertEqualsWithDelta(30.0, $plan['ms'], 1e-9);
    }

    public function testClassesForOrdersClassesBySumOfTimes(): void
    {
        $recording = ['tests' => [
            'B::t' => self::test('B', 50.0, []),
            'A::t' => self::test('A', 20.0, []),
        ], 'classes' => ['A' => ['overheadMs' => 1.0], 'B' => ['overheadMs' => 2.0]]];

        $plan = MutationPlan::classesFor(['B::t', 'A::t'], $recording);

        self::assertSame([
            ['class' => 'A', 'tests' => ['A::t']],
            ['class' => 'B', 'tests' => ['B::t']],
        ], $plan['classes']);
        self::assertEqualsWithDelta(73.0, $plan['ms'], 1e-9);
    }

    /**
     * PHPUnit runs a test only after its dependency passed in the same process, so a slower dependency in
     * another class must not go after its cheaper dependent: the classes then keep the recording order.
     */
    public function testClassesForPutsASlowerDependencyInAnotherClassFirst(): void
    {
        $recording = ['tests' => [
            'B::dep' => self::test('B', 50.0, []),
            'A::t' => self::test('A', 20.0, [], [], ['B::dep']),
        ], 'classes' => ['A' => ['overheadMs' => 1.0], 'B' => ['overheadMs' => 2.0]]];

        $plan = MutationPlan::classesFor(['A::t'], $recording);

        self::assertSame([
            ['class' => 'B', 'tests' => ['B::dep']],
            ['class' => 'A', 'tests' => ['A::t']],
        ], $plan['classes']);
        self::assertEqualsWithDelta(73.0, $plan['ms'], 1e-9);
    }

    /**
     * A selection with a dependency across classes puts all its classes in recording order; a selection without
     * one keeps the cheapest class first, also in the same plan.
     */
    public function testBuildOrdersByTheRecordingOnlyTheSelectionsWithADependencyAcrossClasses(): void
    {
        $recording = ['tests' => [
            'Slow::a' => self::test('Slow', 300.0, []),
            'Mid::m' => self::test('Mid', 1.0, [1]),
            'Quick::b' => self::test('Quick', 5.0, [1], [], ['Slow::a']),
            'Slow2::x' => self::test('Slow2', 100.0, [2]),
            'Quick2::y' => self::test('Quick2', 5.0, [2]),
        ], 'outsidePoints' => []];

        $plan = MutationPlan::build([self::mutant(1), self::mutant(2)], $recording, false, 100.0);

        self::assertSame([
            ['class' => 'Slow', 'tests' => ['Slow::a']],
            ['class' => 'Mid', 'tests' => ['Mid::m']],
            ['class' => 'Quick', 'tests' => ['Quick::b']],
        ], $plan['toRun'][0]['classes']);
        self::assertSame([
            ['class' => 'Quick2', 'tests' => ['Quick2::y']],
            ['class' => 'Slow2', 'tests' => ['Slow2::x']],
        ], $plan['toRun'][1]['classes']);
    }

    public function testClassesForSkipsADependencyMissingFromTheRecording(): void
    {
        $recording = ['tests' => ['A::t' => self::test('A', 20.0, [], [], ['Gone::t'])]];

        $plan = MutationPlan::classesFor(['A::t'], $recording);

        self::assertSame([['class' => 'A', 'tests' => ['A::t']]], $plan['classes']);
    }
}

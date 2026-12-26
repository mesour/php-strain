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

    /**
     * @param list<int> $points
     * @param list<string> $depends
     * @return array<string, mixed>
     */
    private static function fallbackTest(string $class, float $ms, array $points, array $depends = []): array
    {
        return self::test($class, $ms, $points, [], $depends) + ['fallback' => 'process isolation'];
    }

    /**
     * A mutant reached by shared and fallback tests gets both lists: `classes` and its timeout hold the shared tests only;
     * `fallback` one entry per class of fallback tests, cheapest first, each with its timeout by the same rule from
     * that class's recorded time (the time of its fallback processes) and that time, before the factor and the cap.
     */
    public function testAMutantReachedBySharedAndFallbackTestsHasBothLists(): void
    {
        $recording = ['tests' => [
            'S::a' => self::test('S', 10.0, [1]),
            'F::a' => self::fallbackTest('F', 400.0, [1]),
            'G::a' => self::fallbackTest('G', 300.0, [1]),
            'F::b' => self::fallbackTest('F', 500.0, [1]),
            'F::c' => self::fallbackTest('F', 500.0, [2]),
        ], 'classes' => ['S' => ['overheadMs' => 20.0], 'F' => ['overheadMs' => 0.0], 'G' => ['overheadMs' => 0.0]], 'outsidePoints' => []];

        $plan = MutationPlan::build([self::mutant(1)], $recording, false, 10.0);

        self::assertSame([], $plan['decided']);
        $mutant = $plan['toRun'][0];
        self::assertSame([['class' => 'S', 'tests' => ['S::a']]], $mutant['classes']);
        self::assertEqualsWithDelta(5 * 30 / 1000 + 1.0, $mutant['timeout'], 1e-9);
        self::assertEqualsWithDelta(0.03, $mutant['recorded'], 1e-9);
        self::assertSame([['class' => 'G', 'tests' => ['G::a']], ['class' => 'F', 'tests' => ['F::a', 'F::b']]], $mutant['fallback']);
        self::assertEqualsWithDelta([5 * 0.3 + 1.0, 5 * 0.9 + 1.0], $mutant['fallbackTimeouts'], 1e-9);
        self::assertEqualsWithDelta([0.3, 0.9], $mutant['fallbackRecorded'], 1e-9);
    }

    public function testTheTimeoutOfAFallbackClassIsCappedByMax(): void
    {
        $recording = ['tests' => ['F::a' => self::fallbackTest('F', 30000.0, [1])], 'outsidePoints' => []];

        $plan = MutationPlan::build([self::mutant(1)], $recording, false, 10.0);

        self::assertSame([10.0], $plan['toRun'][0]['fallbackTimeouts']);
        self::assertEqualsWithDelta([30.0], $plan['toRun'][0]['fallbackRecorded'], 1e-9);
    }

    /** A mutant only fallback tests reach runs no shared child: its `classes` is empty. */
    public function testAMutantReachedOnlyByFallbackTestsHasNoSharedClasses(): void
    {
        $recording = ['tests' => ['S::a' => self::test('S', 10.0, [2]), 'F::a' => self::fallbackTest('F', 400.0, [1])], 'outsidePoints' => []];

        $plan = MutationPlan::build([self::mutant(1), self::mutant(2)], $recording, false, 10.0);

        self::assertSame([], $plan['toRun'][0]['classes']);
        self::assertSame([['class' => 'F', 'tests' => ['F::a']]], $plan['toRun'][0]['fallback']);
        self::assertSame([], $plan['toRun'][1]['fallback']);
        self::assertSame([], $plan['toRun'][1]['fallbackTimeouts']);
        self::assertSame([], $plan['toRun'][1]['fallbackRecorded']);
    }

    /**
     * A fallback test runs with the tests it depends on, shared ones or fallback ones of another class, in its class's
     * process; their recorded times count for that process's timeout.
     */
    public function testAFallbackClassRunsWithTheDependenciesOfItsTests(): void
    {
        $recording = ['tests' => [
            'S::a' => self::test('S', 10.0, []),
            'G::a' => self::fallbackTest('G', 300.0, []),
            'F::a' => self::fallbackTest('F', 400.0, [1], ['S::a', 'G::a']),
        ], 'outsidePoints' => []];

        $plan = MutationPlan::build([self::mutant(1)], $recording, false, 10.0);

        self::assertSame([], $plan['toRun'][0]['classes']);
        self::assertSame([['class' => 'F', 'tests' => ['S::a', 'G::a', 'F::a']]], $plan['toRun'][0]['fallback']);
        self::assertEqualsWithDelta([0.71], $plan['toRun'][0]['fallbackRecorded'], 1e-9);
    }

    /**
     * What a fallback process reaches outside of tests (the bootstrap and the data providers, which every PHPUnit
     * process runs again) is the recording's outside points: a mutant there reached by no shared test stays
     * out-of-reach, as it is when the same test runs in the shared process, and its fallback tests are not run for it.
     */
    public function testOutsidePointsDoNotCountForFallbackTests(): void
    {
        $recording = ['tests' => [
            'S::a' => self::test('S', 10.0, [2]),
            'F::a' => self::fallbackTest('F', 400.0, [1, 2, 3]),
        ], 'outsidePoints' => [1, 2]];

        $plan = MutationPlan::build([self::mutant(1), self::mutant(2), self::mutant(3)], $recording, false, 10.0);

        self::assertSame([1 => 'out-of-reach'], $plan['decided']);
        $toRun = array_column($plan['toRun'], null, 'id');
        self::assertSame([['class' => 'S', 'tests' => ['S::a']]], $toRun[2]['classes']);
        self::assertSame([], $toRun[2]['fallback']);
        self::assertSame([], $toRun[3]['classes']);
        self::assertSame([['class' => 'F', 'tests' => ['F::a']]], $toRun[3]['fallback']);
    }

    /**
     * The recording's outside probes (what a PHPUnit process that runs no test hits) do not count as hit by a fallback
     * test, whose process hits them again: a mutant whose probe only they hit is uncovered, in the non-precise mode too.
     * A shared test that hits such a probe still counts.
     */
    public function testOutsideProbesDoNotCountForFallbackTests(): void
    {
        $recording = ['tests' => [
            'S::a' => self::test('S', 10.0, [], [20]),
            'F::a' => ['probes' => [10, 20, 30]] + self::fallbackTest('F', 400.0, []),
        ], 'outsidePoints' => [], 'outsideProbes' => [10, 20]];
        $mutants = [self::mutant(1, 10), self::mutant(2, 20), self::mutant(3, 30)];

        self::assertSame([1 => 'uncovered', 2 => 'escaped', 3 => 'escaped'], MutationPlan::build($mutants, $recording, false, 10.0)['decided']);
        unset($recording['outsideProbes']);
        self::assertSame([1 => 'escaped', 2 => 'escaped', 3 => 'escaped'], MutationPlan::build($mutants, $recording, false, 10.0)['decided']);
    }

    /** An excluded test (PHPT) is not a test of the recording: a mutant only it reaches is uncovered. */
    public function testExcludedTestsReachNothing(): void
    {
        $recording = ['tests' => ['S::a' => self::test('S', 10.0, [2])], 'excluded' => ['/p/t.phpt' => 'PHPT: runs in a process that cannot see mutants'], 'outsidePoints' => []];

        $plan = MutationPlan::build([self::mutant(1), self::mutant(2)], $recording, false, 10.0);

        self::assertSame([1 => 'uncovered'], $plan['decided']);
        self::assertSame([2], array_column($plan['toRun'], 'id'));
    }

    /** Code that runs once per process is recorded for its first test only; fallback tests never run in a child. */
    public function testWholeClassesAddTheSharedTestsOfTheMutantsClasses(): void
    {
        $test = static fn (string $class, float $ms, array $more = []): array => $more + ['class' => $class, 'ms' => $ms, 'points' => [], 'probes' => [], 'depends' => []];
        $recording = ['tests' => [
            'A::one' => $test('A', 100.0),
            'A::two' => $test('A', 300.0),
            'A::isolated' => $test('A', 100.0, ['fallback' => 'process isolation']),
            'B::only' => $test('B', 100.0),
            'C::one' => $test('C', 100.0),
            'C::two' => $test('C', 100.0, ['depends' => ['C::one']]),
            'C::three' => $test('C', 100.0),
        ], 'classes' => []];
        $built = ['A' => ['A::one', 'A::two', 'A::isolated'], 'B' => ['B::only'], 'C' => ['C::one', 'C::two', 'C::three']];
        $mutant = static fn (int $id, string $class, string ...$tests): array => ['id' => $id, 'timeout' => 1.5, 'recorded' => 0.1, 'classes' => [['class' => $class, 'tests' => $tests]]];

        $wider = MutationPlan::withWholeClasses([$mutant(1, 'A', 'A::one'), $mutant(2, 'B', 'B::only'), $mutant(3, 'C', 'C::one', 'C::two'), $mutant(4, 'C', 'C::one', 'C::three')], $recording, 10.0, $built);

        self::assertSame([1, 3], array_column($wider, 'id'), 'B has no more tests, and two tests run the code of the last mutant');
        self::assertSame([['class' => 'A', 'tests' => ['A::one', 'A::two']]], $wider[0]['classes']);
        self::assertEqualsWithDelta(0.4, $wider[0]['recorded'], 1e-9);
        self::assertEqualsWithDelta(3.0, $wider[0]['timeout'], 1e-9);
    }

    /** A data set can have another name in every process, and a class can take longer than any limit. */
    public function testWholeClassesLeaveOutTestsNotBuiltAndClassesThatCannotEndInTime(): void
    {
        $test = static fn (float $ms, array $depends = []): array => ['class' => 'A', 'ms' => $ms, 'points' => [], 'probes' => [], 'depends' => $depends];
        $recording = ['tests' => [
            'A::one' => $test(100.0),
            'A::two' => $test(300.0),
            'A::random with data set "x1"' => $test(100.0),
        ], 'classes' => []];
        $mutants = [['id' => 1, 'timeout' => 1.5, 'recorded' => 0.1, 'classes' => [['class' => 'A', 'tests' => ['A::one']]]]];
        $built = ['A' => ['A::one', 'A::two', 'A::random with data set "x2"']];

        self::assertSame([['class' => 'A', 'tests' => ['A::one', 'A::two']]], MutationPlan::withWholeClasses($mutants, $recording, 10.0, $built)[0]['classes']);
        self::assertSame([], MutationPlan::withWholeClasses($mutants, $recording, 0.4, $built), 'the tests alone take the whole limit');

        $recording['tests']['A::two']['depends'] = ['A::random with data set "x1"'];
        self::assertSame([], MutationPlan::withWholeClasses($mutants, $recording, 10.0, $built), 'a test needs one that is not there');
    }
}

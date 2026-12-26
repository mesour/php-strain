<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * Combines the manifest and the recording into a run plan: for every mutant either a final state
 * that needs no execution, or the tests (grouped by class) the runner has to execute.
 */
final class MutationPlan
{
    /**
     * A mutant's timeout is five times what its tests and the overhead of their classes took in the
     * recording, plus a fixed reserve of one second, at most $maxTimeout. `recorded` is that recorded time in
     * seconds, before the factor and the cap: the runner re-runs only a timed-out mutant that fits in its timeout.
     *
     * Tests whose recording entry has `fallback` run in fallback runs, a PHPUnit process per class (FallbackRunner):
     * `classes`, `timeout` and `recorded` are of the shared tests only (`classes` is empty for a mutant only fallback
     * tests reach), and `fallback` lists the classes of the fallback tests that reach the mutant, each with those
     * tests and the tests they depend on (of any class, shared ones too), cheapest first; `fallbackTimeouts` and
     * `fallbackRecorded` hold, per entry of `fallback`, its timeout by the same rule and its recorded time (a fallback
     * test's time is that of its whole process). The recording's outside points do not count as reached by a fallback
     * test: every PHPUnit process runs the bootstrap and the data providers again, which the shared process ran outside
     * of any test, so a mutant there that no shared test reaches stays out-of-reach in both. For the same reason the
     * recording's outside probes (`outsideProbes`, what a PHPUnit process that runs no test hits) do not count as hit
     * by a fallback test, so a mutant whose probe only they hit is uncovered, not escaped, in the non-precise mode too.
     *
     * @param list<array<string, mixed>> $mutants manifest['mutants']
     * @param array<string, mixed> $recording recording.json
     * @return array{
     *   decided: array<int, string>,
     *   toRun: list<array{id: int, timeout: float, recorded: float, classes: list<array{class: string, tests: list<string>}>, fallback: list<array{class: string, tests: list<string>}>, fallbackTimeouts: list<float>, fallbackRecorded: list<float>}>
     * }
     */
    public static function build(array $mutants, array $recording, bool $precise, float $maxTimeout): array
    {
        $index = self::index($recording);
        $outside = array_fill_keys($recording['outsidePoints'] ?? [], true);
        $outsideProbes = array_fill_keys($recording['outsideProbes'] ?? [], true);
        $byPoint = []; // mutant id => list<testId> of the shared tests
        $byPointFallback = []; // mutant id => list<testId> of the fallback tests
        $probeHit = []; // probe id => true

        foreach (($recording['tests'] ?? []) as $testId => $test) {
            $testId = (string) $testId;
            $fallback = isset($test['fallback']);
            foreach ($test['points'] ?? [] as $point) {
                if (!$fallback) {
                    $byPoint[$point][] = $testId;
                } elseif (!isset($outside[$point])) {
                    $byPointFallback[$point][] = $testId;
                }
            }
            foreach ($test['probes'] ?? [] as $probe) {
                if (!$fallback || !isset($outsideProbes[$probe])) {
                    $probeHit[$probe] = true;
                }
            }
        }

        $decided = [];
        $toRun = [];
        foreach ($mutants as $mutant) {
            $id = $mutant['id'];
            if ($mutant['state'] === 'unsupported') {
                $decided[$id] = 'unsupported';
                continue;
            }
            $hits = $byPoint[$id] ?? null;
            $fallbackHits = $byPointFallback[$id] ?? [];
            if ($hits === null && $fallbackHits === []) {
                if (isset($outside[$id])) {
                    $decided[$id] = 'out-of-reach';
                } elseif (!$precise && $mutant['probe'] !== 0 && isset($probeHit[$mutant['probe']])) {
                    $decided[$id] = 'escaped';
                } else {
                    $decided[$id] = 'uncovered';
                }
                continue;
            }

            $group = self::group($hits ?? [], $index, $recording);
            $fallback = self::fallbackClasses($fallbackHits, $index, $recording);

            $toRun[] = [
                'id' => $id,
                'timeout' => self::timeout($group['ms'], $maxTimeout),
                'recorded' => $group['ms'] / 1000,
                'classes' => $group['classes'],
                'fallback' => array_map(static fn (array $class): array => ['class' => $class['class'], 'tests' => $class['tests']], $fallback),
                'fallbackTimeouts' => array_map(static fn (array $class): float => self::timeout($class['ms'], $maxTimeout), $fallback),
                'fallbackRecorded' => array_map(static fn (array $class): float => $class['ms'] / 1000, $fallback),
            ];
        }

        return ['decided' => $decided, 'toRun' => $toRun];
    }

    /**
     * The given mutants of toRun that one test only runs (the tests it depends on aside), with every shared test of the
     * classes instead, where that is more tests. Code that runs once per process (a static cache, a singleton) is recorded
     * for the first test that needs it only, though any later test of the class may be the one that detects a mutant there.
     * Code recorded for several tests runs for each test that needs it.
     *
     * Tests this process did not build are left out (a data provider can name a data set differently in each process), and
     * so is a mutant whose class takes the whole limit already: with no mutant active it would not end in time either, so
     * nothing it gives could count.
     *
     * @param list<array<string, mixed>> $toRun mutants of build()'s toRun
     * @param array<string, mixed> $recording recording.json
     * @param array<string, list<string>> $built class => test ids of this process's suite (PhpUnitAdapter::build())
     * @return list<array<string, mixed>>
     */
    public static function withWholeClasses(array $toRun, array $recording, float $maxTimeout, array $built): array
    {
        $known = array_fill_keys(array_merge([], ...array_values($built)), true);
        $index = self::index($recording);
        $testsOf = [];
        foreach ($recording['tests'] ?? [] as $testId => $test) {
            if (!isset($test['fallback']) && isset($known[(string) $testId])) {
                $testsOf[(string) ($test['class'] ?? '')][] = (string) $testId;
            }
        }
        $groups = []; // the classes, joined => their group()
        $wider = [];
        foreach ($toRun as $mutant) {
            $tests = array_merge([], ...array_column($mutant['classes'], 'tests'));
            $dependencies = array_merge([], ...array_map(static fn (string $id): array => $index['depends'][$id] ?? [], $tests));
            if (count(array_diff($tests, $dependencies)) !== 1) {
                continue;
            }
            $classes = array_column($mutant['classes'], 'class');
            sort($classes);
            $group = $groups[implode("\n", $classes)] ??= self::group(array_merge([], ...array_map(static fn (string $class): array => $testsOf[$class] ?? [], $classes)), $index, $recording);
            // group() adds the tests these depend on, built or not.
            $unbuilt = array_diff_key(array_flip(array_merge([], ...array_column($group['classes'], 'tests'))), $known);
            if ($unbuilt === [] && $group['ms'] / 1000 < $maxTimeout && self::countTests($group['classes']) > self::countTests($mutant['classes'])) {
                $wider[] = ['classes' => $group['classes'], 'timeout' => self::timeout($group['ms'], $maxTimeout), 'recorded' => $group['ms'] / 1000] + $mutant;
            }
        }

        return $wider;
    }

    /** @param list<array{class: string, tests: list<string>}> $classes */
    private static function countTests(array $classes): int
    {
        return array_sum(array_map(static fn (array $class): int => count($class['tests']), $classes));
    }

    private static function timeout(float $ms, float $maxTimeout): float
    {
        return min($maxTimeout, 5 * $ms / 1000 + 1.0);
    }

    /**
     * The fallback runs of one mutant: per class of the given fallback tests (in the order of the recording), those
     * tests and their recorded dependencies, in the order group() gives them, and the recorded time of them all plus
     * the overhead of their classes; cheapest first (stable).
     *
     * @param list<string> $testIds fallback tests
     * @param array{order: array<string, int>, class: array<string, string>, ms: array<string, float>, depends: array<string, list<string>>} $index
     * @param array<string, mixed> $recording
     * @return list<array{class: string, tests: list<string>, ms: float}>
     */
    private static function fallbackClasses(array $testIds, array $index, array $recording): array
    {
        $byClass = [];
        foreach ($testIds as $testId) {
            $byClass[$index['class'][$testId] ?? ''][] = $testId;
        }
        $classes = [];
        foreach ($byClass as $class => $ids) {
            $group = self::group($ids, $index, $recording);
            $classes[] = ['class' => (string) $class, 'tests' => array_merge([], ...array_column($group['classes'], 'tests')), 'ms' => $group['ms']];
        }
        usort($classes, static fn (array $a, array $b): int => $a['ms'] <=> $b['ms']);

        return $classes;
    }

    /**
     * The tests one mutant runs, grouped by class: the given tests plus their recorded dependencies (only
     * those in the recording), in the order of the recording, classes ordered by the smallest sum of test
     * times first (stable), or in the order of the recording when a selected test depends on a test of
     * another class (which must run first). `ms` is the recorded time of the tests plus the overhead of every class, what
     * the timeout of a child is derived from.
     *
     * @param list<string> $testIds
     * @param array<string, mixed> $recording recording.json
     * @return array{classes: list<array{class: string, tests: list<string>}>, ms: float}
     */
    public static function classesFor(array $testIds, array $recording): array
    {
        return self::group($testIds, self::index($recording), $recording);
    }

    /**
     * classesFor() of each element of $sets, keys kept; the recording is indexed once for all of them.
     *
     * @template K of array-key
     * @param array<K, list<string>> $sets
     * @param array<string, mixed> $recording recording.json
     * @return array<K, array{classes: list<array{class: string, tests: list<string>}>, ms: float}>
     */
    public static function classesForEach(array $sets, array $recording): array
    {
        $index = self::index($recording);

        return array_map(static fn (array $testIds): array => self::group($testIds, $index, $recording), $sets);
    }

    /**
     * What group() looks up for every test of the recording, built once per recording rather than per mutant.
     *
     * @param array<string, mixed> $recording
     * @return array{order: array<string, int>, class: array<string, string>, ms: array<string, float>, depends: array<string, list<string>>}
     */
    private static function index(array $recording): array
    {
        $index = ['order' => [], 'class' => [], 'ms' => [], 'depends' => []];
        foreach (array_keys($recording['tests'] ?? []) as $position => $id) {
            $test = $recording['tests'][$id];
            $id = (string) $id;
            $index['order'][$id] = $position;
            $index['class'][$id] = (string) ($test['class'] ?? '');
            $index['ms'][$id] = (float) ($test['ms'] ?? 0.0);
            $index['depends'][$id] = array_map('strval', $test['depends'] ?? []);
        }

        return $index;
    }

    /**
     * @param list<string> $testIds
     * @param array{order: array<string, int>, class: array<string, string>, ms: array<string, float>, depends: array<string, list<string>>} $index from index()
     * @param array<string, mixed> $recording
     * @return array{classes: list<array{class: string, tests: list<string>}>, ms: float}
     */
    private static function group(array $testIds, array $index, array $recording): array
    {
        $order = $index['order'];
        $selected = [];
        $acrossClasses = false; // a selected test depends on a test of another class
        foreach ($testIds as $testId) {
            $testId = (string) $testId;
            if (!isset($order[$testId])) {
                continue;
            }
            $selected[$testId] = true;
            foreach ($index['depends'][$testId] as $dependency) {
                if (isset($order[$dependency])) {
                    $selected[$dependency] = true;
                    $acrossClasses = $acrossClasses || $index['class'][$dependency] !== $index['class'][$testId];
                }
            }
        }
        $ids = array_map('strval', array_keys($selected));
        usort($ids, static fn (string $a, string $b): int => $order[$a] <=> $order[$b]);

        $groups = [];
        $sums = [];
        $total = 0.0;
        foreach ($ids as $testId) {
            $class = $index['class'][$testId];
            $ms = $index['ms'][$testId];
            $groups[$class][] = $testId;
            $sums[$class] = ($sums[$class] ?? 0.0) + $ms;
            $total += $ms;
        }
        // In first-appearance order, the order of the recording. PHPUnit runs a test only after its dependency
        // passed in the same process, so with a dependency across classes that order stays; otherwise the
        // cheapest class goes first (a stable sort keeps first-appearance order for equal sums).
        $names = array_keys($groups);
        if (!$acrossClasses) {
            usort($names, static fn (string|int $a, string|int $b): int => $sums[$a] <=> $sums[$b]);
        }
        $classes = [];
        foreach ($names as $name) {
            $classes[] = ['class' => (string) $name, 'tests' => $groups[$name]];
            // The child runs the class-level hooks of every class it selects.
            $total += (float) ($recording['classes'][$name]['overheadMs'] ?? 0.0);
        }

        return ['classes' => $classes, 'ms' => $total];
    }
}

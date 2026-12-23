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
     * @param list<array<string, mixed>> $mutants manifest['mutants']
     * @param array<string, mixed> $recording recording.json
     * @return array{
     *   decided: array<int, string>,
     *   toRun: list<array{id: int, timeout: float, recorded: float, classes: list<array{class: string, tests: list<string>}>}>
     * }
     */
    public static function build(array $mutants, array $recording, bool $precise, float $maxTimeout): array
    {
        $index = self::index($recording);
        $byPoint = []; // mutant id => list<testId>
        $probeHit = []; // probe id => true

        foreach (($recording['tests'] ?? []) as $testId => $test) {
            $testId = (string) $testId;
            foreach ($test['points'] ?? [] as $point) {
                $byPoint[$point][] = $testId;
            }
            foreach ($test['probes'] ?? [] as $probe) {
                $probeHit[$probe] = true;
            }
        }
        $outside = array_fill_keys($recording['outsidePoints'] ?? [], true);

        $decided = [];
        $toRun = [];
        foreach ($mutants as $mutant) {
            $id = $mutant['id'];
            if ($mutant['state'] === 'unsupported') {
                $decided[$id] = 'unsupported';
                continue;
            }
            $hits = $byPoint[$id] ?? null;
            if ($hits === null) {
                if (isset($outside[$id])) {
                    $decided[$id] = 'out-of-reach';
                } elseif (!$precise && $mutant['probe'] !== 0 && isset($probeHit[$mutant['probe']])) {
                    $decided[$id] = 'escaped';
                } else {
                    $decided[$id] = 'uncovered';
                }
                continue;
            }

            $group = self::group($hits, $index, $recording);

            $toRun[] = [
                'id' => $id,
                'timeout' => min($maxTimeout, 5 * $group['ms'] / 1000 + 1.0),
                'recorded' => $group['ms'] / 1000,
                'classes' => $group['classes'],
            ];
        }

        return ['decided' => $decided, 'toRun' => $toRun];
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

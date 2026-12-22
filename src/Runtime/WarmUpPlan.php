<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * Chooses the tests the warm-up runs: only the quick ones. The warm-up only loads code into the
 * parent before it forks, so a test that takes long buys little and costs its whole time; the run
 * with no mutant active still runs every test the plan selects, the left-out ones included.
 */
final class WarmUpPlan
{
    /** Longest recorded time of a test, or of a class's own overhead, that the warm-up still runs. */
    public const MAX_TEST_SECONDS = 1.0;

    /**
     * Leaves out every test whose recorded time is over the threshold, every test that depends on a
     * left-out test (also through other tests) and every test of a class whose recorded overhead is over
     * it. A class with no test left is not in the result; the order of the recording is kept.
     *
     * @param array{tests?: array<string, array{class?: string, ms?: float, depends?: list<string>}>, classes?: array<string, array{overheadMs?: float}>} $recording
     * @return array<string, list<string>> class => test ids
     */
    public static function select(array $recording, float $maxTestSeconds = self::MAX_TEST_SECONDS): array
    {
        $maxMs = $maxTestSeconds * 1000.0;
        $tests = $recording['tests'] ?? [];
        $classes = $recording['classes'] ?? [];

        $left = []; // test id => true when the warm-up leaves it out
        foreach ($tests as $id => $test) {
            $class = (string) ($test['class'] ?? '');
            if ((float) ($test['ms'] ?? 0.0) > $maxMs || (float) ($classes[$class]['overheadMs'] ?? 0.0) > $maxMs) {
                $left[(string) $id] = true;
            }
        }

        // The recorded dependencies are transitive, but a chain is followed anyway, whatever its order.
        do {
            $changed = false;
            foreach ($tests as $id => $test) {
                $id = (string) $id;
                if (isset($left[$id])) {
                    continue;
                }
                foreach ($test['depends'] ?? [] as $dependency) {
                    if (isset($left[(string) $dependency])) {
                        $left[$id] = true;
                        $changed = true;
                        break;
                    }
                }
            }
        } while ($changed);

        $selected = [];
        foreach ($tests as $id => $test) {
            if (!isset($left[(string) $id])) {
                $selected[(string) ($test['class'] ?? '')][] = (string) $id;
            }
        }

        return $selected;
    }

    /**
     * Time limit in seconds of the run with no mutant active, taken from the recording: ten times the recorded
     * time of every test the plan selects and of the overhead of their classes, each counted once however many
     * mutants select it, plus 60 s. Generous on purpose: that run now shares the machine with the mutants,
     * and running out of it throws the whole run away, while a child that hangs costs only the wait.
     *
     * @param array{tests?: array<string, array{ms?: float}>, classes?: array<string, array{overheadMs?: float}>} $recording
     * @param list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>}> $toRun from MutationPlan
     */
    public static function nullMutantTimeout(array $recording, array $toRun): float
    {
        $tests = [];
        $classes = [];
        foreach ($toRun as $mutant) {
            foreach ($mutant['classes'] as $group) {
                $classes[$group['class']] = true;
                foreach ($group['tests'] as $test) {
                    $tests[$test] = true;
                }
            }
        }

        $ms = 0.0;
        foreach (array_keys($tests) as $test) {
            $ms += (float) ($recording['tests'][(string) $test]['ms'] ?? 0.0);
        }
        foreach (array_keys($classes) as $class) {
            $ms += (float) ($recording['classes'][(string) $class]['overheadMs'] ?? 0.0);
        }

        return 10 * $ms / 1000 + 60.0;
    }

    /**
     * The runs of the tests nobody else checks, each in a child with no mutant active, the way a mutant
     * covered only by that test would run it. A "selected" test is one that is in the classes of at least
     * one element of $toRun. Element 0 (`alone` null, first) runs every selected test the warm-up ran, in
     * the order of first appearance in $toRun, and is missing when there is none. Every other selected test
     * has an element of its own (`alone` = its id, classes as MutationPlan::classesFor gives them), numbered
     * -1, -2, ... from the longest timeout (recording order on a tie). A timeout is ten times the recorded
     * time of the element's tests and the overhead of their classes plus 60 s: generous on purpose, as
     * running out of it throws the whole run away, while a child that hangs costs only the wait.
     *
     * @param array<string, mixed> $recording
     * @param list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>}> $toRun from MutationPlan
     * @param array<string, list<string>> $warmUpTests from select()
     * @return list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>, alone: ?string}>
     */
    public static function checks(array $recording, array $toRun, array $warmUpTests): array
    {
        $warmed = [];
        foreach ($warmUpTests as $ids) {
            foreach ($ids as $id) {
                $warmed[(string) $id] = true;
            }
        }

        $selected = []; // class => test id => true, in order of first appearance
        $selectedIds = [];
        foreach ($toRun as $mutant) {
            foreach ($mutant['classes'] as $group) {
                foreach ($group['tests'] as $test) {
                    $selected[$group['class']][(string) $test] = true;
                    $selectedIds[(string) $test] = true;
                }
            }
        }

        $checks = [];
        $classes = [];
        $ms = 0.0;
        foreach ($selected as $class => $tests) {
            $kept = array_values(array_map('strval', array_filter(
                array_keys($tests),
                static fn (string|int $test): bool => isset($warmed[(string) $test]),
            )));
            if ($kept === []) {
                continue;
            }
            $classes[] = ['class' => (string) $class, 'tests' => $kept];
            $ms += (float) ($recording['classes'][(string) $class]['overheadMs'] ?? 0.0);
            foreach ($kept as $test) {
                $ms += (float) ($recording['tests'][$test]['ms'] ?? 0.0);
            }
        }
        if ($classes !== []) {
            $checks[] = ['id' => 0, 'timeout' => 10 * $ms / 1000 + 60.0, 'classes' => $classes, 'alone' => null];
        }

        $leftOut = []; // position in the recording => [test id]
        foreach (array_keys($recording['tests'] ?? []) as $position => $test) {
            $test = (string) $test;
            if (isset($selectedIds[$test]) && !isset($warmed[$test])) {
                $leftOut[$position] = [$test];
            }
        }
        $alone = [];
        foreach (MutationPlan::classesForEach($leftOut, $recording) as $position => $plan) {
            $alone[] = [
                'position' => $position,
                'timeout' => 10 * $plan['ms'] / 1000 + 60.0,
                'classes' => $plan['classes'],
                'alone' => $leftOut[$position][0],
            ];
        }
        usort($alone, static fn (array $a, array $b): int => [$b['timeout'], $a['position']] <=> [$a['timeout'], $b['position']]);
        foreach ($alone as $index => $check) {
            $checks[] = ['id' => -($index + 1), 'timeout' => $check['timeout'], 'classes' => $check['classes'], 'alone' => $check['alone']];
        }

        return $checks;
    }
}

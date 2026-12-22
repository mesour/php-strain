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
}

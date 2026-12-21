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
     * recording, plus a fixed reserve of one second, at most $maxTimeout.
     *
     * @param list<array<string, mixed>> $mutants manifest['mutants']
     * @param array<string, mixed> $recording recording.json
     * @return array{
     *   decided: array<int, string>,
     *   toRun: list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>}>
     * }
     */
    public static function build(array $mutants, array $recording, bool $precise, float $maxTimeout): array
    {
        $order = []; // testId => position in the original order
        $class = [];
        $ms = [];
        $depends = [];
        $byPoint = []; // mutant id => list<testId>
        $probeHit = []; // probe id => true

        foreach (($recording['tests'] ?? []) as $testId => $test) {
            $testId = (string) $testId;
            $order[$testId] = count($order);
            $class[$testId] = (string) ($test['class'] ?? '');
            $ms[$testId] = (float) ($test['ms'] ?? 0.0);
            $depends[$testId] = array_map('strval', $test['depends'] ?? []);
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

            $selected = [];
            foreach ($hits as $testId) {
                $selected[$testId] = true;
                foreach ($depends[$testId] as $dependency) {
                    if (isset($order[$dependency])) {
                        $selected[$dependency] = true;
                    }
                }
            }
            $ids = array_keys($selected);
            usort($ids, static fn (string|int $a, string|int $b): int => $order[$a] <=> $order[$b]);

            $groups = [];
            $sums = [];
            $total = 0.0;
            foreach ($ids as $testId) {
                $testId = (string) $testId;
                $groups[$class[$testId]][] = $testId;
                $sums[$class[$testId]] = ($sums[$class[$testId]] ?? 0.0) + $ms[$testId];
                $total += $ms[$testId];
            }
            // Stable sort keeps first-appearance order for equal sums.
            $names = array_keys($groups);
            usort($names, static fn (string|int $a, string|int $b): int => $sums[$a] <=> $sums[$b]);
            $classes = [];
            foreach ($names as $name) {
                $classes[] = ['class' => (string) $name, 'tests' => $groups[$name]];
                // The child runs the class-level hooks of every class it selects.
                $total += (float) ($recording['classes'][$name]['overheadMs'] ?? 0.0);
            }

            $toRun[] = [
                'id' => $id,
                'timeout' => min($maxTimeout, 5 * $total / 1000 + 1.0),
                'classes' => $classes,
            ];
        }

        return ['decided' => $decided, 'toRun' => $toRun];
    }
}

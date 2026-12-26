<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * Decides again, in children of a process that ran no test, the mutants that escaped after the warm-up: it had filled a
 * static cache, say, and the tests used what that held. First by their own tests, then, for those that still escape and
 * that only one test runs, by all tests of its class (MutationPlan::withWholeClasses()). The two are apart because a
 * test of the class that needs another class's test would void what the mutant's own tests found.
 *
 * Nothing checked the tests of such a mutant on their own in a cold process, and a test that needs another one without
 * declaring it fails there whatever the mutant. So the tests of every mutant that does not escape run once more with no
 * mutant active, once per distinct selection, and only when they pass does the cold state count; otherwise the mutant
 * stays escaped, as after the warm-up.
 */
final class ColdRun
{
    /**
     * @param \Closure(list<array<string, mixed>>): array<int, string> $run runs mutants of a plan (MutationPlan's toRun)
     *        in cold children and gives their states (ForkRunner::run() without the warm-up)
     * @param \Closure(list<array<string, mixed>>): list<array<string, mixed>> $widen gives those of the mutants that have
     *        more tests to run, with them
     * @param int $firstFreeId an id above every mutant's: active, it switches nothing on
     */
    public function __construct(
        private readonly \Closure $run,
        private readonly \Closure $widen,
        private readonly int $firstFreeId,
    ) {
    }

    /**
     * @param list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>}> $toRun
     * @return array<int, string> id => state of the mutants `killed` or `timeout` there (an `error` is a lost verdict)
     */
    public function decide(array $toRun): array
    {
        $states = $this->decideBy($toRun);
        $left = array_values(array_filter($toRun, static fn (array $mutant): bool => !isset($states[$mutant['id']])));

        return $states + $this->decideBy(($this->widen)($left));
    }

    /**
     * @param list<array<string, mixed>> $toRun
     * @return array<int, string>
     */
    private function decideBy(array $toRun): array
    {
        if ($toRun === []) {
            return [];
        }
        // Their fallback tests, in processes of their own, let them escape already.
        $mutants = array_map(static fn (array $mutant): array => ['fallback' => [], 'fallbackTimeouts' => [], 'fallbackRecorded' => []] + $mutant, $toRun);
        $states = array_filter(($this->run)($mutants), static fn (string $state): bool => in_array($state, ['killed', 'timeout'], true));

        $selections = []; // the tests, serialized => [the id they run under with no mutant, …]
        $nulls = [];
        $nullOf = [];
        foreach ($mutants as $mutant) {
            if (!isset($states[$mutant['id']])) {
                continue;
            }
            $key = hash('sha256', serialize($mutant['classes']));
            if (!isset($selections[$key])) {
                $selections[$key] = $this->firstFreeId + count($selections);
                $nulls[] = ['id' => $selections[$key]] + $mutant;
            }
            $nullOf[$mutant['id']] = $selections[$key];
        }
        $passed = $nulls === [] ? [] : ($this->run)($nulls);

        return array_filter($states, static fn (int $id): bool => ($passed[$nullOf[$id]] ?? null) === 'escaped', ARRAY_FILTER_USE_KEY);
    }
}

<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * Moves the tests that did not pass a check of the mutation phase (a run with no mutant active, see ForkRunner) to the
 * fallback run, and keeps the plan of the run and the recording in step with them.
 *
 * move() adds the tests that depend on a moved test (in the shared process PHPUnit would skip them, see
 * FallbackTests::DEPENDS) and names each moved test with its reason on the report. It records them as the recording run
 * records its fallback tests (FallbackRecord, one PHPUnit process per test, with the tests it depends on), which is also
 * their baseline in a fresh process: a test that fails there, or is skipped there although it ran in the recording run,
 * ends the run. Their entries of the recording are replaced by the new ones, with the reason under `fallback`; a
 * recording that had no fallback test before gets the outside probes of a PHPUnit process that runs no test
 * (FallbackRecord::outside()) added to the shared process's, as the recording run adds them. The recording is written
 * back and the plan is built again from it (MutationPlan::build()), so the rules of fallback tests apply to the moved
 * ones as if the recording run had moved them.
 */
final class Reassignment
{
    /** @var array<int, string> mutant id => state, of the mutants the plan decides without a run */
    private array $decided;

    /** @var array<int, array<string, mixed>> mutant id => its entry of MutationPlan's toRun */
    private array $toRun;

    /**
     * @param array<string, mixed> $recording recording.json, as the plan was built from it
     * @param list<array<string, mixed>> $mutants manifest['mutants']
     * @param array{decided: array<int, string>, toRun: list<array<string, mixed>>} $plan MutationPlan::build() of them
     * @param \Closure(int $jobs): FallbackRecord $record a FallbackRecord of granularity `test` running $jobs processes at
     *                                                     a time
     * @param \Closure(array<string, mixed> $recording): void $save writes the recording back; throws when it cannot
     * @param \Closure(string $line): void $report prints one line (without its newline) on the worker's report
     */
    public function __construct(
        private array $recording,
        private readonly array $mutants,
        private readonly bool $precise,
        private readonly float $maxTimeout,
        array $plan,
        private readonly \Closure $record,
        private readonly \Closure $save,
        private readonly \Closure $report,
    ) {
        $this->decided = $plan['decided'];
        $this->toRun = array_column($plan['toRun'], null, 'id');
    }

    /**
     * The states of the mutants the plan, as of the last move(), decides without a run.
     *
     * @return array<int, string>
     */
    public function decided(): array
    {
        return $this->decided;
    }

    /**
     * @param array<string, string> $tests shared tests of the recording => why they move (a FallbackTests constant)
     * @param int $jobs how many processes the recording of the moved tests may run at a time
     * @return array{tests: array<string, string>, mutants: array<int, array<string, mixed>|null>} the moved tests with
     *         their reasons, dependents included, in the order of the recording; and every mutant whose plan changed:
     *         its new entry of MutationPlan's toRun, null when it needs no run any more (its state is in decided())
     * @throws \RuntimeException when a moved test does not pass in its own PHPUnit process with no mutant active, when
     *                           a fallback process cannot say what its tests did, or when the recording cannot be written
     */
    public function move(array $tests, int $jobs): array
    {
        $recorded = $this->recording['tests'] ?? [];
        $hadFallback = array_filter($recorded, static fn (array $test): bool => isset($test['fallback'])) !== [];
        $moved = [];
        foreach ($recorded as $id => $test) {
            $id = (string) $id;
            if (isset($test['fallback'])) {
                continue;
            }
            if (array_intersect(array_map('strval', $test['depends'] ?? []), array_keys($tests)) !== []) {
                $moved[$id] = FallbackTests::DEPENDS;
            } elseif (isset($tests[$id])) {
                $moved[$id] = $tests[$id];
            }
        }
        // A test that would not move would go on deciding mutants by its failure.
        $unknown = array_diff_key($tests, $moved);
        if ($unknown !== []) {
            throw new \RuntimeException(sprintf(
                'A check with no mutant active did not pass on tests that are not shared tests of the recording run: %s.',
                implode(', ', array_slice(array_keys($unknown), 0, 5)) . (count($unknown) > 5 ? sprintf(' and %d more', count($unknown) - 5) : ''),
            ));
        }
        if ($moved === []) {
            return ['tests' => [], 'mutants' => []];
        }
        foreach ($moved as $id => $reason) {
            ($this->report)("Moved to the fallback run: $id ($reason)");
        }

        $classOf = [];
        $dependencies = [];
        foreach ($recorded as $id => $test) {
            $classOf[(string) $id] = (string) ($test['class'] ?? '');
            if (($test['depends'] ?? []) !== []) {
                $dependencies[(string) $id] = array_map('strval', $test['depends']);
            }
        }
        $record = ($this->record)($jobs);
        try {
            // proc_open() needs PHP's own file wrapper.
            $fallback = SourceInterceptor::natively(static fn (): array => $record->run($moved, $classOf, $dependencies));
            $outside = $hadFallback ? null : SourceInterceptor::natively(static fn (): array => $record->outside());
        } catch (BaselineFailed $e) {
            throw new \RuntimeException(self::failedAgain($e->failures));
        }
        if ($fallback['skipped'] !== []) {
            throw new \RuntimeException(self::failedAgain(array_map(
                static fn (string $id): string => "$id (skipped in a separate PHPUnit process, although it ran in the recording run)",
                $fallback['skipped'],
            )));
        }

        foreach ($fallback['tests'] as $id => $entry) {
            // In place: the order of the recording stays.
            $this->recording['tests'][$id] = $entry;
        }
        // As the recording run merges them: a class with shared tests keeps its overhead, one with none left gets the
        // fallback run's (the time of a fallback test is that of its whole process).
        $sharedClasses = [];
        foreach ($this->recording['tests'] as $test) {
            if (!isset($test['fallback'])) {
                $sharedClasses[(string) ($test['class'] ?? '')] = true;
            }
        }
        $this->recording['classes'] = array_replace($this->recording['classes'] ?? [], array_diff_key($fallback['classes'], $sharedClasses));
        if ($outside !== null) {
            $probes = array_values(array_unique([...$this->recording['outsideProbes'] ?? [], ...$outside['probes']]));
            sort($probes);
            $this->recording['outsideProbes'] = $probes;
        }
        ($this->save)($this->recording);

        $plan = MutationPlan::build($this->mutants, $this->recording, $this->precise, $this->maxTimeout);
        $toRun = array_column($plan['toRun'], null, 'id');
        $changed = [];
        foreach ($this->mutants as $mutant) {
            $id = $mutant['id'];
            if (($this->toRun[$id] ?? $this->decided[$id] ?? null) !== ($toRun[$id] ?? $plan['decided'][$id] ?? null)) {
                $changed[$id] = $toRun[$id] ?? null;
            }
        }
        $this->decided = $plan['decided'];
        $this->toRun = $toRun;

        return ['tests' => $moved, 'mutants' => $changed];
    }

    /** @param list<string> $failures */
    private static function failedAgain(array $failures): string
    {
        return sprintf(
            'Tests moved to the fallback run, as they did not pass their check with no mutant active, do not pass there'
            . ' either, each in a PHPUnit process of its own with no mutant active: %s. A test most likely depends on'
            . ' another test without declaring it: declare the dependency with #[Depends].',
            implode(', ', array_slice($failures, 0, 5)) . (count($failures) > 5 ? sprintf(' and %d more', count($failures) - 5) : ''),
        );
    }
}

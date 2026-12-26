<?php

declare(strict_types=1);

namespace Strain\Runtime;

use RuntimeException;

/**
 * Runs every planned mutant in its own forked child of an already booted process.
 *
 * In the warm mode the parent first runs the suite once (the warm-up; the worker leaves out slow tests,
 * see WarmUpPlan), then forks the checks: children with no mutant active (M::$id 0) that run the selected
 * tests as the mutants do. Check 0 (the null mutant) runs the selected tests the warm-up ran, all in one
 * child; each selected test the warm-up left out has a check of its own (ids -1, -2, ...) that runs it with
 * its declared dependencies, as a mutant covered only by it would. A check that does not pass would decide mutants
 * by something other than the mutant. Given a Reassignment, the tests it names as not passed move to the fallback run
 * (Reassignment::move()): from check 0 each test that failed (FallbackTests::FAILS_AGAIN) or was skipped
 * (FallbackTests::SKIPPED_AGAIN), and the tests of a class whose class-level hook errored; from a check of one test
 * that test (FallbackTests::FAILS_CHECK). A check whose process ends (exit(), a fatal error) says in its shutdown which
 * test was running and with which fatal error; that test moves (FallbackTests::ENDS_PROCESS_AGAIN from check 0,
 * ENDS_PROCESS_CHECK from a check of one test), and check 0 runs again, as a new child, for the tests it has left; at most
 * MAX_PROCESS_ENDS tests move that way in one run. Every mutant whose plan changes with that starts again from its new
 * plan (its child or fallback run killed, its stages and re-run dropped), and the checks of moved tests are dropped. A
 * check that does not pass otherwise aborts the run, also after every mutant has ended: without a Reassignment, when its
 * child ended without naming the tests (it timed out, its process ended outside of a test or without a word, or a
 * further test ended it after MAX_PROCESS_ENDS had moved), or when PHPUnit reported a test runner issue there; the
 * message names the test and the fatal error the process ended with, when the child said them. No mutant's state is
 * reported (the callback, the result) while a check is queued or running: until then a test it ran could still move.
 * Checks are queued before the mutants and at most max(1, jobs - 1) of them run at a time, so with two jobs or more one
 * slot is always left to the mutants; with one job the checks run one by one before any mutant. The run does not return while a check is queued or running. With no mutant that has shared tests, there
 * is no warm-up and no check, and the suite is not built in this process at all (every test is a fallback test).
 *
 * A timeout can come from what runs beside a mutant (the load of its siblings on the machine). With two jobs or
 * more, a mutant that timed out while its recorded time fits in its timeout is not reported then: it runs once
 * more, with the same timeout, in a new child started the same way, when no mutant is left to start and no child
 * (mutant or check) is alive, one at a time, and only that run is reported, whatever its state. A mutant whose
 * tests alone were recorded as longer than its timeout, or one without a recorded time, is never re-run.
 *
 * A measurement aid, not a feature: when the environment variable STRAIN_TRACE names a file, the parent appends one
 * JSON line for every fallback run of a mutant, every re-run, every first attempt of a mutant's shared tests that timed
 * out, and every other one that took longer than its timeout (see trace()). Children never write it, and a failure to
 * write it is ignored.
 *
 * Verdict protocol: before a child ends on purpose it writes one byte to a socket shared only
 * with the parent ('k' killed, 'e' escaped, 'u' escaped although the mutated code never ran, 'x' followed by a message: the tool itself failed; a
 * check's 'k' is followed by a JSON list of what did not pass, see checkFailures()) and
 * then kills itself with SIGKILL, skipping PHP's shutdown (exit with 1, 0 or 2 is only a fallback). A check's child
 * that PHP ends before (exit(), a fatal error) writes 'f' followed by a JSON object instead, in its shutdown: the test
 * that was running (null: none) and the fatal error (null: none).
 * The parent decides by that byte, never by how the child ended, because the code under test can
 * call exit() with any code. A tool failure aborts the whole run, it is never scored. A child that
 * ends without a verdict was ended by the code under test: a normal exit (exit(), fatal error) or a
 * crash is `killed`, its own alarm or the parent's SIGKILL at the hard deadline is `timeout`, and a
 * SIGKILL the parent did not send (the verdict is lost) is `error`.
 *
 * The parent waits with stream_select() over the verdict sockets, the same on Linux and macOS
 * (which has no sigtimedwait): only the child holds the other end, so its socket turns readable
 * when it writes the verdict or ends for any reason. The wait is capped, because a process the
 * code under test started can inherit the socket and keep it open after the child is gone.
 *
 * Fallback tests (MutationPlan's `fallback`, given a FallbackRunner): a mutant's shared tests run first, in a child as
 * above, and killed, timeout and error are final. Only when they let it escape do its fallback classes run, one fallback
 * run (the project's own PHPUnit, in a session of its own) per class, one after another, until one fails (killed) or all
 * passed (escaped); a mutant only fallback tests reach starts with them. Each fallback run takes a job slot as a child
 * does, and runs after the checks queued and before the mutants not started yet. Its end is read from its wait status and
 * what it left (FallbackRunner::finish()), never from a socket; a tool error there aborts the run. Its limit is the
 * class's timeout (`fallbackTimeouts`, rounded up to whole seconds as the alarm of a child is); then the parent kills its
 * whole process group with SIGKILL and the class times out. Every fallback run that ended has its process group killed,
 * so nothing it started outlives it. The re-run rule applies to a fallback class as to the shared tests, by the class's
 * recorded time (`fallbackRecorded`): the re-run starts the mutant again at the stage that timed out, alone, and the
 * classes after it run alone too. The checks run the shared tests only.
 */
final class ForkRunner
{
    private const KILLED = 'k';
    private const ESCAPED = 'e';
    private const UNREACHED = 'u';
    private const ERROR = 'x';
    private const ENDED = 'f';

    /** Most tests that move to the fallback run because a check's process ended while they ran, in one run. */
    public const MAX_PROCESS_ENDS = 20;

    /** Extra time past a mutant's timeout before the parent kills its child. */
    private const GRACE_SECONDS = 2.0;

    /** Longest single wait, so a child whose socket a process it started keeps open is still polled. */
    private const MAX_WAIT_SECONDS = 0.1;

    /** Longest single wait while a fallback run is alive: its end is seen only by polling its wait status. */
    private const FALLBACK_WAIT_SECONDS = 0.01;

    /** Wait while a child has closed its socket but cannot be reaped yet (it is still exiting). */
    private const EXITING_WAIT_SECONDS = 0.002;

    /** Most bytes of a child's failure message the parent keeps. */
    private const MAX_MESSAGE_BYTES = 4096;

    /**
     * The way out of a failed check after the warm-up, for tests that cannot run twice in a process; not advice for
     * every failure, as --no-warm checks nothing and the failure would then decide the mutants unseen.
     */
    private const ONCE_PER_PROCESS = 'If the tests can run only once per process, run with --no-warm: each child then'
        . ' runs its tests in a process where no test ran before, and nothing checks them.';

    /** Signals whose handlers the warm-up could have changed and the runner relies on. */
    private const RESET_SIGNALS = [SIGCHLD, SIGALRM, SIGINT, SIGTERM];

    /**
     * pid => live child; `kind` is shared (a forked child, a check included) or fallback (a fallback run, `stage` the
     * index of its class in the mutant's `fallback`, `job` its job, no socket); `heard` is what a shared child wrote (its
     * verdict byte first), `closed` tells its socket reached EOF, `deadlineKill` that the parent killed it at its hard
     * deadline, `started` when it was forked and `alive` how many other children were alive then
     *
     * @var array<int, array{id: int, kind: 'shared'|'fallback', stage: ?int, job: ?FallbackJob, deadline: float, verdict: resource|null, heard: string, closed: bool, deadlineKill: bool, started: float, alive: int}>
     */
    private array $live = [];

    /** Absolute path of the STRAIN_TRACE file, or null when the variable is unset or empty. */
    private ?string $trace = null;

    /**
     * mutant id => how its last child ended, kept only while tracing, from reap() until trace() takes it
     *
     * @var array<int, array{wall: float, cpu: float, maxrss: int, endedBy: string, alive: int}>
     */
    private array $ended = [];

    /** @var array<int, string> mutant or check id => what its child wrote after the verdict byte */
    private array $messages = [];

    /**
     * check id => what its child said as PHP ended it (ENDED): the test that was running and the fatal error, each null
     * when there was none; only of the check that ended last that way
     *
     * @var array<int, array{test: ?string, error: ?string}>
     */
    private array $ends = [];

    /** @var array<int, true> ids of the mutants whose shared tests passed in their last child without running its code */
    private array $unreached = [];

    /** How many tests moved because a check's process ended while they ran, in this run. */
    private int $processEnds = 0;

    /** Signal number of a SIGINT or SIGTERM received while children run. */
    private ?int $interrupted = null;

    /**
     * @param array<string, list<string>>|null $warmUpTests class => tests the warm-up runs (see WarmUpPlan);
     *                                                     null = the whole suite
     * @param list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>, alone: ?string}>|null $checks
     *        the runs with no mutant active, in the order they start (see WarmUpPlan::checks); ids are 0 or negative.
     *        null = one check 0 of every test the plan selects, limited to five times the warm-up plus one second
     * @param FallbackRunner|null $fallback starts the fallback runs; needed when a mutant of the plan has fallback classes
     * @param Reassignment|null $reassignment moves the tests that do not pass their check to the fallback run; null = such
     *                                        a check aborts the run
     */
    public function __construct(
        private readonly PhpUnitAdapter $adapter,
        private readonly int $jobs,
        private readonly bool $warm,
        private readonly ?array $warmUpTests = null,
        private readonly ?array $checks = null,
        private readonly ?FallbackRunner $fallback = null,
        private readonly ?Reassignment $reassignment = null,
    ) {
        if ($jobs < 1) {
            throw new \InvalidArgumentException('At least one job is needed.');
        }
    }

    /**
     * @param list<array{id: int, timeout: float, recorded?: float, classes: list<array{class: string, tests: list<string>}>, fallback?: list<array{class: string, tests: list<string>}>, fallbackTimeouts?: list<float>, fallbackRecorded?: list<float>}> $toRun from
     *        MutationPlan; `recorded` (seconds) lets a timed-out mutant run once more alone, see the class
     * @param callable(int $id, string $state, bool $inFallback): void $onResult called in the parent once per mutant, with
     *        its final state and whether a fallback run decided it (the stage that gave the state was a fallback class)
     * @return array<int, string> id => killed|escaped|timeout|error
     * @throws RuntimeException when the planned tests are not in this process's suite, the tool failed in a child
     *                          or a fallback run, or a check did not pass and its tests could not move to the fallback run
     */
    public function run(array $toRun, callable $onResult): array
    {
        if ($toRun === []) {
            return [];
        }
        foreach ($toRun as $mutant) {
            if (($mutant['fallback'] ?? []) !== [] && $this->fallback === null) {
                throw new \LogicException(sprintf('Mutant #%d has fallback tests, but the runner has no FallbackRunner.', $mutant['id']));
            }
            if ($mutant['classes'] === [] && ($mutant['fallback'] ?? []) === []) {
                throw new \LogicException(sprintf('Mutant #%d has no test to run.', $mutant['id']));
            }
        }

        // Read before the warm-up, which could change the working directory a relative path is resolved against.
        $trace = getenv('STRAIN_TRACE');
        $this->trace = is_string($trace) && $trace !== '' ? ($trace[0] === '/' ? $trace : getcwd() . '/' . $trace) : null;
        $this->ended = [];
        $this->ends = [];
        $this->unreached = [];
        $this->processEnds = 0;

        // Only fallback tests: the suite is not built here, it may not even be buildable (PhpUnitAdapter::build()).
        $shared = array_filter($toRun, static fn (array $mutant): bool => $mutant['classes'] !== []) !== [];
        $warmUpSeconds = $this->warm && $shared ? $this->warmUp() : 0.0;
        $checks = $this->warm && $shared ? ($this->checks ?? [self::nullMutant($toRun, 5 * $warmUpSeconds + 1.0)]) : [];
        if ($shared) {
            // Children run from this build: each class suite can run only once per build, and each child has its own copy.
            self::checkPlanAgainst([...$toRun, ...$checks], $this->adapter->build());
        }
        $bypassed = SourceInterceptor::bypassed();
        if ($bypassed !== []) {
            throw new RuntimeException(SourceInterceptor::bypassMessage($bypassed));
        }
        $this->fallback?->prepare();

        // The warm-up ran the target's tests here, and the invoking process may have left dispositions
        // behind too: SIGCHLD ignored would make the kernel reap children before the parent can.
        $previous = [];
        foreach (self::RESET_SIGNALS as $signal) {
            $previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, SIG_DFL);
        }
        // An alarm a test left pending would end the parent now that SIGALRM is back to its default.
        pcntl_alarm(0);
        $this->interrupted = null;
        $onInterrupt = function (int $signal): void {
            $this->interrupted = $signal;
        };
        pcntl_signal(SIGINT, $onInterrupt);
        pcntl_signal(SIGTERM, $onInterrupt);
        $results = [];

        try {
            // Checks go first, at most $checkJobs of them at a time; mutants take the slots the queue of checks
            // cannot use now. Every check stays open until it passed or its tests moved, and the states of the mutants
            // are held back until no check is open.
            $checkJobs = max(1, $this->jobs - 1);
            $queued = $checks;
            $open = []; // check id => check, queued or running
            foreach ($checks as $check) {
                // Mutant ids start at 1, and a check is told apart from the others by its id alone.
                if ($check['id'] > 0 || isset($open[$check['id']])) {
                    throw new \InvalidArgumentException(sprintf('Check id %d is positive or repeated; checks have distinct ids 0 and below.', $check['id']));
                }
                $open[$check['id']] = $check;
            }

            // The mutants in the order they start; one started again with a new plan comes once more at the end.
            $order = array_column($toRun, 'id');
            $next = 0;
            $position = array_flip($order); // mutant id => its last place in $order
            $planned = array_column($toRun, null, 'id'); // a mutant the plan no longer runs is not here
            // A stage of a mutant: null = its shared tests, n = its fallback class n.
            $stages = []; // [mutant id, fallback class] waiting for a slot, after the shared tests let the mutant escape
            $reruns = []; // [mutant id, stage] timed out, waiting to run again alone, in the order they timed out
            $rerun = []; // mutant id => the stage re-run (-1: its shared tests) once its re-run started
            $held = []; // mutant id => [its final state, decided by a fallback run], not reported while a check is open
            while ($queued !== [] || $next < count($order) || $stages !== [] || $this->live !== [] || $reruns !== []) {
                while ($queued !== [] && count($this->live) < $this->jobs && $this->liveChecks() < $checkJobs) {
                    $this->spawn(array_shift($queued));
                }
                while ($stages !== [] && count($this->live) < $this->jobs) {
                    [$id, $stage] = array_shift($stages);
                    $this->spawnFallback($planned[$id], $stage);
                }
                while ($next < count($order) && count($this->live) < $this->jobs) {
                    $id = $order[$next];
                    // Not when it comes once more later, or when the plan no longer runs it.
                    $mutant = $position[$id] === $next++ ? $planned[$id] ?? null : null;
                    if ($mutant !== null) {
                        $mutant['classes'] === [] ? $this->spawnFallback($mutant, 0) : $this->spawn($mutant);
                    }
                }
                // Alone: nothing is left to start before it and no child is alive beside it.
                if ($reruns !== [] && $queued === [] && $next === count($order) && $stages === [] && $this->live === []) {
                    [$id, $stage] = array_shift($reruns);
                    // The stages after the re-run one go on this way too, alone.
                    $rerun[$id] ??= $stage ?? -1;
                    $stage === null ? $this->spawn($planned[$id]) : $this->spawnFallback($planned[$id], $stage);
                }

                $finished = $this->reap();
                $moving = []; // test id => why it moves to the fallback run
                $again = []; // check id => check 0, whose process a test ended, to run again for the tests it has left
                foreach ($finished as $id => ['state' => $state]) {
                    if ($id <= 0) {
                        $failures = $this->checkFailures($state, $this->messages[$id] ?? '', $open[$id]);
                        if ($failures !== [] && isset($this->ends[$id]) && $open[$id]['alone'] === null) {
                            $again[$id] = $open[$id];
                        }
                        $moving += $failures;
                        unset($open[$id]);
                    }
                }
                foreach ($finished as $id => ['state' => $state, 'stage' => $stage]) {
                    if ($id > 0) {
                        $mutant = $planned[$id];
                        $queue = !isset($rerun[$id]) && $this->rerunsAlone($mutant, $stage, $state);
                        // Escaped by this stage: the next fallback class, if any, decides.
                        $then = $state === 'escaped' ? ($stage === null ? 0 : $stage + 1) : null;
                        $then = $then !== null && isset($mutant['fallback'][$then]) ? $then : null;
                        if ($this->trace !== null) {
                            // The stages after a re-run one run for the first time.
                            $this->trace($mutant, $stage, ($rerun[$id] ?? null) === ($stage ?? -1) ? 2 : 1, $state, $queue);
                        }
                        if ($queue) {
                            $reruns[] = [$id, $stage];
                            continue;
                        }
                        if ($then !== null) {
                            // A re-run goes on alone, before the other re-runs.
                            isset($rerun[$id]) ? array_unshift($reruns, [$id, $then]) : $stages[] = [$id, $then];
                            continue;
                        }
                        $held[$id] = [$state, $stage !== null];
                    }
                }

                if ($moving !== [] && $this->reassignment !== null) {
                    // Synchronous: the recording of the moved tests (FallbackRecord) has no time limit of its own, and the
                    // live children are not reaped meanwhile. An interrupt during it ends the run with exit 2, but not
                    // at once: a signal sent to the whole process group (Ctrl-C) ends its PHPUnit processes too, which
                    // then cannot say what their tests did (a RuntimeException of FallbackRecord, "Fallback run: ...");
                    // one sent to this process only is noted by $onInterrupt and ends the run once the recording is done.
                    ['tests' => $moved, 'mutants' => $changed] = $this->reassignment->move($moving, max(1, $this->jobs - count($this->live)));
                    // The recording ran with PHP's own file wrapper (SourceInterceptor::natively()): a source file loaded
                    // meanwhile would have no mutation variant, as checked before the loop.
                    $bypassed = SourceInterceptor::bypassed();
                    if ($bypassed !== []) {
                        throw new RuntimeException(SourceInterceptor::bypassMessage($bypassed));
                    }
                    // Each mutant whose plan changed starts again, from its new plan.
                    foreach ($changed as $id => $mutant) {
                        $this->cancel($id);
                        unset($held[$id], $rerun[$id]);
                        $stages = array_values(array_filter($stages, static fn (array $stage): bool => $stage[0] !== $id));
                        $reruns = array_values(array_filter($reruns, static fn (array $stage): bool => $stage[0] !== $id));
                        if ($mutant === null) {
                            unset($planned[$id]);
                            continue;
                        }
                        $planned[$id] = $mutant;
                        // Started already, or one the plan did not run before.
                        if (($position[$id] ?? -1) < $next) {
                            $position[$id] = count($order);
                            $order[] = $id;
                        }
                    }
                    // A check of a moved test (one that runs it) has nothing left to check.
                    foreach ($open as $checkId => $check) {
                        if (array_intersect_key(array_flip(array_merge([], ...array_column($check['classes'], 'tests'))), $moved) !== []) {
                            $this->cancel($checkId);
                            unset($open[$checkId]);
                            $queued = array_values(array_filter($queued, static fn (array $queuedCheck): bool => $queuedCheck['id'] !== $checkId));
                        }
                    }
                    // A check a test ended runs again, first of the checks, for its tests that did not move: what they did
                    // before the end was not said.
                    foreach ($again as $checkId => $check) {
                        $rest = self::withoutTests($check, $moved);
                        if ($rest !== null) {
                            $open[$checkId] = $rest;
                            array_unshift($queued, $rest);
                        }
                    }
                }
                if ($open === []) {
                    foreach ($held as $id => [$state, $inFallback]) {
                        $results[$id] = $state;
                        if ($state !== 'escaped') {
                            unset($this->unreached[$id]); // killed by its fallback tests
                        }
                        $onResult($id, $state, $inFallback);
                    }
                    $held = [];
                }

                if ($finished === [] && $this->live !== []) {
                    $this->waitForChildOrDeadline();
                }
            }
            if ($open !== []) {
                throw new RuntimeException(sprintf(
                    'The run with no mutant active ended without a result (%s).',
                    self::listOf(array_map(static fn (array $check): string => $check['alone'] ?? 'the tests the warm-up ran', array_values($open))),
                ));
            }
        } finally {
            $this->killAll();
            foreach ($previous as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
        }

        return $results;
    }

    /**
     * The mutants of the last run() that escaped although their mutated code never ran in the child of their shared tests,
     * where the recording had run it: what ran before the fork (the warm-up) left a result those tests used instead, such
     * as a static cache. Their state says nothing about the mutant.
     *
     * @return list<int> ascending
     */
    public function unreached(): array
    {
        $ids = array_keys($this->unreached);
        sort($ids);

        return $ids;
    }

    /**
     * Runs the suite once with no mutant active, so the children start from a warm process: all of it,
     * or only the tests given to the constructor (a class with none of them does not run at all, not
     * even its class-level hooks). The mutation variants must pass it as the recording variants did.
     *
     * @return float seconds it took
     * @throws RuntimeException naming the tests that failed
     */
    private function warmUp(): float
    {
        $started = self::now();
        $failures = [];
        $noop = static function (): void {};
        $onEnd = static function (string $id, Outcome $outcome) use (&$failures): void {
            if ($outcome === Outcome::Fail || $outcome === Outcome::Warned) {
                $failures[] = sprintf('%s (%s)', $id, $outcome->value);
            }
        };
        foreach ($this->adapter->build() as $class => $built) {
            $only = null;
            if ($this->warmUpTests !== null) {
                // A built test the selection does not name (one the recording lacks) is not warmed.
                $only = array_values(array_intersect($built, $this->warmUpTests[$class] ?? []));
                if ($only === []) {
                    continue;
                }
            }
            if (!$this->adapter->runClass($class, $only, $noop, $onEnd)) {
                $failures[] = sprintf('%s (class-level hook errored)', $class);
            }
        }
        // Read here, so that the children's build() does not report them as its own.
        $issues = self::runnerIssuesNamed($this->adapter->runnerIssues());

        if ($failures !== []) {
            throw new RuntimeException(sprintf(
                'Tests that passed in the recording run failed in the warm-up of the mutation run, with no mutant active: %s',
                self::listOf([...$failures, ...$issues]),
            ));
        }
        if ($issues !== []) {
            throw new RuntimeException(sprintf(
                'PHPUnit reported a test runner issue that fails its run in the warm-up of the mutation run, with no'
                . ' mutant active, although the recording run passed: %s',
                self::listOf($issues),
            ));
        }

        return self::now() - $started;
    }

    /**
     * The check used when the constructor got none: one child with no mutant active that runs every test the
     * plan selects, as the children do. A failure there would decide every mutant those tests cover.
     *
     * @param list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>}> $toRun
     * @return array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>, alone: ?string}
     */
    private static function nullMutant(array $toRun, float $timeout): array
    {
        $selected = [];
        foreach ($toRun as $mutant) {
            foreach ($mutant['classes'] as $group) {
                foreach ($group['tests'] as $test) {
                    $selected[$group['class']][$test] = true;
                }
            }
        }
        $classes = [];
        foreach ($selected as $class => $tests) {
            $classes[] = ['class' => (string) $class, 'tests' => array_map('strval', array_keys($tests))];
        }

        return ['id' => 0, 'timeout' => $timeout, 'classes' => $classes, 'alone' => null];
    }

    /**
     * Whether a mutant whose stage (null: its shared tests, n: its fallback class n) ended in $state on its first run runs
     * that stage once more alone: it timed out, other children could have run beside it, and the stage's tests fit in its
     * timeout as recorded.
     *
     * @param array{id: int, timeout: float, recorded?: float, classes: list<array{class: string, tests: list<string>}>, fallbackTimeouts?: list<float>, fallbackRecorded?: list<float>} $mutant
     */
    private function rerunsAlone(array $mutant, ?int $stage, string $state): bool
    {
        [$recorded, $timeout] = $stage === null
            ? [$mutant['recorded'] ?? null, $mutant['timeout']]
            : [$mutant['fallbackRecorded'][$stage] ?? null, $mutant['fallbackTimeouts'][$stage]];

        return $state === 'timeout' && $this->jobs >= 2 && $recorded !== null && $recorded < $timeout;
    }

    /**
     * Appends one JSON line to the STRAIN_TRACE file for a mutant's child that was just reaped, when it is a fallback run,
     * a re-run (attempt 2: the stage that timed out, run again; the stages after it are first attempts), a first attempt
     * that timed out, or a first attempt that ended otherwise but took longer than its timeout (one an exact limit would
     * turn into a timeout). Fields: id, kind (shared: a forked child; fallback: a
     * fallback run, followed by class, the class of its fallback tests), attempt, state (of the stage), limit (the plan's
     * timeout of the stage), recorded (when the plan has it), wall (seconds from fork to reap), cpu (user + system seconds
     * of the child; of a fallback run, PHPUnit's process with the children it waited for),
     * maxrss (its ru_maxrss, KiB on Linux), endedBy (alarm: its own SIGALRM; deadline: the parent's SIGKILL at the
     * hard deadline; exit: a normal exit; signal:<n> any other signal, signal:9 also for a child that sent its
     * verdict and killed itself; unknown: gone without a status), queued (whether it waits for a re-run now) and
     * alive (other children alive at its fork).
     * Runs only in the parent; a failure to write is ignored, so the trace cannot change a result.
     *
     * @param array{id: int, timeout: float, recorded?: float, classes: list<array{class: string, tests: list<string>}>, fallback?: list<array{class: string, tests: list<string>}>, fallbackTimeouts?: list<float>, fallbackRecorded?: list<float>} $mutant
     */
    private function trace(array $mutant, ?int $stage, int $attempt, string $state, bool $queued): void
    {
        $ended = $this->ended[$mutant['id']] ?? null;
        unset($this->ended[$mutant['id']]);
        if ($ended === null || $this->trace === null) {
            return;
        }
        [$limit, $recorded] = $stage === null
            ? [$mutant['timeout'], $mutant['recorded'] ?? null]
            : [$mutant['fallbackTimeouts'][$stage], $mutant['fallbackRecorded'][$stage] ?? null];
        if ($stage === null && $attempt === 1 && $state !== 'timeout' && $ended['wall'] <= $limit) {
            return;
        }

        $line = ['id' => $mutant['id'], 'kind' => $stage === null ? 'shared' : 'fallback'];
        if ($stage !== null) {
            $line['class'] = $mutant['fallback'][$stage]['class'];
        }
        $line += ['attempt' => $attempt, 'state' => $state, 'limit' => $limit];
        if ($recorded !== null) {
            $line['recorded'] = $recorded;
        }
        $line += [
            'wall' => round($ended['wall'], 6),
            'cpu' => round($ended['cpu'], 6),
            'maxrss' => $ended['maxrss'],
            'endedBy' => $ended['endedBy'],
            'queued' => $queued,
            'alive' => $ended['alive'],
        ];
        try {
            @file_put_contents($this->trace, json_encode($line, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // A measurement aid must not change the run, also when an error handler of the code under test throws.
        }
    }

    /** @return int how many checks are running */
    private function liveChecks(): int
    {
        return count(array_filter($this->live, static fn (array $child): bool => $child['id'] <= 0));
    }

    /**
     * Starts the fallback run of the mutant's fallback class $stage (FallbackRunner::start()), limited to the class's
     * timeout rounded up to whole seconds, as the alarm of a child is.
     *
     * @param array{id: int, fallback?: list<array{class: string, tests: list<string>}>, fallbackTimeouts?: list<float>} $mutant
     */
    private function spawnFallback(array $mutant, int $stage): void
    {
        $alive = count($this->live);
        $limit = max(1, (int) ceil($mutant['fallbackTimeouts'][$stage]));
        // Taken before the fork: the run's own alarm, counted from its start, comes after this deadline.
        $now = self::now();
        ['pid' => $pid, 'job' => $job] = $this->fallback?->start($mutant['id'], $mutant['fallback'][$stage], $limit)
            ?? throw new \LogicException('No FallbackRunner.');
        $this->live[$pid] = [
            'id' => $mutant['id'],
            'kind' => 'fallback',
            'stage' => $stage,
            'job' => $job,
            'deadline' => $now + $limit,
            'verdict' => null,
            'heard' => '',
            'closed' => true,
            'deadlineKill' => false,
            'started' => $now,
            'alive' => $alive,
        ];
    }

    /**
     * The tests a check that did not pass moves to the fallback run, with their reasons: those its child named, when there
     * is a Reassignment, the child ended with its list (not by a timeout or the end of its process) and PHPUnit reported
     * no test runner issue there, which no test explains. Check 0 moves each test that failed or warned
     * (FallbackTests::FAILS_AGAIN) or was skipped (FallbackTests::SKIPPED_AGAIN) and every test it ran of a class whose
     * class-level hook errored (FAILS_AGAIN); a check of one test moves that test (FallbackTests::FAILS_CHECK), whatever
     * did not pass there, as a mutant only it covers would run the same tests.
     *
     * @param string $message what the check's child wrote after its verdict: a JSON list of [name, outcome] of what did
     *                        not pass, skipped tests last
     * @param array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>, alone: ?string} $check
     * @return array<string, string> test id => reason; empty when the check passed
     * @throws RuntimeException naming what did not pass, when nothing moves (see checkPassed())
     */
    private function checkFailures(string $state, string $message, array $check): array
    {
        if ($state === 'escaped') {
            return [];
        }
        $end = $this->ends[$check['id']] ?? null;
        if ($this->reassignment !== null && $state === 'killed' && $end !== null && $end['test'] !== null
            && $this->processEnds < self::MAX_PROCESS_ENDS) {
            $this->processEnds++;

            return [$end['test'] => $check['alone'] === null ? FallbackTests::ENDS_PROCESS_AGAIN : FallbackTests::ENDS_PROCESS_CHECK];
        }
        $items = $message === '' ? [] : json_decode($message, true);
        $items = is_array($items) ? $items : [];
        $runnerIssue = in_array('runner issue', array_column($items, 1), true);
        if ($this->reassignment !== null && $state === 'killed' && $items !== [] && !$runnerIssue) {
            if ($check['alone'] !== null) {
                return [$check['alone'] => FallbackTests::FAILS_CHECK];
            }
            $moving = [];
            foreach ($items as [$name, $outcome]) {
                if ($outcome !== 'class-level hook errored') {
                    $moving[$name] = $outcome === Outcome::Skipped->value ? FallbackTests::SKIPPED_AGAIN : FallbackTests::FAILS_AGAIN;
                    continue;
                }
                foreach ($check['classes'] as $group) {
                    foreach ($group['class'] === $name ? $group['tests'] : [] as $test) {
                        $moving[$test] ??= FallbackTests::FAILS_AGAIN;
                    }
                }
            }

            return $moving;
        }
        $this->checkPassed($state, self::listOf(array_map(static fn (array $item): string => "$item[0] ($item[1])", $items)), $check);

        return [];
    }

    /**
     * A failure of check 0 comes from what the warm-up left behind in the process, as its tests passed there; the
     * message offers --no-warm only for tests that cannot run twice in a process, and not when only skips failed it
     * (see afterWarmUp()); a test runner issue that fails
     * PHPUnit's run (marked "(runner issue)") counts as a failure, never as a skip. A check of one test runs it for the
     * first time in this process, so --no-warm would only score the mutants by the same failure; it most likely
     * depends on a test it does not declare.
     * A test that is skipped there, while it ran in the recording run, would leave the mutants it covers escaped.
     *
     * @param string $failures what the check's child wrote after its verdict: the tests that did not pass,
     *                         skipped ones last
     * @param array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>, alone: ?string} $check
     * @throws RuntimeException naming the tests that failed, unless the check passed (escaped)
     */
    private function checkPassed(string $state, string $failures, array $check): void
    {
        if ($state === 'escaped') {
            return;
        }
        $test = $check['alone'];
        $who = $test === null ? 'they' : 'it';
        $why = match ($state) {
            'timeout' => sprintf('%s did not finish within %.1f s', $who, $check['timeout']),
            'killed' => $this->processEnd($who, $this->ends[$check['id']] ?? null),
            default => 'the child ended without a verdict',
        };
        // The child lists skipped tests after the others, so a real failure is always among those named.
        $failed = preg_match('/ \((?:fail|warned|class-level hook errored)\)(?:, | and |$)/', $failures) === 1;
        $runnerIssue = !$failed && preg_match('/ \(runner issue\)(?:, | and |$)/', $failures) === 1;
        $skippedOnly = $failures !== '' && !$failed && !$runnerIssue;
        if ($test === null) {
            throw new RuntimeException(self::afterWarmUp($failures !== '' ? $failures : $why, $skippedOnly, $runnerIssue));
        }

        throw new RuntimeException(match (true) {
            $runnerIssue => sprintf(
                'Test %s passed in the recording run, but with no mutant active, when run on its own as the mutants run'
                . ' it, PHPUnit reports a test runner issue that fails its run (%s). It most likely depends on another'
                . ' test without declaring it: declare the dependency with #[Depends]. Otherwise it would decide every'
                . ' mutant it covers.',
                $test,
                $failures,
            ),
            $skippedOnly => sprintf(
                'Test %s ran in the recording run but is skipped with no mutant active when run on its own, as the'
                . ' mutants run it (%s). It most likely depends on another test without declaring it: declare the'
                . ' dependency with #[Depends]. Otherwise every mutant only it covers would be reported as escaped.',
                $test,
                $failures,
            ),
            $failures !== '' => sprintf(
                'Test %s passed in the recording run but fails with no mutant active when run on its own, as the mutants'
                . ' run it (%s). It most likely depends on another test without declaring it: declare the dependency'
                . ' with #[Depends]. Otherwise it would decide every mutant it covers.',
                $test,
                $failures,
            ),
            default => sprintf(
                'Test %s passed in the recording run but did not pass with no mutant active when run on its own (%s).'
                . ' That would decide every mutant it covers.',
                $test,
                $why,
            ),
        });
    }

    /**
     * How a check's process ended that named no test it could move: in which test or outside of any, with the fatal
     * error, as far as its child said ($end, null: nothing), and why the test it names did not move.
     *
     * @param array{test: ?string, error: ?string}|null $end
     */
    private function processEnd(string $who, ?array $end): string
    {
        if ($end === null) {
            return sprintf('the process ended while %s ran', $who);
        }
        $error = $end['error'] !== null ? ': ' . $end['error'] : '';
        if ($end['test'] === null) {
            return sprintf('the process ended while %s ran, outside of any test%s', $who, $error);
        }

        return sprintf('the process ended while %s ran%s', $end['test'], $error) . ($this->processEnds >= self::MAX_PROCESS_ENDS
            ? sprintf('; %d tests that ended it before moved to the fallback run, the most one run moves that way', $this->processEnds)
            : '');
    }

    /**
     * $check without the tests in $tests (test id => anything), its classes left without a test dropped; null when no
     * test is left.
     *
     * @param array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>, alone: ?string} $check
     * @param array<string, mixed> $tests
     * @return array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>, alone: ?string}|null
     */
    private static function withoutTests(array $check, array $tests): ?array
    {
        $classes = [];
        foreach ($check['classes'] as $group) {
            $left = array_values(array_filter($group['tests'], static fn (string $test): bool => !array_key_exists($test, $tests)));
            if ($left !== []) {
                $classes[] = ['class' => $group['class'], 'tests' => $left] + $group;
            }
        }

        return $classes === [] ? null : ['classes' => $classes] + $check;
    }

    private static function afterWarmUp(string $what, bool $skippedOnly = false, bool $runnerIssue = false): string
    {
        if ($runnerIssue) {
            return sprintf(
                'With no mutant active, PHPUnit reports a test runner issue that fails its run when the tests run again'
                . ' in a child after the warm-up (%s), although the recording run passed. Something the warm-up leaves'
                . ' behind in the process causes it, and it would decide every mutant those tests cover. ' . self::ONCE_PER_PROCESS,
                $what,
            );
        }
        // Not --no-warm: without the warm-up nothing checks these tests, and a skip would leave their mutants escaped unseen.
        if ($skippedOnly) {
            return sprintf(
                'With no mutant active, tests that ran in the recording run are skipped when run again after the warm-up'
                . ' (%s). The mutants only they cover would be reported as escaped.',
                $what,
            );
        }

        return sprintf(
            'With no mutant active, tests fail when run again in a child after the warm-up (%s), although they passed in'
            . ' the recording run. Something the warm-up leaves behind in the process makes them fail, for example state'
            . ' the tests keep between runs (a static cache, a registered handler) or a resource that does not survive a'
            . ' fork (an open connection), and it would decide every mutant those tests cover. ' . self::ONCE_PER_PROCESS,
            $what,
        );
    }

    /**
     * Marks the adapter's runner issues as such among the failures, so that they are told apart from tests.
     *
     * @param list<string> $issues
     * @return list<string>
     */
    private static function runnerIssuesNamed(array $issues): array
    {
        return array_map(static fn (string $issue): string => "$issue (runner issue)", $issues);
    }

    /** @param list<string> $items */
    private static function listOf(array $items): string
    {
        return implode(', ', array_slice($items, 0, 5)) . (count($items) > 5 ? sprintf(' and %d more', count($items) - 5) : '');
    }

    /**
     * Every class and test the plan and the checks name must be in the build the children run from; otherwise
     * every child that selects them would fail inside the tool.
     *
     * @param list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>}> $toRun mutants and checks
     * @param array<string, list<string>> $built class => test ids
     */
    private static function checkPlanAgainst(array $toRun, array $built): void
    {
        $known = [];
        foreach ($built as $class => $ids) {
            $known[$class] = array_flip($ids);
        }

        $missing = [];
        foreach ($toRun as $mutant) {
            foreach ($mutant['classes'] as $group) {
                foreach ($group['tests'] as $test) {
                    if (!isset($known[$group['class']][$test])) {
                        $missing[$test] = true;
                    }
                }
            }
        }
        if ($missing === []) {
            return;
        }

        throw new RuntimeException(sprintf(
            '%d test(s) of the recording run are not in the suite PHPUnit builds for the mutation run'
            . ' (does a data provider name its data sets differently in each process?): %s',
            count($missing),
            self::listOf(array_keys($missing)),
        ));
    }

    /**
     * @param array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>} $mutant
     */
    private function spawn(array $mutant): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('Cannot create a socket pair for a child.');
        }

        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($pair[0]);
            fclose($pair[1]);
            throw new RuntimeException('Cannot fork: ' . pcntl_strerror(pcntl_get_last_error()));
        }

        if ($pid === 0) {
            fclose($pair[0]);
            $this->child($mutant, $pair[1]);
        }

        fclose($pair[1]);
        stream_set_blocking($pair[0], false);
        $now = self::now();
        $this->live[$pid] = [
            'id' => $mutant['id'],
            'kind' => 'shared',
            'stage' => null,
            'job' => null,
            'deadline' => $now + $mutant['timeout'] + self::GRACE_SECONDS,
            'verdict' => $pair[0],
            'heard' => '',
            'closed' => false,
            'deadlineKill' => false,
            'started' => $now,
            'alive' => count($this->live),
        ];
    }

    /**
     * Runs in the child and never returns into the parent's loop.
     *
     * @param array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>} $mutant
     * @param resource $verdict
     */
    private function child(array $mutant, $verdict): never
    {
        $whole = $mutant['id'] <= 0;
        $finish = static function (string $verdictByte, string $message = '') use ($verdict, $whole): never {
            // A check's list whole, as the parent reads it whole.
            $bytes = $verdictByte . ($whole ? $message : substr($message, 0, self::MAX_MESSAGE_BYTES));
            while ($bytes !== '' && ($written = @fwrite($verdict, $bytes)) !== false && $written > 0) {
                $bytes = substr($bytes, $written);
            }
            // The parent has the verdict. PHP's shutdown (destructors, freeing every object of the warm
            // process, which copies the shared pages first) would cost more than the tests, so skip it.
            posix_kill(posix_getpid(), SIGKILL);
            exit(match ($verdictByte) {
                self::KILLED => 1,
                self::ESCAPED, self::UNREACHED => 0,
                default => 2,
            });
        };

        try {
            foreach ($this->live as $other) {
                if ($other['verdict'] !== null) {
                    fclose($other['verdict']);
                }
            }
            $this->live = [];

            // The parent's interrupt handlers and anything the warm-up installed must not decide how a child ends.
            foreach (self::RESET_SIGNALS as $signal) {
                pcntl_signal($signal, SIG_DFL);
            }
            pcntl_sigprocmask(SIG_UNBLOCK, [SIGALRM]);
            // The standard streams stay as the worker got them (bin/strain: /dev/null), so the tests and the code under
            // test can use them here as in PHPUnit's own run; the child's own word goes over $verdict only.

            // A check (id 0 or below) runs with no mutant active.
            $check = $mutant['id'] <= 0;
            M::$id = $check ? 0 : $mutant['id'];
            M::$reached = false;
            // The test a check runs now; when PHP ends the process before a verdict (exit(), a fatal error), its shutdown
            // says which, and the fatal error (not in a process a test started: it is not this one).
            $current = null;
            if ($check) {
                $pid = getmypid();
                register_shutdown_function(static function () use (&$current, $verdict, $pid): void {
                    if (getmypid() !== $pid) {
                        return;
                    }
                    $error = error_get_last();
                    $end = ['test' => $current, 'error' => RecordRun::isFatal($error) ? substr(RecordRun::fatalErrorText($error), 1, -1) : null];
                    @fwrite($verdict, self::ENDED . json_encode($end, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES));
                });
            }
            pcntl_alarm(max(1, (int) ceil($mutant['timeout'])));

            // A check runs everything and names every test that did not pass; a mutant stops at the first failure.
            // Every test a check runs passed in the recording run: a test that failed or warned there refused the
            // recording, a skipped one got no points, and a dependency of a test that ran had passed. So anything
            // but a pass, a skip included, is a failure of the check. Skipped tests are listed last, so that the
            // parent sees a real failure among the first it names whenever there is one.
            $failures = [];
            $skipped = [];
            $noop = static function (): void {};
            $onStart = $check ? static function (string $id) use (&$current): void {
                $current = $id;
            } : $noop;
            $onEnd = static function (string $id, Outcome $outcome) use ($finish, $check, &$failures, &$skipped, &$current): void {
                if ($check) {
                    $current = null;
                    if ($outcome === Outcome::Skipped) {
                        $skipped[] = [$id, $outcome->value];
                    } elseif ($outcome !== Outcome::Pass) {
                        $failures[] = [$id, $outcome->value];
                    }
                } elseif ($outcome === Outcome::Fail || $outcome === Outcome::Warned) {
                    $finish(self::KILLED); // never returns
                }
            };
            foreach ($mutant['classes'] as $group) {
                if (!$this->adapter->runClass($group['class'], $group['tests'], $onStart, $onEnd)) {
                    if ($check) {
                        $failures[] = [$group['class'], 'class-level hook errored'];
                    } else {
                        $finish(self::KILLED); // never returns
                    }
                }
                // A test runner issue that fails PHPUnit's run (failOnPhpunitWarning, failOnPhpunitDeprecation)
                // detects the mutant, as PHPUnit's failing run would under Infection.
                $issues = $this->adapter->runnerIssues();
                if ($issues !== []) {
                    // Never returns for a mutant.
                    $check ? array_push($failures, ...array_map(static fn (string $issue): array => [$issue, 'runner issue'], $issues)) : $finish(self::KILLED);
                }
            }

            // A check names everything that did not pass, however long the list (see checkFailures()).
            $failures = [...$failures, ...$skipped];
            $failures === [] ? $finish($check || M::$reached ? self::ESCAPED : self::UNREACHED) : $finish(self::KILLED, json_encode($failures, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (\Throwable $e) {
            $finish(self::ERROR, get_class($e) . ': ' . $e->getMessage());
        }
    }

    /**
     * @return array<int, array{state: string, stage: ?int}> id => state of the children that have ended and the stage
     *         they ran (null: the shared tests, n: fallback class n)
     */
    private function reap(): array
    {
        $finished = [];
        foreach ($this->live as $pid => $child) {
            $status = 0;
            $usage = [];
            // The resource usage only while tracing: wait4() in place of waitpid(), no extra system call either way.
            $waited = $this->trace === null ? pcntl_waitpid($pid, $status, WNOHANG) : pcntl_waitpid($pid, $status, WNOHANG, $usage);
            if ($waited === 0) {
                continue;
            }
            if ($child['kind'] === 'fallback') {
                unset($this->live[$pid]);
                // Whatever the run started and left behind in its process group goes with it.
                posix_kill(-$pid, SIGKILL);
                $this->traceEnd($child, $waited === $pid, $status, $usage);
                if ($waited !== $pid) {
                    throw new RuntimeException(sprintf('The fallback run of mutant #%d is gone without a status.', $child['id']));
                }
                $signal = pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : null;
                // As a shared child's: the deadline's kill, or the alarm the run arms past the deadline (FallbackJob's
                // alarm) when this process could not kill it then. Any other end is the run's to say (finish()).
                $timeout = $signal === SIGALRM || ($signal === SIGKILL && $child['deadlineKill']);
                $finished[$child['id']] = [
                    'state' => $timeout ? 'timeout' : (string) $this->fallback?->finish($child['job'], $status),
                    'stage' => $child['stage'],
                ];
                continue;
            }

            $this->listen($pid);
            $heard = $this->live[$pid]['heard'];
            $byte = $heard === '' ? null : $heard[0];
            $this->messages[$child['id']] = $byte === self::ENDED ? '' : substr($heard, 1);
            unset($this->ends[$child['id']]);
            if ($byte === self::ENDED) {
                $end = json_decode(substr($heard, 1), true);
                $this->ends[$child['id']] = [
                    'test' => is_string($end['test'] ?? null) ? $end['test'] : null,
                    'error' => is_string($end['error'] ?? null) ? $end['error'] : null,
                ];
            }
            $deadlineKill = $this->live[$pid]['deadlineKill'];
            fclose($child['verdict']);
            unset($this->live[$pid]);

            if ($byte === self::ERROR) {
                throw new RuntimeException(sprintf(
                    'The tool failed while running %s: %s',
                    $child['id'] <= 0 ? 'the tests with no mutant active' : 'mutant #' . $child['id'],
                    substr($heard, 1),
                ));
            }
            $signal = $waited === $pid && pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : null;
            $this->traceEnd($child, $waited === $pid, $status, $usage);

            unset($this->unreached[$child['id']]);
            if ($byte === self::UNREACHED) {
                $this->unreached[$child['id']] = true;
            }
            $finished[$child['id']]['stage'] = null;
            $finished[$child['id']]['state'] = match (true) {
                $byte === self::KILLED => 'killed',
                $byte === self::ESCAPED, $byte === self::UNREACHED => 'escaped',
                // -1: the child is gone without a status (already reaped elsewhere), so nothing more is known.
                $waited !== $pid => 'error',
                $signal === SIGALRM, $signal === SIGKILL && $deadlineKill => 'timeout',
                // Nobody here sent it: the child's own kill after a verdict that got lost, or the system's.
                $signal === SIGKILL => 'error',
                default => 'killed',
            };
        }

        return $finished;
    }

    /**
     * Keeps how a mutant's child (or fallback run) ended for trace(), while tracing.
     *
     * @param array{id: int, deadlineKill: bool, started: float, alive: int} $child
     * @param array<string, int> $usage
     */
    private function traceEnd(array $child, bool $waited, int $status, array $usage): void
    {
        if ($this->trace === null || $child['id'] <= 0) {
            return;
        }
        $signal = $waited && pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : null;
        $this->ended[$child['id']] = [
            'wall' => self::now() - $child['started'],
            'cpu' => ($usage['ru_utime.tv_sec'] ?? 0) + ($usage['ru_utime.tv_usec'] ?? 0) / 1e6
                + ($usage['ru_stime.tv_sec'] ?? 0) + ($usage['ru_stime.tv_usec'] ?? 0) / 1e6,
            'maxrss' => (int) ($usage['ru_maxrss'] ?? 0),
            'endedBy' => match (true) {
                !$waited => 'unknown',
                $signal === SIGALRM => 'alarm',
                $signal === SIGKILL && $child['deadlineKill'] => 'deadline',
                $signal !== null => 'signal:' . $signal,
                default => 'exit',
            },
            'alive' => $child['alive'],
        ];
    }

    /** Sleeps until a child has news or the nearest hard deadline passes, then enforces deadlines. */
    private function waitForChildOrDeadline(): void
    {
        $read = [];
        $exiting = false;
        $fallback = false;
        foreach ($this->live as $pid => $child) {
            if ($child['kind'] === 'fallback') {
                $fallback = true;
            } elseif ($child['closed']) {
                $exiting = true;
            } else {
                $read[$pid] = $child['verdict'];
            }
        }

        $cap = match (true) {
            $exiting => self::EXITING_WAIT_SECONDS,
            $fallback => self::FALLBACK_WAIT_SECONDS,
            default => self::MAX_WAIT_SECONDS,
        };
        // A child killed at its deadline is only waited for: its past deadline must not make the wait zero.
        $deadlines = array_column(array_filter($this->live, static fn (array $child): bool => !$child['deadlineKill']), 'deadline');
        $wait = $deadlines === [] ? $cap : min($cap, max(0.0, min($deadlines) - self::now()));
        if ($read === []) {
            usleep((int) ($wait * 1e6));
        } else {
            $write = $except = [];
            // false on EINTR is fine: the loop checks again either way.
            @stream_select($read, $write, $except, 0, (int) ($wait * 1e6));
            foreach (array_keys($read) as $pid) {
                $this->listen($pid);
            }
        }

        pcntl_signal_dispatch();
        if ($this->interrupted !== null) {
            throw new RuntimeException(sprintf('Interrupted by signal %d.', $this->interrupted));
        }

        $now = self::now();
        foreach ($this->live as $pid => $child) {
            if ($child['deadline'] <= $now && !$child['deadlineKill']) {
                $this->kill($pid, $child);
                $this->live[$pid]['deadlineKill'] = true;
            }
        }
    }

    /**
     * SIGKILL to a child; to a fallback run's whole process group (its session), and to the run itself in case it has
     * not made the group yet.
     *
     * @param array{kind: 'shared'|'fallback'} $child
     */
    private function kill(int $pid, array $child): void
    {
        if ($child['kind'] === 'fallback') {
            posix_kill(-$pid, SIGKILL);
        }
        posix_kill($pid, SIGKILL);
    }

    /** Takes whatever the socket of a live child holds: its verdict byte and/or its end. */
    private function listen(int $pid): void
    {
        $child = &$this->live[$pid];
        if ($child['closed'] || $child['verdict'] === null) {
            return;
        }

        while (($data = fread($child['verdict'], 8192)) !== false && $data !== '') {
            // A check's list of what did not pass is kept whole, see checkFailures().
            if ($child['id'] <= 0 || strlen($child['heard']) <= self::MAX_MESSAGE_BYTES) {
                $child['heard'] .= $data;
            }
        }
        $child['closed'] = feof($child['verdict']);
    }

    /**
     * Kills the live child or fallback run of the mutant or check $id, if there is one, and reaps it; what it would have
     * said is dropped.
     */
    private function cancel(int $id): void
    {
        foreach ($this->live as $pid => $child) {
            if ($child['id'] !== $id) {
                continue;
            }
            $this->kill($pid, $child);
            $status = 0;
            pcntl_waitpid($pid, $status);
            if ($child['verdict'] !== null) {
                fclose($child['verdict']);
            }
            unset($this->live[$pid]);
        }
        unset($this->ended[$id], $this->messages[$id], $this->ends[$id], $this->unreached[$id]);
    }

    /** Kills and reaps every live child, so none is left behind as a zombie or an orphan. */
    private function killAll(): void
    {
        foreach ($this->live as $pid => $child) {
            $this->kill($pid, $child);
        }
        foreach ($this->live as $pid => $child) {
            $status = 0;
            // -1 means it is gone already; there is nothing left to wait for.
            pcntl_waitpid($pid, $status);
            if ($child['verdict'] !== null) {
                fclose($child['verdict']);
            }
        }
        $this->live = [];
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}

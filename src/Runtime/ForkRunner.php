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
 * its declared dependencies, as a mutant covered only by it would. A check that does not pass aborts the run,
 * even after every mutant has reported, since it would decide mutants by something other than the mutant.
 * Checks are queued before the mutants and at most max(1, jobs - 1) of them run at a time, so with two jobs
 * or more one slot is always left to the mutants; with one job the checks run one by one before any mutant.
 * The run does not return while a check is queued or running.
 *
 * A timeout can come from what runs beside a mutant (the load of its siblings on the machine). With two jobs or
 * more, a mutant that timed out while its recorded time fits in its timeout is not reported then: it runs once
 * more, with the same timeout, in a new child started the same way, when no mutant is left to start and no child
 * (mutant or check) is alive, one at a time, and only that run is reported, whatever its state. A mutant whose
 * tests alone were recorded as longer than its timeout, or one without a recorded time, is never re-run.
 *
 * A measurement aid, not a feature: when the environment variable STRAIN_TRACE names a file, the parent appends one
 * JSON line for every first attempt of a mutant that timed out, every re-run, and every other first attempt that took
 * longer than its timeout (see trace()). Children never write it, and a failure to write it is ignored.
 *
 * Verdict protocol: before a child ends on purpose it writes one byte to a socket shared only
 * with the parent ('k' killed, 'e' escaped, 'x' followed by a message: the tool itself failed; a
 * check's 'k' is followed by the tests that did not pass) and
 * then kills itself with SIGKILL, skipping PHP's shutdown (exit with 1, 0 or 2 is only a fallback).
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
 */
final class ForkRunner
{
    private const KILLED = 'k';
    private const ESCAPED = 'e';
    private const ERROR = 'x';

    /** Extra time past a mutant's timeout before the parent kills its child. */
    private const GRACE_SECONDS = 2.0;

    /** Longest single wait, so a child whose socket a process it started keeps open is still polled. */
    private const MAX_WAIT_SECONDS = 0.1;

    /** Wait while a child has closed its socket but cannot be reaped yet (it is still exiting). */
    private const EXITING_WAIT_SECONDS = 0.002;

    /** Most bytes of a child's failure message the parent keeps. */
    private const MAX_MESSAGE_BYTES = 4096;

    /**
     * The way out of a failed check after the warm-up, for tests that cannot run twice in a process; not advice for
     * every failure, as --no-warm checks nothing and the failure would then decide the mutants unseen.
     */
    private const ONCE_PER_PROCESS = 'If the tests can run only once per process, run with --no-warm: each child then'
        . ' builds and runs its tests cold, and nothing checks them.';

    /** Signals whose handlers the warm-up could have changed and the runner relies on. */
    private const RESET_SIGNALS = [SIGCHLD, SIGALRM, SIGINT, SIGTERM];

    /**
     * pid => live child; `heard` is what it wrote (its verdict byte first), `closed` tells the socket
     * reached EOF, `deadlineKill` that the parent killed it at its hard deadline, `started` when it was forked
     * and `alive` how many other children were alive then
     *
     * @var array<int, array{id: int, deadline: float, verdict: resource, heard: string, closed: bool, deadlineKill: bool, started: float, alive: int}>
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

    /** Signal number of a SIGINT or SIGTERM received while children run. */
    private ?int $interrupted = null;

    /**
     * @param array<string, list<string>>|null $warmUpTests class => tests the warm-up runs (see WarmUpPlan);
     *                                                     null = the whole suite
     * @param list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>, alone: ?string}>|null $checks
     *        the runs with no mutant active, in the order they start (see WarmUpPlan::checks); ids are 0 or negative.
     *        null = one check 0 of every test the plan selects, limited to five times the warm-up plus one second
     */
    public function __construct(
        private readonly PhpUnitAdapter $adapter,
        private readonly int $jobs,
        private readonly bool $warm,
        private readonly ?array $warmUpTests = null,
        private readonly ?array $checks = null,
    ) {
        if ($jobs < 1) {
            throw new \InvalidArgumentException('At least one job is needed.');
        }
    }

    /**
     * @param list<array{id: int, timeout: float, recorded?: float, classes: list<array{class: string, tests: list<string>}>}> $toRun from
     *        MutationPlan; `recorded` (seconds) lets a timed-out mutant run once more alone, see the class
     * @param callable(int $id, string $state): void $onResult called in the parent once per mutant, with its final state
     * @return array<int, string> id => killed|escaped|timeout|error
     * @throws RuntimeException when the planned tests are not in this process's suite, the tool failed in a child
     *                          or a check did not pass
     */
    public function run(array $toRun, callable $onResult): array
    {
        if ($toRun === []) {
            return [];
        }

        // Read before the warm-up, which could change the working directory a relative path is resolved against.
        $trace = getenv('STRAIN_TRACE');
        $this->trace = is_string($trace) && $trace !== '' ? ($trace[0] === '/' ? $trace : getcwd() . '/' . $trace) : null;
        $this->ended = [];

        $warmUpSeconds = $this->warm ? $this->warmUp() : 0.0;
        $checks = $this->warm ? ($this->checks ?? [self::nullMutant($toRun, 5 * $warmUpSeconds + 1.0)]) : [];
        // Children run from this build: each class suite can run only once per build, and each child has its own copy.
        self::checkPlanAgainst([...$toRun, ...$checks], $this->adapter->build());
        $bypassed = SourceInterceptor::bypassed();
        if ($bypassed !== []) {
            throw new RuntimeException(SourceInterceptor::bypassMessage($bypassed));
        }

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
            // cannot use now. Every check stays open until it passed, and its failure aborts the run, also when
            // every mutant has already reported.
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

            $next = 0;
            $count = count($toRun);
            $planned = array_column($toRun, null, 'id');
            $reruns = []; // timed-out mutants waiting to run again alone, in the order they timed out
            $rerun = []; // mutant id => true once its re-run started
            while ($queued !== [] || $next < $count || $this->live !== [] || $reruns !== []) {
                while ($queued !== [] && count($this->live) < $this->jobs && $this->liveChecks() < $checkJobs) {
                    $this->spawn(array_shift($queued));
                }
                while ($next < $count && count($this->live) < $this->jobs) {
                    $this->spawn($toRun[$next++]);
                }
                // Alone: nothing is left to start before it and no child is alive beside it.
                if ($reruns !== [] && $queued === [] && $next === $count && $this->live === []) {
                    $mutant = array_shift($reruns);
                    $rerun[$mutant['id']] = true;
                    $this->spawn($mutant);
                }

                $finished = $this->reap();
                foreach ($finished as $id => $state) {
                    if ($id <= 0) {
                        $this->checkPassed($state, $this->messages[$id] ?? '', $open[$id]);
                        unset($open[$id]);
                    }
                }
                foreach ($finished as $id => $state) {
                    if ($id > 0) {
                        $queue = !isset($rerun[$id]) && $this->rerunsAlone($planned[$id], $state);
                        if ($this->trace !== null) {
                            $this->trace($planned[$id], isset($rerun[$id]) ? 2 : 1, $state, $queue);
                        }
                        if ($queue) {
                            $reruns[] = $planned[$id];
                            continue;
                        }
                        $results[$id] = $state;
                        $onResult($id, $state);
                    }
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
     * Whether a mutant that ended in $state on its first run runs once more alone: it timed out, other children could
     * have run beside it, and its tests fit in its timeout as recorded.
     *
     * @param array{id: int, timeout: float, recorded?: float, classes: list<array{class: string, tests: list<string>}>} $mutant
     */
    private function rerunsAlone(array $mutant, string $state): bool
    {
        return $state === 'timeout' && $this->jobs >= 2 && isset($mutant['recorded']) && $mutant['recorded'] < $mutant['timeout'];
    }

    /**
     * Appends one JSON line to the STRAIN_TRACE file for a mutant's child that was just reaped, when it is a re-run
     * (attempt 2), a first attempt that timed out, or a first attempt that ended otherwise but took longer than its
     * timeout (one an exact limit would turn into a timeout). Fields: id, attempt, state, limit (the plan's timeout),
     * recorded (when the plan has it), wall (seconds from fork to reap), cpu (user + system seconds of the child),
     * maxrss (its ru_maxrss, KiB on Linux), endedBy (alarm: its own SIGALRM; deadline: the parent's SIGKILL at the
     * hard deadline; exit: a normal exit; signal:<n> any other signal, signal:9 also for a child that sent its
     * verdict and killed itself; unknown: gone without a status), queued (whether it waits for a re-run now) and
     * alive (other children alive at its fork).
     * Runs only in the parent; a failure to write is ignored, so the trace cannot change a result.
     *
     * @param array{id: int, timeout: float, recorded?: float, classes: list<array{class: string, tests: list<string>}>} $mutant
     */
    private function trace(array $mutant, int $attempt, string $state, bool $queued): void
    {
        $ended = $this->ended[$mutant['id']] ?? null;
        unset($this->ended[$mutant['id']]);
        if ($ended === null || $this->trace === null) {
            return;
        }
        if ($attempt === 1 && $state !== 'timeout' && $ended['wall'] <= $mutant['timeout']) {
            return;
        }

        $line = ['id' => $mutant['id'], 'attempt' => $attempt, 'state' => $state, 'limit' => $mutant['timeout']];
        if (isset($mutant['recorded'])) {
            $line['recorded'] = $mutant['recorded'];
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
            'killed' => sprintf('the process ended while %s ran', $who),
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
        $finish = static function (string $verdictByte, string $message = '') use ($verdict): never {
            @fwrite($verdict, $verdictByte . substr($message, 0, self::MAX_MESSAGE_BYTES));
            // The parent has the verdict. PHP's shutdown (destructors, freeing every object of the warm
            // process, which copies the shared pages first) would cost more than the tests, so skip it.
            posix_kill(posix_getpid(), SIGKILL);
            exit(match ($verdictByte) {
                self::KILLED => 1,
                self::ESCAPED => 0,
                default => 2,
            });
        };

        try {
            foreach ($this->live as $other) {
                fclose($other['verdict']);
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
            pcntl_alarm(max(1, (int) ceil($mutant['timeout'])));

            // A check runs everything and names every test that did not pass; a mutant stops at the first failure.
            // Every test a check runs passed in the recording run: a test that failed or warned there refused the
            // recording, a skipped one got no points, and a dependency of a test that ran had passed. So anything
            // but a pass, a skip included, is a failure of the check. Skipped tests are listed last, so that the
            // parent sees a real failure among the first it names whenever there is one.
            $failures = [];
            $skipped = [];
            $noop = static function (): void {};
            $onEnd = static function (string $id, Outcome $outcome) use ($finish, $check, &$failures, &$skipped): void {
                if ($check) {
                    if ($outcome === Outcome::Skipped) {
                        $skipped[] = sprintf('%s (%s)', $id, $outcome->value);
                    } elseif ($outcome !== Outcome::Pass) {
                        $failures[] = sprintf('%s (%s)', $id, $outcome->value);
                    }
                } elseif ($outcome === Outcome::Fail || $outcome === Outcome::Warned) {
                    $finish(self::KILLED); // never returns
                }
            };
            foreach ($mutant['classes'] as $group) {
                if (!$this->adapter->runClass($group['class'], $group['tests'], $noop, $onEnd)) {
                    if ($check) {
                        $failures[] = sprintf('%s (class-level hook errored)', $group['class']);
                    } else {
                        $finish(self::KILLED); // never returns
                    }
                }
                // A test runner issue that fails PHPUnit's run (failOnPhpunitWarning, failOnPhpunitDeprecation)
                // detects the mutant, as PHPUnit's failing run would under Infection.
                $issues = self::runnerIssuesNamed($this->adapter->runnerIssues());
                if ($issues !== []) {
                    $check ? array_push($failures, ...$issues) : $finish(self::KILLED); // never returns for a mutant
                }
            }

            $failures = [...$failures, ...$skipped];
            $failures === [] ? $finish(self::ESCAPED) : $finish(self::KILLED, self::listOf($failures));
        } catch (\Throwable $e) {
            $finish(self::ERROR, get_class($e) . ': ' . $e->getMessage());
        }
    }

    /** @return array<int, string> id => state of the children that have ended */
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

            $this->listen($pid);
            $heard = $this->live[$pid]['heard'];
            $byte = $heard === '' ? null : $heard[0];
            $this->messages[$child['id']] = substr($heard, 1);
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
            if ($this->trace !== null && $child['id'] > 0) {
                $this->ended[$child['id']] = [
                    'wall' => self::now() - $child['started'],
                    'cpu' => ($usage['ru_utime.tv_sec'] ?? 0) + ($usage['ru_utime.tv_usec'] ?? 0) / 1e6
                        + ($usage['ru_stime.tv_sec'] ?? 0) + ($usage['ru_stime.tv_usec'] ?? 0) / 1e6,
                    'maxrss' => (int) ($usage['ru_maxrss'] ?? 0),
                    'endedBy' => match (true) {
                        $waited !== $pid => 'unknown',
                        $signal === SIGALRM => 'alarm',
                        $signal === SIGKILL && $deadlineKill => 'deadline',
                        $signal !== null => 'signal:' . $signal,
                        default => 'exit',
                    },
                    'alive' => $child['alive'],
                ];
            }

            $finished[$child['id']] = match (true) {
                $byte === self::KILLED => 'killed',
                $byte === self::ESCAPED => 'escaped',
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

    /** Sleeps until a child has news or the nearest hard deadline passes, then enforces deadlines. */
    private function waitForChildOrDeadline(): void
    {
        $read = [];
        $exiting = false;
        foreach ($this->live as $pid => $child) {
            if ($child['closed']) {
                $exiting = true;
            } else {
                $read[$pid] = $child['verdict'];
            }
        }

        $cap = $exiting ? self::EXITING_WAIT_SECONDS : self::MAX_WAIT_SECONDS;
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
                posix_kill($pid, SIGKILL);
                $this->live[$pid]['deadlineKill'] = true;
            }
        }
    }

    /** Takes whatever the socket of a live child holds: its verdict byte and/or its end. */
    private function listen(int $pid): void
    {
        $child = &$this->live[$pid];
        if ($child['closed']) {
            return;
        }

        while (($data = fread($child['verdict'], 8192)) !== false && $data !== '') {
            if (strlen($child['heard']) <= self::MAX_MESSAGE_BYTES) {
                $child['heard'] .= $data;
            }
        }
        $child['closed'] = feof($child['verdict']);
    }

    /** Kills and reaps every live child, so none is left behind as a zombie or an orphan. */
    private function killAll(): void
    {
        foreach ($this->live as $pid => $child) {
            posix_kill($pid, SIGKILL);
        }
        foreach ($this->live as $pid => $child) {
            $status = 0;
            // -1 means it is gone already; there is nothing left to wait for.
            pcntl_waitpid($pid, $status);
            fclose($child['verdict']);
        }
        $this->live = [];
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}

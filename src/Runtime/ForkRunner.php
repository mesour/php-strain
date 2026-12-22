<?php

declare(strict_types=1);

namespace Strain\Runtime;

use RuntimeException;

/**
 * Runs every planned mutant in its own forked child of an already booted process.
 *
 * In the warm mode the parent first runs the suite once (the warm-up; the worker leaves out slow tests,
 * see WarmUpPlan), then forks one child with no mutant active (the null mutant) that runs every test the
 * plan selects, beside the mutants' children (alone first with one job); a failure in either aborts the
 * run, even after every mutant has reported, since it would decide mutants by something other than the
 * mutant.
 *
 * Verdict protocol: before a child ends on purpose it writes one byte to a socket shared only
 * with the parent ('k' killed, 'e' escaped, 'x' followed by a message: the tool itself failed; the
 * null mutant's 'k' is followed by the tests that failed: those the warm-up ran, a newline, those it left out) and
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

    /** Signals whose handlers the warm-up could have changed and the runner relies on. */
    private const RESET_SIGNALS = [SIGCHLD, SIGALRM, SIGINT, SIGTERM];

    /** @var list<resource|false> kept open for the life of a child, see silenceStandardStreams() */
    private static array $nullStreams = [];

    /**
     * pid => live child; `heard` is what it wrote (its verdict byte first), `closed` tells the socket
     * reached EOF, `deadlineKill` that the parent killed it at its hard deadline
     *
     * @var array<int, array{id: int, deadline: float, verdict: resource, heard: string, closed: bool, deadlineKill: bool}>
     */
    private array $live = [];

    /** @var array<int, string> mutant id => what its child wrote after the verdict byte */
    private array $messages = [];

    /** Signal number of a SIGINT or SIGTERM received while children run. */
    private ?int $interrupted = null;

    /**
     * @param array<string, list<string>>|null $warmUpTests class => tests the warm-up runs (see WarmUpPlan);
     *                                                     null = the whole suite
     * @param float|null $nullMutantTimeout seconds the null mutant may take (see WarmUpPlan::nullMutantTimeout);
     *                                      null = five times the warm-up plus one second
     */
    public function __construct(
        private readonly PhpUnitAdapter $adapter,
        private readonly int $jobs,
        private readonly bool $warm,
        private readonly ?array $warmUpTests = null,
        private readonly ?float $nullMutantTimeout = null,
    ) {
        if ($jobs < 1) {
            throw new \InvalidArgumentException('At least one job is needed.');
        }
    }

    /**
     * @param list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>}> $toRun from MutationPlan
     * @param callable(int $id, string $state): void $onResult called in the parent as each mutant finishes
     * @return array<int, string> id => killed|escaped|timeout|error
     * @throws RuntimeException when the planned tests are not in this process's suite or the tool failed in a child
     */
    public function run(array $toRun, callable $onResult): array
    {
        if ($toRun === []) {
            return [];
        }

        $warmUpSeconds = $this->warm ? $this->warmUp() : 0.0;
        // Children run from this build: each class suite can run only once per build, and each child has its own copy.
        self::checkPlanAgainst($toRun, $this->adapter->build());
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
            // The null mutant (id 0) takes one of the jobs and the mutants start beside it; with one job it
            // runs first and alone, as it holds the only one. The run does not end before the null mutant does,
            // and its failure aborts the run, also when every mutant has already reported.
            $nullMutant = $this->warm ? self::nullMutant($toRun, $this->nullMutantTimeout ?? 5 * $warmUpSeconds + 1.0) : null;
            $checking = $nullMutant !== null;
            if ($nullMutant !== null) {
                $this->spawn($nullMutant);
            }

            $next = 0;
            $count = count($toRun);
            while ($next < $count || $this->live !== []) {
                while ($next < $count && count($this->live) < $this->jobs) {
                    $this->spawn($toRun[$next++]);
                }

                $finished = $this->reap();
                if ($nullMutant !== null && array_key_exists(0, $finished)) {
                    $this->checkNullMutant($finished[0], $this->messages[0] ?? '', $nullMutant);
                    $checking = false;
                }
                foreach ($finished as $id => $state) {
                    if ($id !== 0) {
                        $results[$id] = $state;
                        $onResult($id, $state);
                    }
                }

                if ($finished === [] && $this->live !== []) {
                    $this->waitForChildOrDeadline();
                }
            }
            if ($checking) {
                throw new RuntimeException('The run with no mutant active ended without a result.');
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

        if ($failures !== []) {
            throw new RuntimeException(sprintf(
                'Tests that passed in the recording run failed in the warm-up of the mutation run, with no mutant active: %s',
                self::listOf($failures),
            ));
        }

        return self::now() - $started;
    }

    /**
     * The child with no mutant active, which runs every test the plan selects, as the children do. A failure
     * there would decide every mutant those tests cover: for a test the warm-up ran (and passed) it comes from
     * the state the warm-up left behind; a test the warm-up left out runs there for the first time in this process.
     *
     * @param list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>}> $toRun
     * @return array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>}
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

        return ['id' => 0, 'timeout' => $timeout, 'classes' => $classes];
    }

    /**
     * Only a failure of tests the warm-up ran (and passed) is blamed on the warm-up and answered with --no-warm;
     * for tests it left out, --no-warm would only score the mutants by the same failure.
     *
     * @param string $failures what the null mutant's child wrote after its verdict: the failed tests the warm-up
     *                         ran, a newline, the failed tests it left out
     * @param array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>} $nullMutant
     * @throws RuntimeException naming the tests that failed, unless the null mutant passed (escaped)
     */
    private function checkNullMutant(string $state, string $failures, array $nullMutant): void
    {
        if ($state === 'escaped') {
            return;
        }
        [$warmed, $leftOut] = array_pad(explode("\n", $failures, 2), 2, '');
        $messages = [];
        if ($warmed === '' && $leftOut === '') {
            $why = match ($state) {
                'timeout' => sprintf('they did not finish within %.1f s', $nullMutant['timeout']),
                'killed' => 'the process ended while they ran',
                default => 'the child ended without a verdict',
            };
            $messages[] = $this->leavesOutAnyOf($nullMutant)
                // Some of them never ran in the warm-up, so it cannot be told what made them fail.
                ? sprintf('With no mutant active, the tests the mutants select did not pass in the mutation run (%s).'
                    . ' That would decide every mutant they cover.', $why)
                : self::afterWarmUp($why);
        }
        if ($warmed !== '') {
            $messages[] = self::afterWarmUp($warmed);
        }
        if ($leftOut !== '') {
            $messages[] = sprintf(
                'Tests that passed in the recording run failed in the mutation run with no mutant active, where the'
                . ' warm-up did not run them: %s. They would decide every mutant they cover.',
                $leftOut,
            );
        }

        throw new RuntimeException(implode(' ', $messages));
    }

    private static function afterWarmUp(string $what): string
    {
        return sprintf(
            'With no mutant active, tests fail when run again after the warm-up (%s). State the warm-up leaves'
            . ' behind would decide every mutant those tests cover; run with --no-warm.',
            $what,
        );
    }

    /** Whether the warm-up ran this test, or (with a null test) any test of this class. */
    private function warmedUp(string $class, ?string $test = null): bool
    {
        if ($this->warmUpTests === null) {
            return true;
        }
        $tests = $this->warmUpTests[$class] ?? [];

        return $test === null ? $tests !== [] : in_array($test, $tests, true);
    }

    /** @param array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>} $nullMutant */
    private function leavesOutAnyOf(array $nullMutant): bool
    {
        foreach ($nullMutant['classes'] as $group) {
            foreach ($group['tests'] as $test) {
                if (!$this->warmedUp($group['class'], $test)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param list<string> $items */
    private static function listOf(array $items): string
    {
        return implode(', ', array_slice($items, 0, 5)) . (count($items) > 5 ? sprintf(' and %d more', count($items) - 5) : '');
    }

    /**
     * Every class and test the plan names must be in the build the children run from; otherwise every
     * child that selects them would fail inside the tool.
     *
     * @param list<array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>}> $toRun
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
        $this->live[$pid] = [
            'id' => $mutant['id'],
            'deadline' => self::now() + $mutant['timeout'] + self::GRACE_SECONDS,
            'verdict' => $pair[0],
            'heard' => '',
            'closed' => false,
            'deadlineKill' => false,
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
            self::silenceStandardStreams();

            M::$id = $mutant['id'];
            pcntl_alarm(max(1, (int) ceil($mutant['timeout'])));

            // The null mutant (id 0) runs everything and names every failure, the tests the warm-up ran apart
            // from those it left out; a mutant stops at the first.
            $warmed = $leftOut = [];
            $noop = static function (): void {};
            $class = '';
            $failed = function (string $what, ?string $test = null) use (&$warmed, &$leftOut, &$class): void {
                if ($this->warmedUp($class, $test)) {
                    $warmed[] = $what;
                } else {
                    $leftOut[] = $what;
                }
            };
            $onEnd = static function (string $id, Outcome $outcome) use ($finish, $mutant, $failed): void {
                if ($outcome === Outcome::Fail || $outcome === Outcome::Warned) {
                    $mutant['id'] === 0 ? $failed(sprintf('%s (%s)', $id, $outcome->value), $id) : $finish(self::KILLED);
                }
            };
            foreach ($mutant['classes'] as $group) {
                $class = $group['class'];
                if (!$this->adapter->runClass($group['class'], $group['tests'], $noop, $onEnd)) {
                    $mutant['id'] === 0 ? $failed(sprintf('%s (class-level hook errored)', $class)) : $finish(self::KILLED);
                }
            }

            $warmed === [] && $leftOut === []
                ? $finish(self::ESCAPED)
                : $finish(self::KILLED, ($warmed === [] ? '' : self::listOf($warmed)) . "\n" . ($leftOut === [] ? '' : self::listOf($leftOut)));
        } catch (\Throwable $e) {
            $finish(self::ERROR, get_class($e) . ': ' . $e->getMessage());
        }
    }

    /**
     * Points file descriptors 0-2 at /dev/null, so nothing the code under test prints, flushes
     * or logs while the child runs or shuts down can reach the worker's own output.
     */
    private static function silenceStandardStreams(): void
    {
        fclose(STDIN);
        fclose(STDOUT);
        fclose(STDERR);
        // Each open takes the lowest free descriptor: 0, 1 and 2 in turn.
        self::$nullStreams = [fopen('/dev/null', 'r'), fopen('/dev/null', 'w'), fopen('/dev/null', 'w')];
    }

    /** @return array<int, string> id => state of the children that have ended */
    private function reap(): array
    {
        $finished = [];
        foreach ($this->live as $pid => $child) {
            $status = 0;
            $waited = pcntl_waitpid($pid, $status, WNOHANG);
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
                    $child['id'] === 0 ? 'the tests with no mutant active' : 'mutant #' . $child['id'],
                    substr($heard, 1),
                ));
            }
            $signal = $waited === $pid && pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : null;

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

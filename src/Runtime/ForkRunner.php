<?php

declare(strict_types=1);

namespace Strain\Runtime;

use RuntimeException;

/**
 * Runs every planned mutant in its own forked child of an already booted process.
 *
 * Verdict protocol: before a child ends on purpose it writes one byte to a socket shared only
 * with the parent ('k' killed, 'e' escaped, 'x' followed by a message: the tool itself failed) and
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

    /** Signal number of a SIGINT or SIGTERM received while children run. */
    private ?int $interrupted = null;

    public function __construct(
        private readonly PhpUnitAdapter $adapter,
        private readonly int $jobs,
        private readonly bool $warm,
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

        if ($this->warm) {
            $noop = static function (): void {};
            foreach ($this->adapter->build() as $class => $_tests) {
                $this->adapter->runClass($class, null, $noop, $noop);
            }
        }
        // Children run from this build: each class suite can run only once per build, and each child has its own copy.
        self::checkPlanAgainst($toRun, $this->adapter->build());

        // The warm-up ran the target's tests here, and the invoking process may have left dispositions
        // behind too: SIGCHLD ignored would make the kernel reap children before the parent can.
        $previous = [];
        foreach (self::RESET_SIGNALS as $signal) {
            $previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, SIG_DFL);
        }
        $this->interrupted = null;
        $onInterrupt = function (int $signal): void {
            $this->interrupted = $signal;
        };
        pcntl_signal(SIGINT, $onInterrupt);
        pcntl_signal(SIGTERM, $onInterrupt);
        $results = [];

        try {
            $next = 0;
            $count = count($toRun);
            while ($next < $count || $this->live !== []) {
                while ($next < $count && count($this->live) < $this->jobs) {
                    $this->spawn($toRun[$next++]);
                }

                $finished = $this->reap();
                foreach ($finished as $id => $state) {
                    $results[$id] = $state;
                    $onResult($id, $state);
                }

                if ($finished === [] && $this->live !== []) {
                    $this->waitForChildOrDeadline();
                }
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

        $names = array_keys($missing);
        throw new RuntimeException(sprintf(
            '%d test(s) of the recording run are not in the suite PHPUnit builds for the mutation run'
            . ' (does a data provider name its data sets differently in each process?): %s%s',
            count($names),
            implode(', ', array_slice($names, 0, 5)),
            count($names) > 5 ? sprintf(' and %d more', count($names) - 5) : '',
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

            $noop = static function (): void {};
            $onEnd = static function (string $_id, Outcome $outcome) use ($finish): void {
                if ($outcome === Outcome::Fail || $outcome === Outcome::Warned) {
                    $finish(self::KILLED);
                }
            };
            foreach ($mutant['classes'] as $group) {
                if (!$this->adapter->runClass($group['class'], $group['tests'], $noop, $onEnd)) {
                    $finish(self::KILLED);
                }
            }

            $finish(self::ESCAPED);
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
            $deadlineKill = $this->live[$pid]['deadlineKill'];
            fclose($child['verdict']);
            unset($this->live[$pid]);

            if ($byte === self::ERROR) {
                throw new RuntimeException(sprintf('The tool failed while running mutant #%d: %s', $child['id'], substr($heard, 1)));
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
        $wait = min($cap, max(0.0, min(array_column($this->live, 'deadline')) - self::now()));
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

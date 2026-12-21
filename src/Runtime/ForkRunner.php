<?php

declare(strict_types=1);

namespace Strain\Runtime;

use RuntimeException;

/**
 * Runs every planned mutant in its own forked child of an already booted process.
 *
 * Verdict protocol: before a child exits on purpose it writes one byte to a socket shared only
 * with the parent ('k' killed, 'e' escaped, 'x' error) and then exits with 1, 0 or 2. The parent
 * decides by that byte, never by the exit code alone, because the code under test can call
 * exit() with any code. A child that ends without a verdict was ended by the code under test:
 * a normal exit (exit(), fatal error) is `killed`, a signal (its own alarm, the parent's SIGKILL
 * after the hard deadline, a crash) is `timeout`.
 */
final class ForkRunner
{
    private const KILLED = 'k';
    private const ESCAPED = 'e';
    private const ERROR = 'x';

    /** Extra time past a mutant's timeout before the parent kills its child. */
    private const GRACE_SECONDS = 2.0;

    /** @var list<resource|false> kept open for the life of a child, see silenceStandardStreams() */
    private static array $nullStreams = [];

    /** @var array<int, array{id: int, deadline: float, verdict: resource}> pid => live child */
    private array $live = [];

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
        $this->adapter->build();

        // Blocked signals stay pending, so a child ending between two checks still wakes the wait below.
        $mask = [];
        pcntl_sigprocmask(SIG_BLOCK, [SIGCHLD, SIGINT, SIGTERM], $mask);
        $results = [];

        try {
            $next = 0;
            $count = count($toRun);
            while ($next < $count || $this->live !== []) {
                while ($next < $count && count($this->live) < $this->jobs) {
                    $this->spawn($toRun[$next++], $mask);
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
            pcntl_sigprocmask(SIG_SETMASK, $mask);
        }

        return $results;
    }

    /**
     * @param array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>} $mutant
     * @param list<int> $mask signal mask to restore in the child
     */
    private function spawn(array $mutant, array $mask): void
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
            $this->child($mutant, $pair[1], $mask);
        }

        fclose($pair[1]);
        stream_set_blocking($pair[0], false);
        $this->live[$pid] = [
            'id' => $mutant['id'],
            'deadline' => self::now() + $mutant['timeout'] + self::GRACE_SECONDS,
            'verdict' => $pair[0],
        ];
    }

    /**
     * Runs in the child and never returns into the parent's loop.
     *
     * @param array{id: int, timeout: float, classes: list<array{class: string, tests: list<string>}>} $mutant
     * @param resource $verdict
     * @param list<int> $mask
     */
    private function child(array $mutant, $verdict, array $mask): never
    {
        $finish = static function (string $verdictByte) use ($verdict): never {
            @fwrite($verdict, $verdictByte);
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

            pcntl_sigprocmask(SIG_SETMASK, $mask);
            pcntl_signal(SIGALRM, SIG_DFL);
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
        } catch (\Throwable) {
            $finish(self::ERROR);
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
            if (pcntl_waitpid($pid, $status, WNOHANG) !== $pid) {
                continue;
            }

            $byte = fread($child['verdict'], 1);
            fclose($child['verdict']);
            unset($this->live[$pid]);

            $finished[$child['id']] = match (true) {
                $byte === self::KILLED => 'killed',
                $byte === self::ESCAPED => 'escaped',
                $byte === self::ERROR => 'error',
                pcntl_wifsignaled($status) => 'timeout',
                default => 'killed',
            };
        }

        return $finished;
    }

    /** Sleeps until a child changes state or the nearest hard deadline passes, then enforces deadlines. */
    private function waitForChildOrDeadline(): void
    {
        $nearest = min(array_column($this->live, 'deadline'));
        $wait = max(0.001, $nearest - self::now());
        $seconds = (int) $wait;
        $info = [];
        $signal = pcntl_sigtimedwait([SIGCHLD, SIGINT, SIGTERM], $info, $seconds, (int) (($wait - $seconds) * 1e9));
        if ($signal === SIGINT || $signal === SIGTERM) {
            throw new RuntimeException(sprintf('Interrupted by signal %d.', $signal));
        }

        $now = self::now();
        foreach ($this->live as $pid => $child) {
            if ($child['deadline'] <= $now) {
                posix_kill($pid, SIGKILL);
            }
        }
    }

    /** Kills and reaps every live child, so none is left behind as a zombie or an orphan. */
    private function killAll(): void
    {
        foreach ($this->live as $pid => $child) {
            posix_kill($pid, SIGKILL);
        }
        foreach ($this->live as $pid => $child) {
            $status = 0;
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

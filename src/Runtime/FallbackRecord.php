<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * Records the fallback tests (PhpUnitAdapter::fallbackTests()) with no mutant active: fallback runs of the record
 * variant, each the project's own PHPUnit in a new process over the compiled sources (FallbackJob, FallbackCommand,
 * FallbackResult), up to $jobs of them at a time, each with a fresh, empty outDir under <workDir>/fallback/record/.
 *
 * With granularity 'test' each fallback test gets a process of its own (a data set is a test), so that what it reached
 * is known per test, as in the shared process; with 'class' the fallback tests of one class share one process, and
 * each of them gets what that process reached and an even share of its time. A fallback test that depends on other
 * tests runs together with them, in the same process. What a process reached counts for its tests, also what it
 * reached outside of any test (the bootstrap, data providers, loading the test files): the process ran for them alone.
 * A test PHPUnit skipped (or marked incomplete) reached nothing, as in the shared recording. A test's time is the time
 * of its whole process, PHP's and PHPUnit's start included, which a fallback run of the test pays every time.
 *
 * It needs PHP's own `file` stream wrapper (SourceInterceptor disabled): proc_open() cannot give a process a file
 * opened through a wrapper of PHP code.
 */
final class FallbackRecord
{
    /**
     * @param 'test'|'class' $granularity
     * @param int|null $randomSeed the seed of the shared process's random order (PhpUnitAdapter::randomSeed()), which
     *                             every fallback run gets, see FallbackCommand::for()
     * @param bool $coverage an extension requires code coverage collection, see FallbackCommand::for()
     */
    public function __construct(
        private readonly string $workDir,
        private readonly string $mapFile,
        private readonly string $projectDir,
        private readonly string $phpunitXml,
        private readonly int $major,
        private readonly string $granularity,
        private readonly int $jobs,
        private readonly ?int $randomSeed = null,
        private readonly bool $coverage = false,
    ) {
        if (!in_array($granularity, ['test', 'class'], true)) {
            throw new \InvalidArgumentException("Unknown granularity of the fallback recording: $granularity.");
        }
        if ($jobs < 1) {
            throw new \InvalidArgumentException("At least one fallback process must run at a time, not $jobs.");
        }
    }

    /**
     * `classes` holds an overhead of 0 for each class of a fallback test: the time of a fallback test is its process's
     * whole time already. Points and probes are ascending. `skipped` lists the fallback tests PHPUnit skipped (or marked
     * incomplete), which reached nothing; it is not part of a recording.
     *
     * @param array<string, string> $fallbackTests test id => reason, in PHPUnit order
     * @param array<string, string> $classOf test id => its class, for the fallback tests and the tests they depend on
     *                                       (one missing is taken from the test id)
     * @param array<string, list<string>> $dependencies test id => the test ids it depends on, transitively
     * @return array{tests: array<string, array{class: string, ms: float, points: list<int>, probes: list<int>, depends: list<string>, fallback: string}>, classes: array<string, array{overheadMs: float}>, skipped: list<string>}
     * @throws BaselineFailed naming the tests of each process that failed with no mutant, and the files that hold what
     *                        its PHPUnit printed
     * @throws \RuntimeException when a fallback run cannot say what its tests did (FallbackResult's tool-error), naming
     *                           the files that hold what its PHPUnit printed
     */
    public function run(array $fallbackTests, array $classOf, array $dependencies = []): array
    {
        if ($fallbackTests === []) {
            return ['tests' => [], 'classes' => [], 'skipped' => []];
        }
        $classOf = static fn (string $id): string => $classOf[$id] ?? (string) strstr($id, '::', true);

        $units = [];
        foreach (array_keys($fallbackTests) as $id) {
            if ($this->granularity === 'test') {
                $units[] = [$id];
            } else {
                $units[$classOf($id)][] = $id;
            }
        }
        $units = array_values($units);

        $dir = $this->workDir . '/fallback/record';
        // Left by an earlier recording in the same work directory.
        self::removeDir($dir);
        if (!@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create the directory $dir.");
        }
        $iniDir = FallbackCommand::prepareIniDir($this->workDir);

        $results = [];
        $running = [];
        $next = 0;
        try {
            while ($next < count($units) || $running !== []) {
                while ($next < count($units) && count($running) < $this->jobs) {
                    $running[$next] = $this->start($next, $units[$next], $dir, $iniDir, $dependencies, $classOf);
                    $next++;
                }
                $ended = false;
                foreach ($running as $n => $process) {
                    $status = proc_get_status($process['handle']);
                    if ($status['running']) {
                        continue;
                    }
                    $ms = (hrtime(true) - $process['started']) / 1e6;
                    proc_close($process['handle']);
                    unset($running[$n]);
                    $ended = true;
                    // A wait status as pcntl_waitpid() gives it (the exit code in the second byte).
                    $waitStatus = $status['signaled'] ? $status['termsig'] : $status['exitcode'] << 8;
                    $results[$n] = ['result' => FallbackResult::read($process['job'], $waitStatus), 'ms' => $ms];
                }
                if (!$ended) {
                    usleep(2_000);
                }
            }
        } finally {
            // Waits for what is still running when starting one failed.
            foreach ($running as $process) {
                proc_close($process['handle']);
            }
        }

        $tests = [];
        $classes = [];
        $skippedTests = [];
        $errors = [];
        $failures = [];
        foreach ($units as $n => $unit) {
            ['result' => $result, 'ms' => $ms] = $results[$n];
            if ($result['outcome'] === 'tool-error') {
                $errors[] = sprintf('%1$s (PHPUnit printed to %2$s/%3$d.stdout and %2$s/%3$d.stderr)', $result['message'], $dir, $n);
                continue;
            }
            if ($result['outcome'] === 'failed') {
                $failures[] = sprintf(
                    '%1$s (in a separate PHPUnit process: %2$s PHPUnit printed to %3$s/%4$d.stdout and %3$s/%4$d.stderr.)',
                    implode(', ', $unit),
                    $result['message'],
                    $dir,
                    $n,
                );
                continue;
            }
            foreach ($unit as $id) {
                $skipped = in_array($id, $result['skipped'], true);
                if ($skipped) {
                    $skippedTests[] = $id;
                }
                $tests[$id] = [
                    'class' => $classOf($id),
                    'ms' => $ms / count($unit),
                    'points' => $skipped ? [] : $result['hits'],
                    'probes' => $skipped ? [] : $result['probes'],
                    'depends' => $dependencies[$id] ?? [],
                    'fallback' => $fallbackTests[$id],
                ];
                $classes[$classOf($id)] = ['overheadMs' => 0.0];
            }
        }
        if ($errors !== []) {
            throw new \RuntimeException(implode(' ', $errors));
        }
        if ($failures !== []) {
            throw new BaselineFailed($failures);
        }

        // In PHPUnit order.
        return [
            'tests' => array_replace(array_intersect_key($fallbackTests, $tests), $tests),
            'classes' => $classes,
            'skipped' => array_values(array_intersect(array_keys($fallbackTests), $skippedTests)),
        ];
    }

    /**
     * Starts the fallback run of one unit (with the tests its tests depend on) in a new, empty outDir.
     *
     * @param list<string> $unit
     * @param array<string, list<string>> $dependencies
     * @param \Closure(string): string $classOf
     * @return array{handle: resource, job: FallbackJob, started: int|float}
     */
    private function start(int $n, array $unit, string $dir, string $iniDir, array $dependencies, \Closure $classOf): array
    {
        $selected = [];
        foreach ($unit as $id) {
            foreach ([...$dependencies[$id] ?? [], $id] as $test) {
                $selected[$classOf($test)][$test] = true;
            }
        }
        $selected = array_map(array_keys(...), $selected);

        $outDir = "$dir/$n";
        if (!@mkdir($outDir) && !is_dir($outDir)) {
            throw new \RuntimeException("Cannot create the directory $outDir.");
        }
        // What a run leaves there decides its result, so it must start empty.
        if (array_diff((array) @scandir($outDir), ['.', '..']) !== []) {
            throw new \RuntimeException("The directory of a fallback run is not empty: $outDir.");
        }
        $job = new FallbackJob('record', 0, $this->mapFile, $outDir, $this->projectDir, $this->phpunitXml, $selected);
        $jobFile = "$dir/$n.job.json";
        $job->toFile($jobFile);
        ['argv' => $argv, 'env' => $env] = FallbackCommand::for($job, $jobFile, $iniDir, $this->major, $this->randomSeed, $this->coverage);

        $started = hrtime(true);

        return ['handle' => $this->open($argv, $env, "$dir/$n"), 'job' => $job, 'started' => $started];
    }

    /**
     * What PHPUnit reaches outside of tests when it runs none: one record-mode process that lists the tests
     * (FallbackCommand::forListing()) runs the bootstrap and every data provider, as the shared process does before its
     * first test and every fallback run does again before its own. Its points are the outside points of a recording in
     * which no test runs in the shared process (the worker's --fallback-all); its probes, which the shared process does
     * not keep, are left out of what a fallback test reached (MutationPlan). Its output goes to
     * <workDir>/fallback/list.stdout and .stderr.
     *
     * @return array{points: list<int>, probes: list<int>} each ascending
     * @throws \RuntimeException when the process cannot say what it reached (FallbackResult::readListing())
     */
    public function outside(): array
    {
        $dir = $this->workDir . '/fallback';
        $outDir = "$dir/list";
        self::removeDir($outDir);
        if (!@mkdir($outDir, 0777, true) && !is_dir($outDir)) {
            throw new \RuntimeException("Cannot create the directory $outDir.");
        }
        $iniDir = FallbackCommand::prepareIniDir($this->workDir);
        $job = new FallbackJob('record', 0, $this->mapFile, $outDir, $this->projectDir, $this->phpunitXml, []);
        $job->toFile("$dir/list.job.json");
        ['argv' => $argv, 'env' => $env] = FallbackCommand::forListing($job, "$dir/list.job.json", $iniDir, $this->major, $this->randomSeed);

        $handle = $this->open($argv, $env, "$dir/list");
        do {
            usleep(2_000);
            $status = proc_get_status($handle);
        } while ($status['running']);
        proc_close($handle);
        $result = FallbackResult::readListing($job, $status['signaled'] ? $status['termsig'] : $status['exitcode'] << 8);
        if ($result['outcome'] !== 'passed') {
            throw new \RuntimeException(sprintf('%1$s (PHPUnit printed to %2$s.stdout and %2$s.stderr)', $result['message'], "$dir/list"));
        }

        return ['points' => $result['hits'], 'probes' => $result['probes']];
    }

    /**
     * Starts a fallback process from the project directory, its output in <$output>.stdout and .stderr, without the
     * descriptors 3 to 9 of this process (in the mutation phase the report descriptor and the verdict sockets of its
     * children among them; a /bin/sh in between closes them, as for FallbackRunner's runs). PHP's own `file` wrapper must
     * be in place (SourceInterceptor disabled, or SourceInterceptor::natively()).
     *
     * @param list<string> $argv
     * @param array<string, string> $env
     * @return resource
     */
    private function open(array $argv, array $env, string $output)
    {
        $handle = @proc_open(
            ['/bin/sh', '-c', 'exec 3>&- 4>&- 5>&- 6>&- 7>&- 8>&- 9>&-; exec "$@"', 'strain-fallback', ...$argv],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$output.stdout", 'w'], 2 => ['file', "$output.stderr", 'w']],
            $pipes,
            $this->projectDir,
            $env,
        );
        if (!is_resource($handle)) {
            throw new \RuntimeException('Cannot start PHPUnit for a fallback run: ' . implode(' ', $argv));
        }

        return $handle;
    }

    /** Removes $dir and what it holds, never following a link. */
    private static function removeDir(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);

            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        if (!@rmdir($dir)) {
            throw new \RuntimeException("Cannot remove the directory $dir of an earlier recording.");
        }
    }
}

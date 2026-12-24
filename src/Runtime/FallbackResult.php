<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * Reads what a fallback run left in its job's outDir, once its PHPUnit process has ended.
 *
 * - `tool-error`: the run cannot say what the tests did with the job's sources and mutant: PHPUnit ended by a signal,
 *   a process could not be set up or loaded a source past the tool (error.<tag>), no process ran the prepend file
 *   (no started.<tag>: the original sources ran), the JUnit log is unreadable, or it does not show the selected tests
 *   run (one missing, or one not selected), unless a selected test failed or a class's before-class method did; also
 *   a run exiting 0 with no JUnit log or with a failure in it, and one exiting non-zero with no JUnit log and no
 *   mutant active.
 * - `passed`: PHPUnit exited 0 and the JUnit log has exactly the selected tests, none failed.
 * - `failed`: PHPUnit exited non-zero otherwise: a selected test failed, a before-class method of a selected class
 *   failed (the class's suite is in the log without a test), PHPUnit failed the run for other reasons (warnings, risky
 *   tests…), or, with a mutant active, it ended before writing the JUnit log (an exception in the bootstrap, exit() or
 *   a fatal error in the code under test). Whether the mutant's code was reached is not known: the mutate variant
 *   reads M::$id and leaves no trace, so a failure the mutant did not cause (out of memory, say) is `failed` too.
 *
 * In record mode the run also gives the mutants and probes its processes reached (the hit files), and which selected
 * tests PHPUnit skipped or marked incomplete. PHPUnit 13 logs a test that #[Repeat] or #[Retry] runs more than once
 * once per run ("… (repetition 1 of 3)", "… (attempt 2 of 3)"); such cases count as the one test, failed when one
 * failed, its time the sum.
 *
 * With no mutant, the two cases where PHPUnit ran no selected test differ: no JUnit log is a `tool-error`, as nothing
 * says which tests failed, while an empty suite of a selected class is `failed`, naming the class, as its tests did
 * not pass (a baseline failure the caller can name). With a mutant active, any before-class failure reads `failed`,
 * an environment fault or a skip under failOnSkipped included: the same limitation as with no log.
 */
final class FallbackResult
{
    /**
     * @param int $waitStatus the status of PHPUnit's process as pcntl_waitpid() gives it
     * @return array{outcome: 'passed'|'failed'|'tool-error', message: string, tests: array<string, float>, skipped: list<string>, hits: list<int>, probes: list<int>}
     *         tests: the test ids of the JUnit log => seconds; skipped: those of them skipped or incomplete; hits and
     *         probes: ascending
     */
    public static function read(FallbackJob $job, int $waitStatus): array
    {
        $hits = [];
        $probes = [];
        $skipped = [];
        $result = static function (string $outcome, string $message, array $tests = []) use (&$hits, &$probes, &$skipped): array {
            return ['outcome' => $outcome, 'message' => $message, 'tests' => $tests, 'skipped' => $skipped, 'hits' => $hits, 'probes' => $probes];
        };
        $toolError = static function (string $message) use ($result, &$hits, &$probes, &$skipped): array {
            [$hits, $probes, $skipped] = [[], [], []];

            return $result('tool-error', "Fallback run: $message");
        };

        if (!pcntl_wifexited($waitStatus)) {
            return $toolError(pcntl_wifsignaled($waitStatus)
                ? sprintf('PHPUnit was ended by signal %d.', pcntl_wtermsig($waitStatus))
                : sprintf('PHPUnit did not exit (wait status %d).', $waitStatus));
        }
        $exit = pcntl_wexitstatus($waitStatus);

        $errors = [];
        foreach (self::filesIn($job->outDir, 'error.') as $file) {
            $errors[] = trim((string) @file_get_contents($file));
        }
        if ($errors !== []) {
            return $toolError(implode(' ', array_unique($errors)));
        }
        if (self::filesIn($job->outDir, 'started.') === []) {
            return $toolError(sprintf(
                'the prepend file did not run in PHPUnit\'s process (exit code %d), so the original sources ran;'
                . ' PHP_INI_SCAN_DIR or auto_prepend_file may be overridden.',
                $exit,
            ));
        }

        if ($job->mode === 'record') {
            $reached = self::reached($job->outDir);
            if (is_string($reached)) {
                return $toolError($reached);
            }
            [$hits, $probes] = $reached;
        }

        $log = $job->outDir . '/junit.xml';
        if (!is_file($log)) {
            if ($exit === 0) {
                return $toolError('PHPUnit exited 0 but wrote no JUnit log.');
            }
            // Only an active mutant can be blamed for it; with none, nothing says a test failed.
            return $job->mutant === 0
                ? $toolError(sprintf('PHPUnit exited %d before writing its JUnit log, with no mutant active.', $exit))
                : $result('failed', sprintf('PHPUnit exited %d before writing its JUnit log.', $exit));
        }
        $parsed = self::parseLog($log);
        if ($parsed === null) {
            return $toolError("cannot read the JUnit log $log.");
        }
        ['cases' => $cases, 'emptySuites' => $emptySuites] = $parsed;

        $tests = [];
        $failedIds = [];
        $skippedIds = [];
        foreach ($cases as ['id' => $id, 'seconds' => $seconds, 'failed' => $caseFailed, 'skipped' => $caseSkipped]) {
            // A run of a test #[Repeat] or #[Retry] runs more than once (PHPUnit 13).
            $test = preg_replace('/ \((?:repetition|attempt) \d+ of \d+\)$/D', '', $id);
            if ($test !== $id && !self::selected($job->tests, $id) && self::selected($job->tests, $test)) {
                $id = $test;
            }
            $tests[$id] = ($tests[$id] ?? 0.0) + $seconds;
            $failedIds[$id] = ($failedIds[$id] ?? false) || $caseFailed;
            $skippedIds[$id] = ($skippedIds[$id] ?? true) && $caseSkipped;
        }
        $failed = [];
        $unselected = [];
        foreach (array_keys($tests) as $id) {
            if (!self::selected($job->tests, $id)) {
                $unselected[] = $id;
            } elseif ($failedIds[$id]) {
                $failed[] = $id;
            }
        }
        $skipped = array_keys(array_filter($skippedIds));
        $missing = self::missing($job->tests, array_keys($tests));
        $mismatch = sprintf(
            'selected tests did not run: expected %s; the JUnit log has %s.',
            self::describe($job),
            $tests === [] ? 'no test' : implode(', ', array_keys($tests)),
        );

        if ($exit === 0) {
            if ($unselected !== [] || $missing !== []) {
                return $toolError($mismatch);
            }
            if ($failed !== []) {
                return $toolError('PHPUnit exited 0 but the JUnit log has failed tests: ' . implode(', ', $failed) . '.');
            }

            return $result('passed', '', $tests);
        }
        if ($unselected !== []) {
            return $toolError($mismatch);
        }
        if ($failed !== []) {
            return $result('failed', 'Failed: ' . implode(', ', $failed) . '.', $tests);
        }
        if ($missing !== []) {
            // A before-class method (setUpBeforeClass(), #[BeforeClass]) that throws: PHPUnit runs none of the class's
            // tests and logs the class's <testsuite> without a <testcase>. A class the filter left out has no suite.
            $classes = array_keys($missing);
            if (array_diff($classes, $emptySuites) === []) {
                return $result('failed', sprintf(
                    'PHPUnit exited %d and ran no test of %s (a before-class method failed).',
                    $exit,
                    implode(', ', $classes),
                ), $tests);
            }

            return $toolError($mismatch);
        }

        return $result('failed', sprintf('PHPUnit exited %d with every selected test passing in its JUnit log: an issue PHPUnit fails the run on (see its output).', $exit), $tests);
    }

    /**
     * Reads what the run of FallbackCommand::forListing() left, in record mode: `passed` with the mutants and probes its
     * processes reached (ascending) when PHPUnit exited 0, every process ran the prepend file and none left an error
     * file; otherwise `tool-error`, as with no test run nothing can be blamed on a test.
     *
     * @param int $waitStatus the status of PHPUnit's process as pcntl_waitpid() gives it
     * @return array{outcome: 'passed'|'tool-error', message: string, hits: list<int>, probes: list<int>}
     */
    public static function readListing(FallbackJob $job, int $waitStatus): array
    {
        $toolError = static fn (string $message): array => ['outcome' => 'tool-error', 'message' => "Listing the tests: $message", 'hits' => [], 'probes' => []];
        if (!pcntl_wifexited($waitStatus) || pcntl_wexitstatus($waitStatus) !== 0) {
            return $toolError(pcntl_wifexited($waitStatus)
                ? sprintf('PHPUnit exited %d.', pcntl_wexitstatus($waitStatus))
                : sprintf('PHPUnit did not exit (wait status %d).', $waitStatus));
        }
        $errors = [];
        foreach (self::filesIn($job->outDir, 'error.') as $file) {
            $errors[] = trim((string) @file_get_contents($file));
        }
        if ($errors !== []) {
            return $toolError(implode(' ', array_unique($errors)));
        }
        if (self::filesIn($job->outDir, 'started.') === []) {
            return $toolError('the prepend file did not run in PHPUnit\'s process; PHP_INI_SCAN_DIR or auto_prepend_file may be overridden.');
        }
        $reached = self::reached($job->outDir);
        if (is_string($reached)) {
            return $toolError($reached);
        }

        return ['outcome' => 'passed', 'message' => '', 'hits' => $reached[0], 'probes' => $reached[1]];
    }

    /**
     * The union of the hit files in $dir, each listing what the record variant wrote into M::$r: mutant N as N, probe
     * P as -P.
     *
     * @return array{list<int>, list<int>}|string the mutants and the probes, each ascending, or why a file is unreadable
     */
    private static function reached(string $dir): array|string
    {
        $hits = [];
        $probes = [];
        foreach (self::filesIn($dir, 'hits.') as $file) {
            $ids = json_decode((string) @file_get_contents($file), true);
            if (!is_array($ids) || !array_is_list($ids) || $ids !== array_filter($ids, 'is_int')) {
                return "cannot read the hit file $file.";
            }
            foreach ($ids as $id) {
                if ($id > 0) {
                    $hits[$id] = true;
                } else {
                    $probes[-$id] = true;
                }
            }
        }
        $hits = array_keys($hits);
        sort($hits);
        $probes = array_keys($probes);
        sort($probes);

        return [$hits, $probes];
    }

    /**
     * The test cases of a JUnit log as PHPUnit 10.5 to 13.5 write it: <testcase name="method[ with data set …]"
     * class="Class" time="seconds">, a failed one holding <failure> or <error>, a skipped or incomplete one <skipped>. A
     * PHPT test case has no class: PHPT tests are not run by fallback runs. PHPUnit's events of isolated tests reach
     * the logger in PHPUnit's own process, so they are in the log as well. A <testsuite> is named after its class (or
     * "Class::method" for the data sets of a test); one that holds no <testcase> is listed in emptySuites.
     *
     * @return array{cases: list<array{id: string, seconds: float, failed: bool, skipped: bool}>, emptySuites: list<string>}|null
     *         null = not a JUnit log
     */
    private static function parseLog(string $log): ?array
    {
        $xml = @file_get_contents($log);
        $document = new \DOMDocument();
        if (!is_string($xml) || $xml === '' || !@$document->loadXML($xml) || $document->documentElement?->nodeName !== 'testsuites') {
            return null;
        }
        $cases = [];
        foreach ($document->getElementsByTagName('testcase') as $case) {
            $class = $case->getAttribute('class');
            $name = $case->getAttribute('name');
            if ($class === '' || $name === '') {
                return null;
            }
            $failed = false;
            $skipped = false;
            foreach ($case->childNodes as $child) {
                $failed = $failed || in_array($child->nodeName, ['failure', 'error'], true);
                $skipped = $skipped || $child->nodeName === 'skipped';
            }
            // A test case PHPUnit did not see finish has no time.
            $time = $case->getAttribute('time');
            $cases[] = ['id' => $class . '::' . $name, 'seconds' => is_numeric($time) ? (float) $time : 0.0, 'failed' => $failed, 'skipped' => $skipped];
        }
        $emptySuites = [];
        foreach ($document->getElementsByTagName('testsuite') as $suite) {
            if ($suite->getElementsByTagName('testcase')->length === 0) {
                $emptySuites[] = $suite->getAttribute('name');
            }
        }

        return ['cases' => $cases, 'emptySuites' => $emptySuites];
    }

    /** @param array<string, list<string>|null> $selection */
    private static function selected(array $selection, string $id): bool
    {
        foreach ($selection as $class => $ids) {
            if ($ids === null ? str_starts_with($id, $class . '::') : self::matchesAny($ids, $id)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $ids a test id of a method matches each of its data sets */
    private static function matchesAny(array $ids, string $id): bool
    {
        foreach ($ids as $selected) {
            if ($id === $selected || str_starts_with($id, $selected . ' with data set ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, list<string>|null> $selection
     * @param list<string> $ran
     * @return array<string, list<string>> class => its selected test ids (or the class itself) with no test in $ran
     */
    private static function missing(array $selection, array $ran): array
    {
        $missing = [];
        foreach ($selection as $class => $ids) {
            foreach ($ids ?? [$class] as $selected) {
                $found = false;
                foreach ($ran as $id) {
                    $found = $found || ($ids === null ? str_starts_with($id, $class . '::') : self::matchesAny([$selected], $id));
                }
                if (!$found) {
                    $missing[$class][] = $selected;
                }
            }
        }

        return $missing;
    }

    private static function describe(FallbackJob $job): string
    {
        $parts = [];
        foreach ($job->tests as $class => $ids) {
            $parts[] = $ids === null ? "$class (whole class)" : implode(', ', $ids);
        }

        return $parts === [] ? 'no test' : implode(', ', $parts);
    }

    /** @return list<string> the files in $dir whose name starts with $prefix, ignoring unfinished (.tmp) ones */
    private static function filesIn(string $dir, string $prefix): array
    {
        $files = [];
        foreach (@scandir($dir) ?: [] as $name) {
            if (str_starts_with($name, $prefix) && !str_ends_with($name, '.tmp')) {
                $files[] = $dir . '/' . $name;
            }
        }

        return $files;
    }
}

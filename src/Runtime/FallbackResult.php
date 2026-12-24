<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * Reads what a fallback run left in its job's outDir, once its PHPUnit process has ended.
 *
 * - `tool-error`: the run cannot say what the tests did with the job's sources and mutant: PHPUnit ended by a signal,
 *   a process could not be set up or loaded a source past the tool (error.<pid>), no process ran the prepend file
 *   (no started.<pid>: the original sources ran), the JUnit log is unreadable, or it does not show the selected tests
 *   run (one missing, or one not selected), unless a selected test failed; also a run exiting 0 with no JUnit log or
 *   with a failure in it.
 * - `passed`: PHPUnit exited 0 and the JUnit log has exactly the selected tests, none failed.
 * - `failed`: PHPUnit exited non-zero otherwise: a selected test failed, PHPUnit failed the run for other reasons
 *   (warnings, risky tests…), or it ended before writing the JUnit log (an exception in the bootstrap, exit() or a
 *   fatal error in the code under test).
 */
final class FallbackResult
{
    /**
     * @param int $waitStatus the status of PHPUnit's process as pcntl_waitpid() gives it
     * @return array{outcome: 'passed'|'failed'|'tool-error', message: string, tests: array<string, float>, hits: list<int>}
     */
    public static function read(FallbackJob $job, int $waitStatus): array
    {
        $result = static fn (string $outcome, string $message, array $tests = [], array $hits = []): array
            => ['outcome' => $outcome, 'message' => $message, 'tests' => $tests, 'hits' => $hits];
        $toolError = static fn (string $message): array => $result('tool-error', "Fallback run: $message");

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

        $hits = [];
        foreach ($job->mode === 'record' ? self::filesIn($job->outDir, 'hits.') : [] as $file) {
            $ids = json_decode((string) @file_get_contents($file), true);
            if (!is_array($ids) || !array_is_list($ids) || $ids !== array_filter($ids, 'is_int')) {
                return $toolError("cannot read the hit file $file.");
            }
            foreach ($ids as $id) {
                $hits[$id] = true;
            }
        }
        $hits = array_keys($hits);
        sort($hits);

        $log = $job->outDir . '/junit.xml';
        if (!is_file($log)) {
            return $exit === 0
                ? $toolError('PHPUnit exited 0 but wrote no JUnit log.')
                : $result('failed', sprintf('PHPUnit exited %d before writing its JUnit log.', $exit), [], $hits);
        }
        $cases = self::testCases($log);
        if ($cases === null) {
            return $toolError("cannot read the JUnit log $log.");
        }

        $tests = [];
        $failed = [];
        $unselected = [];
        foreach ($cases as ['id' => $id, 'seconds' => $seconds, 'failed' => $caseFailed]) {
            $tests[$id] = $seconds;
            if (!self::selected($job->tests, $id)) {
                $unselected[] = $id;
            } elseif ($caseFailed) {
                $failed[] = $id;
            }
        }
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

            return $result('passed', '', $tests, $hits);
        }
        if ($unselected !== []) {
            return $toolError($mismatch);
        }
        if ($failed !== []) {
            return $result('failed', 'Failed: ' . implode(', ', $failed) . '.', $tests, $hits);
        }
        if ($missing !== []) {
            return $toolError($mismatch);
        }

        return $result('failed', sprintf('PHPUnit exited %d with every selected test passing in its JUnit log.', $exit), $tests, $hits);
    }

    /**
     * The test cases of a JUnit log as PHPUnit 10.5 to 13.5 write it: <testcase name="method[ with data set …]"
     * class="Class" time="seconds">, a failed one holding <failure> or <error>. A PHPT test case has no class: PHPT
     * tests are not run by fallback runs. PHPUnit's events of isolated tests
     * reach the logger in PHPUnit's own process, so they are in the log as well.
     *
     * @return list<array{id: string, seconds: float, failed: bool}>|null null = not a JUnit log
     */
    private static function testCases(string $log): ?array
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
            foreach ($case->childNodes as $child) {
                $failed = $failed || in_array($child->nodeName, ['failure', 'error'], true);
            }
            // A test case PHPUnit did not see finish has no time.
            $time = $case->getAttribute('time');
            $cases[] = ['id' => $class . '::' . $name, 'seconds' => is_numeric($time) ? (float) $time : 0.0, 'failed' => $failed];
        }

        return $cases;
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
     * @return list<string> selected test ids, or classes, with no test of theirs in $ran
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
                    $missing[] = $selected;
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

<?php

declare(strict_types=1);

namespace Strain\Runtime;

use PHPUnit\Framework\Test;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\TestSuite;
use PHPUnit\Metadata\Parser\Registry as MetadataRegistry;
use PHPUnit\Runner\Phpt\TestCase as PhptTestCase;
use PHPUnit\Runner\PhptTestCase as LegacyPhptTestCase;

/**
 * Which tests the shared process cannot run as PHPUnit runs them, and why: they are fallback tests, which run through
 * the project's own PHPUnit in a process of their own (FallbackJob, FallbackCommand), or excluded tests, which take no
 * part in mutation testing. And the --filter of a fallback run, which selects exactly its tests.
 *
 * Next to PhpUnitAdapter and the SuiteFactory implementations, the only file that touches PHPUnit's internal API (the
 * metadata parser, the classes of test suites and PHPT tests); filter() touches none of it.
 */
final class FallbackTests
{
    /** #[RunInSeparateProcess], #[RunTestsInSeparateProcesses], #[RunClassInSeparateProcess] up to PHPUnit 12, the annotations up to 11, or processIsolation="true". */
    public const PROCESS_ISOLATION = 'process isolation';

    /** PHPUnit 13 runs the test more than once and decides by all its runs. */
    public const REPEAT = '#[Repeat]';

    /** PHPUnit 13 runs the test again when it fails and decides by its last run. */
    public const RETRY = '#[Retry]';

    /** In the shared process the test would be skipped, as the test it depends on does not run there. */
    public const DEPENDS = 'depends on a fallback test';

    /** Every test runs in the fallback run, as the worker's --fallback-all asks (PhpUnitAdapter::fallbackAll()). */
    public const ALL = '--fallback-all';

    /** The worker's --fallback=PATTERN matches the test's Class::method (PhpUnitAdapter::fallbackMatching()). */
    public const SELECTED = 'selected by --fallback';

    /** Followed by why: the shared process cannot run the suite at all (PhpUnitAdapter::wholeSuiteFallbackReasons()). */
    public const SHARED_UNUSABLE = 'shared process not usable: ';

    /** The mutation phase's check after the warm-up (check 0) failed on the test: it ran again in the warm process. */
    public const FAILS_AGAIN = 'fails when run again in the same process';

    /** The mutation phase's check after the warm-up skipped the test, which ran in the recording run. */
    public const SKIPPED_AGAIN = 'skipped when run again after the warm-up';

    /** The test, left out of the warm-up, did not pass its own check in the mutation phase. */
    public const FAILS_CHECK = 'fails its check without a mutant';

    /** The process of the check after the warm-up (check 0) ended while the test ran (exit(), a fatal error). */
    public const ENDS_PROCESS_AGAIN = 'ends the process when run again after the warm-up';

    /** The process of a check of a test left out of the warm-up ended while the test, or one it depends on, ran. */
    public const ENDS_PROCESS_CHECK = 'ends the process in its check without a mutant';

    /** PHPUnit starts the process of a PHPT test with -d auto_prepend_file=, so the fallback run's prepend file never runs there. */
    public const PHPT = 'PHPT: runs in a process that cannot see mutants';

    /**
     * The fallback tests of one class suite, as PHPUnit would run them: in a process of their own (the configuration's
     * processIsolation, the class's or the method's attribute; PHPUnit 13 removed #[RunClassInSeparateProcess] and runs
     * such a class in its process), or more than once (#[Repeat], #[Retry] on PHPUnit 13, where a RepeatTestSuite or
     * RetryTestSuite stands in place of the test; instanceof of a class that does not exist is false).
     *
     * @param class-string $class
     * @param array<string, TestCase> $cases the class's test cases by test id, in run order
     * @return array<string, string> test id => reason, in run order
     */
    public static function ofClass(string $class, TestSuite $suite, array $cases, bool $processIsolation): array
    {
        $parser = MetadataRegistry::parser();
        $forClass = $parser->forClass($class);
        if ($processIsolation
            || (method_exists($forClass, 'isRunClassInSeparateProcess') && $forClass->isRunClassInSeparateProcess()->isNotEmpty())
            || $forClass->isRunTestsInSeparateProcesses()->isNotEmpty()) {
            return array_fill_keys(array_keys($cases), self::PROCESS_ISOLATION);
        }

        $iterated = self::iteratedTestsOf($suite);
        $fallback = [];
        foreach ($cases as $id => $case) {
            if ($parser->forMethod($class, $case->name())->isRunInSeparateProcess()->isNotEmpty()) {
                $fallback[$id] = self::PROCESS_ISOLATION;
            } elseif (isset($iterated[spl_object_id($case)])) {
                $fallback[$id] = $iterated[spl_object_id($case)];
            }
        }

        return $fallback;
    }

    /**
     * Adds the tests that depend on a fallback test: in the shared process PHPUnit would skip them for their missing
     * dependency. One pass suffices, as $dependencies is transitive.
     *
     * @param array<string, string> $fallback test id => reason
     * @param list<string> $order every test id, in run order
     * @param array<string, list<string>> $dependencies test id => the ids it depends on, transitively
     * @return array<string, string> test id => reason, in run order
     */
    public static function withDependents(array $fallback, array $order, array $dependencies): array
    {
        $all = [];
        foreach ($order as $id) {
            if (isset($fallback[$id])) {
                $all[$id] = $fallback[$id];
            } elseif (array_intersect_key(array_flip($dependencies[$id] ?? []), $fallback) !== []) {
                $all[$id] = self::DEPENDS;
            }
        }

        return $all;
    }

    /**
     * The regular expression of a --fallback pattern: the pattern between delimiters no pattern can hold (a NUL cannot be
     * one, a control character can), as preg_match() takes it.
     */
    public static function patternRegex(string $pattern): string
    {
        return "\x01$pattern\x01";
    }

    /**
     * Why a --fallback pattern is not a valid regular expression, as a message to print; null when it is one. Needs none
     * of PHPUnit, so bin/strain checks the patterns before any work as the record mode checks them.
     */
    public static function invalidPattern(string $pattern): ?string
    {
        $problem = null;
        set_error_handler(static function (int $type, string $message) use (&$problem): bool {
            $problem = preg_replace('/^preg_match\(\): /', '', $message);

            return true;
        });
        try {
            $valid = preg_match(self::patternRegex($pattern), '') !== false;
        } finally {
            restore_error_handler();
        }

        return $valid ? null : sprintf('The --fallback pattern %s is not a valid regular expression: %s.', $pattern, $problem ?? preg_last_error_msg());
    }

    /**
     * The file of a PHPT test, null for any other test. The class is Runner\PhptTestCase up to PHPUnit 11 and
     * Runner\Phpt\TestCase from 12.
     */
    public static function phptFile(Test $test): ?string
    {
        return $test instanceof PhptTestCase || $test instanceof LegacyPhptTestCase ? $test->getName() : null;
    }

    /**
     * The --filter of a fallback run: a regular expression PHPUnit 10.5 to 13.5 use as it is (it starts with a delimiter
     * and compiles; one that starts with a letter or digit, or does not compile, PHPUnit would rewrite and match
     * case-insensitively), anchored at both ends and matched against the name PHPUnit filters by, which on every
     * supported major is "Class::method" followed, for a data set, by " with data set #N" or ' with data set "name"'
     * (TestCase::nameWithDataSet(), the test ids of PhpUnitAdapter). Every part of a test id is quoted, so a name with
     * regular expression metacharacters matches only itself. A test id of a data set selects that data set only; a test
     * id of a method selects the method with each of its data sets; a class selected whole (null) all its tests, and not
     * those of another class whose name starts with its own.
     *
     * @param array<string, list<string>|null> $tests test class => its selected test ids, null = the whole class
     * @param int $major the PHPUnit major of the project; the filter is the same on every supported one
     */
    public static function filter(array $tests, int $major): string
    {
        $alternatives = [];
        foreach ($tests as $class => $ids) {
            if ($ids === null) {
                $alternatives[] = preg_quote($class . '::', '/') . '.*';
                continue;
            }
            foreach ($ids as $id) {
                // A method name has no space: one after "::" starts the data set.
                $method = (string) substr($id, (int) strpos($id, '::') + 2);
                $alternatives[] = preg_quote($id, '/') . (str_contains($method, ' ') ? '' : '(?: with data set .*)?');
            }
        }

        // An empty selection matches nothing.
        return $alternatives === [] ? '/(?!)/' : '/^(?:' . implode('|', $alternatives) . ')$/sD';
    }

    /**
     * The test cases #[Repeat] and #[Retry] make PHPUnit 13 run more than once (each data set has a suite of its own).
     *
     * @param string|null $why the reason of the suite being walked, null above a RepeatTestSuite or RetryTestSuite
     * @return array<int, string> spl_object_id() of the test case => reason
     */
    private static function iteratedTestsOf(TestSuite $suite, ?string $why = null): array
    {
        $iterated = [];
        foreach ($suite as $test) {
            if ($test instanceof TestSuite) {
                $iterated += self::iteratedTestsOf($test, $why ?? match (true) {
                    $test instanceof \PHPUnit\Framework\RepeatTestSuite => self::REPEAT,
                    $test instanceof \PHPUnit\Framework\RetryTestSuite => self::RETRY,
                    default => null,
                });
            } elseif ($why !== null) {
                $iterated[spl_object_id($test)] = $why;
            }
        }

        return $iterated;
    }
}

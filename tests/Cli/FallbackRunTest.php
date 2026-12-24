<?php

declare(strict_types=1);

namespace Strain\Tests\Cli;

use PHPUnit\Framework\TestCase;

/**
 * Deciding mutants with fallback tests: bin/strain-worker records and mutates phpunit.fallback-mutate.xml, a suite of
 * shared tests (SharedTest, IsolatedMethodTest::testAddZero) and tests with process isolation (IsolatedClassTest, two
 * tests of IsolatedMethodTest) over src-fallback/MixedSubject.php. What the tests do besides their assertions is in
 * tests-fallback/mutate/Hooks.php.
 */
final class FallbackRunTest extends TestCase
{
    private const CONFIG = 'phpunit.fallback-mutate.xml';

    /**
     * The state of every mutant of MixedSubject.php (line, mutator => state), in the shared run and with every test in
     * the fallback run alike.
     */
    private const STATES = [
        'return $a + $b;|Plus' => 'killed',
        'return $n < 0;|LessThan' => 'killed',
        'return $n < 0;|LessThanNegotiation' => 'killed',
        'return $n * 2;|DecrementInteger' => 'escaped',
        'return $n * 2;|IncrementInteger' => 'escaped',
        'while ($n > 0) {|GreaterThan' => 'killed',
        'while ($n > 0) {|GreaterThanNegotiation' => 'killed',
        'while ($n > 0) {|While_' => 'killed',
        '$n--;|Decrement' => 'timeout',
        'return $n - 1;|DecrementInteger' => 'killed',
        'return $n - 1;|IncrementInteger' => 'killed',
        'return $n - 1;|Minus' => 'killed',
        'return $n + 100;|DecrementInteger' => 'out-of-reach',
        'return $n + 100;|IncrementInteger' => 'out-of-reach',
        'return $n + 100;|Plus' => 'out-of-reach',
    ];

    /**
     * (j) The states Infection 0.35.16 gives the same mutants on the same suite, computed once (2026-12-24) on PHPUnit
     * 11.5.58, PHP 8.4 with PCOV, in a throwaway image (FROM strain-dev; pecl install pcov; pcov.enabled=1), on a copy
     * of the fixture project with phpunit.fallback-mutate.xml as phpunit.xml, src-fallback/ holding MixedSubject.php
     * only, and infection.json5 {"source": {"directories": ["src-fallback"]}, "phpUnit": {"configDir": "."},
     * "timeout": 10, "mutators": {"@default": true}, "logs": {"json": …}}:
     *     vendor/bin/infection --threads=2 --no-progress --no-interaction --with-uncovered
     * States as php-strain names them (Infection's "timeouted" is timeout, "uncovered" uncovered). Its PublicVisibility
     * mutants (killed there) are unsupported here and left out. On phpunit.fallback-mutate-warnings-off.xml Infection
     * does not run at all ("No source code was executed by the test framework": PHPUnit does not use the <source> of a
     * configuration that fails schema validation for its coverage), so there is nothing to compare.
     */
    private const INFECTION_STATES = [
        'return $a + $b;|Plus' => 'killed',
        'return $n < 0;|LessThan' => 'killed',
        'return $n < 0;|LessThanNegotiation' => 'killed',
        'return $n * 2;|DecrementInteger' => 'escaped',
        'return $n * 2;|IncrementInteger' => 'escaped',
        'while ($n > 0) {|GreaterThan' => 'killed',
        'while ($n > 0) {|GreaterThanNegotiation' => 'killed',
        'while ($n > 0) {|While_' => 'killed',
        '$n--;|Decrement' => 'timeout',
        'return $n - 1;|DecrementInteger' => 'killed',
        'return $n - 1;|IncrementInteger' => 'killed',
        'return $n - 1;|Minus' => 'killed',
        'return $n + 100;|DecrementInteger' => 'uncovered',
        'return $n + 100;|IncrementInteger' => 'uncovered',
        'return $n + 100;|Plus' => 'uncovered',
    ];

    private string $tmp = '';

    /** @var list<array<string, mixed>> */
    private array $mutants = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/strain-fallback-mutate-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
        mkdir($this->tmp . '/hooks');
        file_put_contents($this->tmp . '/sources.txt', self::project() . '/src-fallback/MixedSubject.php' . "\n");
        file_put_contents($this->tmp . '/settings.json', '{"@default": true}');
        [$code, $out, $err] = self::php([
            self::root() . '/bin/strain-compile', $this->tmp . '/cache', $this->tmp . '/sources.txt', $this->tmp . '/settings.json',
        ]);
        self::assertSame(0, $code, "compile failed:\n$out\n$err");
        $this->mutants = json_decode((string) file_get_contents($this->tmp . '/cache/manifest.json'), true)['mutants'];
    }

    protected function tearDown(): void
    {
        self::removeDir($this->tmp);
    }

    /**
     * (a) A mutant a shared test kills starts no fallback run. (b) One only a fallback test kills is killed after its
     * shared tests passed. (c) One nobody kills escapes after every fallback class ran, each in a run of its own. (e) One
     * only fallback tests reach runs no shared child. A mutant of a data provider stays out-of-reach, although every
     * fallback process runs the provider again.
     */
    public function testAMutantIsDecidedByItsSharedTestsFirstThenByItsFallbackClassesOneByOne(): void
    {
        $this->record();
        $results = $this->mutate(['--jobs=2'], ['FIXTURE_FALLBACK_DIR' => $this->tmp . '/hooks']);

        self::assertSame($this->expected(), $results);

        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        self::assertSame(0, $this->fallbackRuns($plus));
        self::assertNotSame([], $this->hooks("shared.$plus"));
        self::assertSame([], glob($this->tmp . "/hooks/fallback.$plus.*"));

        $lessThan = $this->mutantOn('return $n < 0;', 'LessThan');
        self::assertCount(1, $this->hooks("shared.$lessThan"));
        self::assertCount(1, $this->hooks("fallback.$lessThan.IsolatedMethodTest::testIsNegativeAtZero"));
        self::assertGreaterThanOrEqual(1, $this->fallbackRuns($lessThan));

        foreach (['DecrementInteger', 'IncrementInteger'] as $mutator) {
            $twice = $this->mutantOn('return $n * 2;', $mutator);
            self::assertSame(2, $this->fallbackRuns($twice), $mutator);
            self::assertCount(1, $this->hooks("fallback.$twice.IsolatedClassTest::testTwice"), $mutator);
            self::assertCount(1, $this->hooks("fallback.$twice.IsolatedMethodTest::testTwice"), $mutator);
        }

        foreach (['DecrementInteger', 'IncrementInteger', 'Minus'] as $mutator) {
            $previous = $this->mutantOn('return $n - 1;', $mutator);
            self::assertSame([], $this->hooks("shared.$previous"), $mutator);
            self::assertSame(1, $this->fallbackRuns($previous), $mutator);
        }

        foreach (['DecrementInteger', 'IncrementInteger', 'Plus'] as $mutator) {
            self::assertSame(0, $this->fallbackRuns($this->mutantOn('return $n + 100;', $mutator)), $mutator);
        }
    }

    /** (d) A timeout or an error of the shared tests is final: no fallback run follows. */
    public function testATimeoutOrAnErrorOfTheSharedTestsIsFinal(): void
    {
        $this->record();

        $decrement = $this->mutantOn('$n--;', 'Decrement');
        $results = $this->mutate(['--jobs=2']);
        self::assertSame('timeout', $results[$decrement]);
        self::assertSame(0, $this->fallbackRuns($decrement));

        // SharedTest::testAdd ends its child with a SIGKILL the parent did not send.
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        $results = $this->mutate(['--jobs=2'], ['FIXTURE_FALLBACK_DIR' => $this->tmp . '/hooks', 'FIXTURE_FALLBACK_KILL' => '1']);
        self::assertSame('error', $results[$plus]);
        self::assertSame(0, $this->fallbackRuns($plus));
    }

    /**
     * (f) Children and fallback runs share the job slots: with three jobs at most three of them are alive at a time,
     * watched from outside and as the trace records it at each fork. Every fallback run has a line in the trace.
     */
    public function testChildrenAndFallbackRunsTogetherTakeNoMoreSlotsThanJobs(): void
    {
        if (!is_dir('/proc/self')) {
            self::markTestSkipped('needs /proc to watch the children');
        }
        $this->record();
        $trace = $this->tmp . '/trace.jsonl';

        $process = proc_open(
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', self::root() . '/bin/strain-worker', 'mutate', self::project(), self::CONFIG, $this->tmp . '/cache', '--jobs=3', '--no-progress'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->tmp . '/out', 'w'], 2 => ['file', $this->tmp . '/err', 'w']],
            $pipes,
            null,
            ['STRAIN_TRACE' => $trace] + getenv(),
        );
        self::assertIsResource($process);
        $worker = proc_get_status($process)['pid'];
        $most = 0;
        while (proc_get_status($process)['running']) {
            $most = max($most, count(self::childrenOf($worker)));
            usleep(2_000);
        }
        self::assertSame(0, proc_close($process), (string) file_get_contents($this->tmp . '/err'));
        self::assertLessThanOrEqual(3, $most);
        self::assertGreaterThanOrEqual(2, $most);

        $fallback = array_values(array_filter(self::traceOf($trace), static fn (array $line): bool => $line['kind'] === 'fallback'));
        self::assertCount(count(glob($this->tmp . '/cache/fallback/mutant-*/*', GLOB_ONLYDIR) ?: []), $fallback);
        foreach ($fallback as $line) {
            self::assertLessThanOrEqual(2, $line['alive'], json_encode($line, JSON_THROW_ON_ERROR));
            self::assertMatchesRegularExpression('/^Fixture\\\\TestsFallbackMutate\\\\Isolated(Class|Method)Test$/', $line['class']);
        }
        self::assertSame($this->expected(), $this->results());
    }

    /**
     * (g) A fallback test that starts a background process and then sleeps past its limit times out, and nothing of its
     * session is left alive afterwards: the parent kills the whole process group of the run (PHPUnit, its child for the
     * isolated test, the background process).
     */
    public function testAFallbackRunPastItsLimitTimesOutAndItsWholeSessionIsKilled(): void
    {
        if (!is_dir('/proc/self')) {
            self::markTestSkipped('needs /proc to find the processes of a session');
        }
        $this->record();
        $minus = $this->mutantOn('return $n - 1;', 'Minus');

        $started = hrtime(true);
        // One job: nothing is re-run.
        $results = $this->mutate(['--jobs=1', '--timeout=3'], [
            'FIXTURE_FALLBACK_DIR' => $this->tmp . '/hooks',
            'FIXTURE_FALLBACK_MODE' => 'hang',
            'FIXTURE_FALLBACK_TEST' => 'IsolatedClassTest::testPrevious',
            'FIXTURE_FALLBACK_IDS' => (string) $minus,
        ]);

        self::assertSame('timeout', $results[$minus]);
        self::assertLessThan(100.0, (hrtime(true) - $started) / 1e9, 'the run waited for the test to end');
        $sessions = glob($this->tmp . '/hooks/session.*') ?: [];
        self::assertCount(1, $sessions);
        $session = json_decode((string) file_get_contents($sessions[0]), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThan(0, $session['background']);
        self::assertNotSame($session['pid'], $session['sid'], 'the test runs in a child of the run\'s PHPUnit');
        // SIGKILL ends a process at once; wait a little for the system to finish it rather than for anything to happen.
        $deadline = hrtime(true) + 5_000_000_000;
        while (self::aliveInSession($session['sid']) !== [] && hrtime(true) < $deadline) {
            usleep(10_000);
        }
        self::assertSame([], self::aliveInSession($session['sid']));
        self::assertFalse(self::alive($session['pid']));
        self::assertFalse(self::alive($session['background']));
        // The other mutants of the line were decided as usual.
        self::assertSame('killed', $results[$this->mutantOn('return $n - 1;', 'IncrementInteger')]);
    }

    /**
     * (h) A fallback class that timed out while other children ran is run once more, alone, at the end, when its tests fit
     * in its limit as recorded (here they do); the re-run repeats the fallback stage only, not the shared tests.
     */
    public function testAFallbackClassThatTimedOutIsRunAgainAloneWithoutItsSharedTests(): void
    {
        $this->record();
        $lessThan = $this->mutantOn('return $n < 0;', 'LessThan');
        $trace = $this->tmp . '/trace.jsonl';

        $results = $this->mutate(['--jobs=2', '--timeout=4'], [
            'FIXTURE_FALLBACK_DIR' => $this->tmp . '/hooks',
            'FIXTURE_FALLBACK_MODE' => 'once',
            'FIXTURE_FALLBACK_TEST' => 'IsolatedMethodTest::testIsNegativeAtZero',
            'FIXTURE_FALLBACK_IDS' => (string) $lessThan,
            'STRAIN_TRACE' => $trace,
        ]);

        self::assertSame($this->expected(), $results);
        self::assertCount(1, $this->hooks("shared.$lessThan"));
        self::assertCount(2, $this->hooks("fallback.$lessThan.IsolatedMethodTest::testIsNegativeAtZero"));
        self::assertLessThanOrEqual(1, count($this->hooks("fallback.$lessThan.IsolatedClassTest::testIsNegative")));

        $lines = array_values(array_filter(self::traceOf($trace), static fn (array $line): bool => $line['id'] === $lessThan && ($line['class'] ?? '') === 'Fixture\TestsFallbackMutate\IsolatedMethodTest'));
        self::assertCount(2, $lines);
        [$first, $second] = $lines;
        self::assertSame([1, 'timeout', 'deadline', true], [$first['attempt'], $first['state'], $first['endedBy'], $first['queued']]);
        self::assertLessThan($first['limit'], $first['recorded']);
        self::assertSame([2, 'killed', false, 0], [$second['attempt'], $second['state'], $second['queued'], $second['alive']]);
    }

    /**
     * (h) A mutant whose shared tests timed out while other children ran and passed on their re-run goes on to its
     * fallback classes, alone; their runs are their first, and the trace counts them as first attempts.
     */
    public function testTheFallbackClassesAfterARerunOfTheSharedTestsAreTracedAsFirstAttempts(): void
    {
        $this->record();
        $lessThan = $this->mutantOn('return $n < 0;', 'LessThan');
        $trace = $this->tmp . '/trace.jsonl';

        $results = $this->mutate(['--jobs=2', '--timeout=4'], [
            'FIXTURE_FALLBACK_DIR' => $this->tmp . '/hooks',
            'FIXTURE_FALLBACK_MODE' => 'once',
            'FIXTURE_FALLBACK_TEST' => 'SharedTest::testIsNegative',
            'FIXTURE_FALLBACK_IDS' => (string) $lessThan,
            'STRAIN_TRACE' => $trace,
        ]);

        self::assertSame($this->expected(), $results);
        $lines = array_values(array_filter(self::traceOf($trace), static fn (array $line): bool => $line['id'] === $lessThan));
        $shared = array_values(array_filter($lines, static fn (array $line): bool => $line['kind'] === 'shared'));
        self::assertSame([[1, 'timeout', true], [2, 'escaped', false]], array_map(static fn (array $line): array => [$line['attempt'], $line['state'], $line['queued']], $shared));
        $fallback = array_values(array_filter($lines, static fn (array $line): bool => $line['kind'] === 'fallback'));
        self::assertNotSame([], $fallback);
        self::assertSame(array_fill(0, count($fallback), 1), array_column($fallback, 'attempt'), json_encode($fallback, JSON_THROW_ON_ERROR));
        self::assertSame('killed', end($fallback)['state']);
    }

    /**
     * (i) The same suite mutated once with the shared process and once with every test in the fallback run (record
     * --fallback-all) gives every mutant the same state. Also with a test runner warning about the configuration that
     * does not fail PHPUnit's run (failOnPhpunitWarning="false"): it fails neither the shared process nor a fallback
     * run, which get --fail-on-warning (that option concerns the warnings of tests, not PHPUnit's own).
     */
    public function testEveryTestInTheFallbackRunGivesTheStatesOfTheSharedRun(): void
    {
        foreach ([self::CONFIG, 'phpunit.fallback-mutate-warnings-off.xml'] as $config) {
            $this->record([], $config);
            $shared = $this->mutate(['--jobs=3'], config: $config);
            $this->record(['--fallback-all'], $config);
            self::assertSame([], array_keys(array_filter($this->recording()['tests'], static fn (array $test): bool => !isset($test['fallback']))));
            $all = $this->mutate(['--jobs=3'], config: $config);

            self::assertSame($this->expected(), $shared, $config);
            self::assertSame($shared, $all, $config);
        }
    }

    /**
     * A configuration as PHPUnit 13 generates it (failOnPhpunitDeprecation="true", executionOrder="defects", see
     * phpunit.fallback-mutate-generated.xml) records and mutates with fallback tests as the plain one does: no fallback
     * run gets a command-line option its PHPUnit deprecates, nor one that makes it warn about the order.
     */
    public function testAConfigurationThatFailsOnPhpunitDeprecationsRecordsAndMutatesWithFallbackTests(): void
    {
        $config = 'phpunit.fallback-mutate-generated.xml';
        foreach ([[], ['--fallback-all']] as $options) {
            $this->record($options, $config);
            self::assertSame($this->expected(), $this->mutate(['--jobs=3'], config: $config), implode(' ', $options));
        }
    }

    /**
     * A fallback run gets the environment the worker started with: a variable a shared test sets with putenv(), before
     * the fallback runs of the recording and, in the mutation phase, in the warm-up of the parent that starts them, is not
     * in it (phpunit.fallback-env.xml). Were it there, the isolated test would fail the recording run, and kill the
     * mutants of twice() that escape it.
     */
    public function testAFallbackRunDoesNotSeeWhatASharedTestPutIntoTheEnvironment(): void
    {
        $config = 'phpunit.fallback-env.xml';
        $this->record([], $config);
        self::assertSame('process isolation', $this->recording()['tests']['Fixture\TestsFallbackEnv\IsolatedEnvTest::testTwiceWithoutTheVariableOfTheSharedTest']['fallback'] ?? null);

        $results = $this->mutate(['--jobs=2'], config: $config);
        self::assertSame('killed', $results[$this->mutantOn('return $a + $b;', 'Plus')]);
        foreach (['DecrementInteger', 'IncrementInteger'] as $mutator) {
            self::assertSame('escaped', $results[$this->mutantOn('return $n * 2;', $mutator)], $mutator);
        }
    }

    /** The logs a configuration names (here junit and testdoxText) are written by no fallback run, in record and mutate. */
    public function testAFallbackRunWritesNoLogOfTheConfiguration(): void
    {
        $config = 'phpunit.fallback-mutate-logging.xml';
        $logs = [self::project() . '/fallback-logging.junit.xml', self::project() . '/fallback-logging.testdox.txt'];
        array_map(static fn (string $log): bool => @unlink($log), $logs);
        try {
            $this->record([], $config);
            foreach ($logs as $log) {
                self::assertFileDoesNotExist($log, 'after record');
            }
            self::assertSame($this->expected(), $this->mutate(['--jobs=3'], config: $config));
            foreach ($logs as $log) {
                self::assertFileDoesNotExist($log, 'after mutate');
            }
        } finally {
            array_map(static fn (string $log): bool => @unlink($log), $logs);
        }
    }

    /**
     * (j) Every mutant has the state Infection gives it (see INFECTION_STATES), but those that only a data provider
     * reaches: Infection collects coverage only while a test runs, so it reports them as not covered; php-strain records
     * that the provider reached them and reports them out-of-reach, in the shared and the fallback run alike.
     * testEveryTestInTheFallbackRunGivesTheStatesOfTheSharedRun checks STATES on every major.
     */
    public function testTheStatesAreThoseInfectionGivesButOutOfReach(): void
    {
        self::assertSame(array_keys(self::INFECTION_STATES), array_keys(self::STATES));
        foreach (self::STATES as $mutant => $state) {
            self::assertSame(self::INFECTION_STATES[$mutant], $state === 'out-of-reach' ? 'uncovered' : $state, $mutant);
        }
    }

    /**
     * (j) phpunit.fallback-record.xml (process isolation of a class and of methods, data sets, a fallback test that
     * depends on a shared one and a test that depends on a fallback one) over src-fallback/Subject.php: every mutant has
     * the state Infection 0.35.16 gives it, with the shared process and with every test in the fallback run. Infection's
     * states were computed as for INFECTION_STATES, with phpunit.fallback-record.xml and Subject.php; its PublicVisibility
     * mutants (killed on lines 10, 15 and 24, not covered on 30, 36 and 42) are unsupported here.
     */
    public function testTheStatesOfAnotherSuiteWithFallbackTestsAreThoseInfectionGives(): void
    {
        $infection = [
            'return $a + $b;|Plus' => 'killed',
            'if ($a > $b) {|GreaterThan' => 'escaped',
            'if ($a > $b) {|GreaterThanNegotiation' => 'killed',
            'return $a;|ReturnRemoval' => 'killed',
            'return $n * 2;|DecrementInteger' => 'killed',
            'return $n * 2;|IncrementInteger' => 'killed',
            'return $n * 3;|DecrementInteger' => 'uncovered',
            'return $n * 3;|IncrementInteger' => 'uncovered',
            'return $n - 1;|DecrementInteger' => 'uncovered',
            'return $n - 1;|IncrementInteger' => 'uncovered',
            'return $n - 1;|Minus' => 'uncovered',
            'return $n + 10;|DecrementInteger' => 'uncovered',
            'return $n + 10;|IncrementInteger' => 'uncovered',
            'return $n + 10;|Plus' => 'uncovered',
        ];
        $source = self::project() . '/src-fallback/Subject.php';
        $this->compile($source);
        $expected = [];
        foreach ($infection as $key => $state) {
            [$needle, $mutator] = explode('|', $key);
            $expected[$this->mutantOn($needle, $mutator, $source)] = $state;
        }
        ksort($expected);

        foreach ([[], ['--fallback-all']] as $options) {
            $this->record($options, 'phpunit.fallback-record.xml');
            $results = array_filter($this->mutate(['--jobs=3'], config: 'phpunit.fallback-record.xml'), static fn (string $state): bool => $state !== 'unsupported');
            self::assertSame($expected, $results, implode(' ', $options));
        }
    }

    /**
     * PHPUnit's own process of a fallback run ended by a signal, with the mutant active, ends that mutant as a shared
     * child that ends so: killed by a signal it gets (a crash; SIGTERM here, SIGSEGV alike), error by a SIGKILL the
     * mutation run did not send (the out-of-memory killer's). The run goes on; the other mutants are decided as usual.
     */
    public function testAFallbackRunEndedByASignalEndsItsMutantAsASharedChildWould(): void
    {
        $this->record();
        $twice = $this->mutantOn('return $n * 2;', 'DecrementInteger');

        foreach ([SIGTERM => 'killed', SIGKILL => 'error'] as $signal => $state) {
            $results = $this->mutate(['--jobs=2'], [
                'FIXTURE_FALLBACK_DIR' => $this->tmp . '/hooks',
                'FIXTURE_FALLBACK_MODE' => 'signal',
                'FIXTURE_FALLBACK_SIGNAL' => (string) $signal,
                'FIXTURE_FALLBACK_TEST' => 'IsolatedClassTest::testTwice',
                'FIXTURE_FALLBACK_IDS' => (string) $twice,
            ]);

            self::assertSame(array_replace($this->expected(), [$twice => $state]), $results, "signal $signal");
            self::assertCount(1, $this->hooks("fallback.$twice.IsolatedClassTest::testTwice"), "signal $signal");
            array_map(unlink(...), glob($this->tmp . '/hooks/*') ?: []);
        }
    }

    /**
     * A probe that only the bootstrap, a data provider or a class-level hook run in the shared process hits counts for no
     * test, also when a test runs in a fallback run: its process runs them again, but what they reach is left out of
     * what the run's tests reached, probes as points. So a mutant on such a line that no test reaches is uncovered, as in
     * the same suite without process isolation, not escaped. phpunit.fallback-probe.xml against
     * phpunit.fallback-probe-twin.xml. A mutant that only the data provider of a class whose tests all run in fallback
     * runs reaches stays out-of-reach too: the shared process builds the whole suite, so it runs that provider as well.
     *
     * The setUpBeforeClass() of such a class (AllIsolatedTest; with --fallback-all, ProbeTest's too) runs in its
     * fallback runs only, so what it reaches counts for its tests there (see the README's known limitations): the
     * mutants on its line, out-of-reach or uncovered in the twin, are run and escape.
     */
    public function testAProbeOnlyCodeOutsideOfTestsHitsCountsForNoFallbackTest(): void
    {
        $source = self::project() . '/src-fallback/ProbeSubject.php';
        $this->compile($source);
        $this->record([], 'phpunit.fallback-probe-twin.xml');
        $twin = $this->mutate(['--jobs=2'], config: 'phpunit.fallback-probe-twin.xml');
        foreach (['return $first || $n > 1;', 'return $first && $n > 2;', 'return $first || $n > 3;', 'return $first || $n > 4;'] as $needle) {
            foreach (['GreaterThan', 'GreaterThanNegotiation'] as $mutator) {
                self::assertSame('uncovered', $twin[$this->mutantOn($needle, $mutator, $source)], "$needle $mutator");
            }
            self::assertSame('out-of-reach', $twin[$this->mutantOn($needle, str_contains($needle, '&&') ? 'LogicalAnd' : 'LogicalOr', $source)], $needle);
        }
        self::assertSame('killed', $twin[$this->mutantOn('return $a + $b;', 'Plus', $source)]);
        foreach (['DecrementInteger', 'IncrementInteger', 'Plus'] as $mutator) {
            self::assertSame('out-of-reach', $twin[$this->mutantOn('return $n + 7;', $mutator, $source)], $mutator);
        }
        $escapedOn = fn (array $results, string ...$needles): array => array_replace(
            $results,
            array_fill_keys(array_merge(...array_map(fn (string $needle): array => $this->mutantsOn($needle, $source), $needles)), 'escaped'),
        );

        foreach ([[], ['--fallback-all']] as $options) {
            $this->record($options, 'phpunit.fallback-probe.xml');
            $isolated = $this->recording()['tests']['Fixture\TestsFallbackProbe\ProbeTest::testIsolated with data set #0'];
            self::assertSame('process isolation', $isolated['fallback'] ?? null);
            $hooksOfFallbackClasses = $options === [] ? ['return $first || $n > 4;'] : ['return $first || $n > 3;', 'return $first || $n > 4;'];
            self::assertSame(
                $escapedOn($twin, ...$hooksOfFallbackClasses),
                $this->mutate(['--jobs=2'], config: 'phpunit.fallback-probe.xml'),
                implode(' ', $options),
            );
        }
    }

    /**
     * A suite the shared process cannot run at all (here: PHPUnit extensions that require code coverage collection,
     * which it does not provide) runs every test in the fallback run, with the reason: the recording run records none
     * in the shared process, the report names each test, and the mutation phase builds no suite of its own (it would
     * refuse it) and runs no warm-up. Every mutant gets the state the shared run of the same suite without those
     * extensions gives (phpunit.extension-gate.xml).
     */
    public function testASuiteTheSharedProcessCannotRunRunsWhollyInTheFallbackRun(): void
    {
        $source = self::project() . '/src/Calc.php';
        $this->compile($source);
        $this->record([], 'phpunit.extension-gate.xml');
        $twin = $this->mutate(['--jobs=3'], config: 'phpunit.extension-gate.xml');
        self::assertSame('killed', $twin[$this->mutantOn('return $a + $b;', 'Plus', $source)]);
        self::assertSame('escaped', $twin[$this->mutantOn('if ($a > $b) {', 'GreaterThan', $source)]);

        $config = 'phpunit.extension-coverage.xml';
        [$code, $out, $err] = $this->worker(['record', '--jobs=3'], config: $config);

        self::assertSame(0, $code, "record failed:\n$out\n$err");
        $reason = 'shared process not usable: the PHPUnit extension Fixture\Extension\RequiresCoverage, which requires'
            . ' code coverage collection; the PHPUnit extension Fixture\Extension\AlsoRequiresCoverage, which requires code'
            . ' coverage collection';
        $tests = array_map(static fn (string $method): string => "Fixture\\TestsExtension\\GateTest::$method", ['testTheRunHasStarted', 'testAdd', 'testMax']);
        self::assertSame(array_fill_keys($tests, $reason), array_map(static fn (array $test): ?string => $test['fallback'] ?? null, $this->recording()['tests']));
        self::assertSame('', $out);
        self::assertSame(implode('', array_map(static fn (string $test): string => "Moved to the fallback run: $test ($reason)\n", $tests)), $err);
        self::assertSame($twin, $this->mutate(['--jobs=3'], config: $config));
    }

    /**
     * Tests whose Class::method a --fallback pattern of the recording run matches (here a test and the data sets of
     * another) run in the fallback run with the reason `selected by --fallback`, named in the report, and the mutants get
     * the states of the shared run.
     */
    public function testTestsAFallbackPatternSelectsRunInTheFallbackRun(): void
    {
        [$code, $out, $err] = $this->worker(['record', '--jobs=3', '--fallback=SharedTest::testAdd$', '--fallback=::testSeeded$']);

        self::assertSame(0, $code, "record failed:\n$out\n$err");
        $selected = ['Fixture\TestsFallbackMutate\SharedTest::testAdd', 'Fixture\TestsFallbackMutate\SharedTest::testSeeded with data set #0'];
        $reasons = array_map(static fn (array $test): ?string => $test['fallback'] ?? null, $this->recording()['tests']);
        foreach ($selected as $test) {
            self::assertSame('selected by --fallback', $reasons[$test], $test);
            self::assertStringContainsString("Moved to the fallback run: $test (selected by --fallback)\n", $err);
        }
        self::assertSame(2, substr_count($err, 'Moved to the fallback run: '), $err);
        self::assertNull($reasons['Fixture\TestsFallbackMutate\SharedTest::testIsNegative']);
        self::assertSame($this->expected(), $this->mutate(['--jobs=3']));
    }

    /** A --fallback pattern that is not a valid regular expression ends the recording run with exit 3 and says why. */
    public function testAnInvalidFallbackPatternExitsWithCode3(): void
    {
        [$code, $out, $err] = $this->worker(['record', '--fallback=SharedTest::(']);

        self::assertSame(3, $code, "$out\n$err");
        self::assertSame('', $out);
        self::assertStringStartsWith('The --fallback pattern SharedTest::( is not a valid regular expression', $err);
        self::assertFileDoesNotExist($this->tmp . '/cache/recording.json');
    }

    /** A tool error of a fallback run ends the mutation run with exit 2 and says why; nothing is written. */
    public function testAToolErrorOfAFallbackRunEndsTheRun(): void
    {
        $this->record();
        // The test the recording names is gone from the suite PHPUnit builds: no run can say what the mutant does.
        $recording = $this->recording();
        $test = 'Fixture\TestsFallbackMutate\IsolatedClassTest::testPrevious';
        $recording['tests']["$test (renamed)"] = $recording['tests'][$test];
        unset($recording['tests'][$test]);
        file_put_contents($this->tmp . '/cache/recording.json', json_encode($recording, JSON_THROW_ON_ERROR));

        [$code, $out, $err] = $this->worker(['mutate', '--jobs=2', '--no-progress']);

        self::assertSame(2, $code, "$out\n$err");
        self::assertStringContainsString('Mutation run failed', $err);
        self::assertStringContainsString('selected tests did not run', $err);
        self::assertFileDoesNotExist($this->tmp . '/cache/results.json');
    }

    /** Compiles $source alone into the cache, in place of MixedSubject.php. */
    private function compile(string $source): void
    {
        file_put_contents($this->tmp . '/sources.txt', $source . "\n");
        self::removeDir($this->tmp . '/cache');
        [$code, $out, $err] = self::php([
            self::root() . '/bin/strain-compile', $this->tmp . '/cache', $this->tmp . '/sources.txt', $this->tmp . '/settings.json',
        ]);
        self::assertSame(0, $code, "compile failed:\n$out\n$err");
        $this->mutants = json_decode((string) file_get_contents($this->tmp . '/cache/manifest.json'), true)['mutants'];
    }

    /** @return array<int, string> mutant id => state, the unsupported ones included */
    private function expected(): array
    {
        $expected = [];
        foreach (self::STATES as $key => $state) {
            [$needle, $mutator] = explode('|', $key);
            $expected[$this->mutantOn($needle, $mutator)] = $state;
        }
        foreach ($this->mutants as $mutant) {
            if ($mutant['state'] === 'unsupported') {
                $expected[$mutant['id']] = 'unsupported';
            }
        }
        ksort($expected);

        return $expected;
    }

    /** @param list<string> $options */
    private function record(array $options = [], string $config = self::CONFIG): void
    {
        [$code, $out, $err] = $this->worker(['record', '--jobs=3', ...$options], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        self::assertSame('', $out . $err);
    }

    /**
     * @param list<string> $options
     * @param array<string, string> $env
     * @return array<int, string> results.json
     */
    private function mutate(array $options = [], array $env = [], string $config = self::CONFIG): array
    {
        @unlink($this->tmp . '/cache/results.json');
        [$code, $out, $err] = $this->worker(['mutate', '--no-progress', ...$options], $env, $config);
        self::assertSame(0, $code, "mutate failed:\n$out\n$err");
        self::assertSame('', $out . $err);

        return $this->results();
    }

    /** @return array<int, string> */
    private function results(): array
    {
        $results = json_decode((string) file_get_contents($this->tmp . '/cache/results.json'), true, flags: JSON_THROW_ON_ERROR);
        ksort($results);

        return $results;
    }

    /** @return array<string, mixed> */
    private function recording(): array
    {
        return json_decode((string) file_get_contents($this->tmp . '/cache/recording.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $args the mode and its options
     * @param array<string, string> $env added to this process's environment
     * @return array{int, string, string}
     */
    private function worker(array $args, array $env = [], string $config = self::CONFIG): array
    {
        [$mode, $options] = [$args[0], array_slice($args, 1)];

        return self::php(
            [self::root() . '/bin/strain-worker', $mode, self::project(), $config, $this->tmp . '/cache', ...$options],
            ['-d', 'opcache.enable_cli=0'],
            $env === [] ? null : $env + getenv(),
        );
    }

    /** How many fallback runs the last mutation run started for the mutant. */
    private function fallbackRuns(int $id): int
    {
        return count(glob($this->tmp . "/cache/fallback/mutant-$id/*", GLOB_ONLYDIR) ?: []);
    }

    /** @return list<string> the lines of a file of Hooks, none when it is missing */
    private function hooks(string $name): array
    {
        return @file($this->tmp . '/hooks/' . $name, FILE_IGNORE_NEW_LINES) ?: [];
    }

    /** @return list<int> the supported mutants on the (last) line of $source that contains $needle */
    private function mutantsOn(string $needle, string $source): array
    {
        $line = null;
        foreach (file($source) ?: [] as $i => $text) {
            if (str_contains($text, $needle)) {
                $line = $i + 1;
            }
        }
        $ids = [];
        foreach ($this->mutants as $mutant) {
            if ($mutant['line'] === $line && $mutant['state'] !== 'unsupported') {
                $ids[] = $mutant['id'];
            }
        }
        self::assertNotSame([], $ids, "no mutant on the line containing $needle");

        return $ids;
    }

    private function mutantOn(string $needle, string $mutator, ?string $source = null): int
    {
        $line = null;
        foreach (file($source ?? self::project() . '/src-fallback/MixedSubject.php') ?: [] as $i => $text) {
            if (str_contains($text, $needle)) {
                $line = $i + 1;
            }
        }
        foreach ($this->mutants as $mutant) {
            if ($mutant['line'] === $line && $mutant['mutator'] === $mutator) {
                return $mutant['id'];
            }
        }
        self::fail("no $mutator mutant on the line containing $needle");
    }

    /** @return list<array<string, mixed>> the lines of a STRAIN_TRACE file */
    private static function traceOf(string $file): array
    {
        self::assertFileExists($file);

        return array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($file, FILE_IGNORE_NEW_LINES) ?: [],
        );
    }

    /** @return list<int> pids whose parent is $pid */
    private static function childrenOf(int $pid): array
    {
        $children = [];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $file) {
            $stat = @file_get_contents($file);
            // The command name in parentheses may contain spaces, so parse after its closing one.
            if ($stat !== false && preg_match('/\) \S (\d+)/', $stat, $m) === 1 && (int) $m[1] === $pid) {
                $children[] = (int) basename(dirname($file));
            }
        }

        return $children;
    }

    /** @return list<int> pids of the processes of session $sid that are not zombies */
    private static function aliveInSession(int $sid): array
    {
        $pids = [];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $file) {
            $stat = @file_get_contents($file);
            // After the command name: state, ppid, pgrp, session.
            if ($stat !== false && preg_match('/\) (\S) \d+ \d+ (\d+)/', $stat, $m) === 1 && (int) $m[2] === $sid && $m[1] !== 'Z') {
                $pids[] = (int) basename(dirname($file));
            }
        }

        return $pids;
    }

    /** Whether a process runs (a zombie, ended but not yet reaped by its new parent, does not). */
    private static function alive(int $pid): bool
    {
        $stat = @file_get_contents("/proc/$pid/stat");

        return $stat !== false && preg_match('/\) (\S)/', $stat, $m) === 1 && $m[1] !== 'Z';
    }

    private static function project(): string
    {
        return self::root() . '/tests/fixtures/project';
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param list<string> $args script and its arguments
     * @param list<string> $phpArgs
     * @param array<string, string>|null $env null = inherit
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private static function php(array $args, array $phpArgs = [], ?array $env = null): array
    {
        $process = proc_open([PHP_BINARY, ...$phpArgs, ...$args], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), (string) $out, (string) $err];
    }

    private static function removeDir(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }
}

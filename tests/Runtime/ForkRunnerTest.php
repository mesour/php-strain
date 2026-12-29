<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use Strain\Runtime\MutationPlan;
use Strain\Runtime\WarmUpPlan;
use Strain\Tests\Support\FixturePhpunit;

/**
 * Compiles the fixture project into a temporary cache, records it and runs
 * `bin/strain-worker mutate` over it, so forking and verdicts are exercised in real processes.
 */
final class ForkRunnerTest extends TestCase
{
    private const CONFIG = 'phpunit.mutate.xml';

    /** A threshold every recorded test is over, so the warm-up leaves out all of them (0 is not a valid value). */
    private const LEAVE_ALL_OUT = '--warm-max-test=0.000001';

    /**
     * PHP's own output of errors as php.ini-production configures it (as setup-php does on CI: PHP logs to stderr) and
     * with no php.ini (as in the php Docker images: PHP displays them on stdout), set explicitly whatever this suite runs on.
     */
    private const PHP_OUTPUT_INI = [
        'php.ini-production' => ['display_errors' => '0', 'log_errors' => '1', 'error_log' => ''],
        'no php.ini' => ['display_errors' => '1', 'log_errors' => '0', 'error_log' => ''],
    ];

    private string $cache = '';

    /** @var list<array<string, mixed>> */
    private array $mutants = [];

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/strain-fork-' . bin2hex(random_bytes(4));
        mkdir($this->cache);
        $root = self::root();
        file_put_contents($this->cache . '/sources.txt', $root . '/tests/fixtures/project/src/Calc.php' . "\n");
        file_put_contents($this->cache . '/settings.json', '{"@default": true}');

        [$code, $out, $err] = self::php([
            $root . '/bin/strain-compile', $this->cache . '/cache', $this->cache . '/sources.txt', $this->cache . '/settings.json',
        ]);
        self::assertSame(0, $code, "compile failed:\n$out\n$err");
        $this->mutants = json_decode((string) file_get_contents($this->cache . '/cache/manifest.json'), true)['mutants'];

        [$code, $out, $err] = $this->worker(['record']);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->cache);
    }

    public function testKnownMutantsAreKilledAndEscaped(): void
    {
        $results = $this->mutate();

        self::assertSame('killed', $results[$this->mutantOn('return $a + $b;', 'Plus')]);
        self::assertSame('escaped', $results[$this->mutantOn('if ($a > $b) {', 'GreaterThan')]);
    }

    public function testInfiniteLoopMutantTimesOut(): void
    {
        $started = hrtime(true);
        $results = $this->mutate(['--timeout=1']);
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertSame('timeout', $results[$this->mutantOn('$n -= 1;', 'MinusEqual')]);
        self::assertSame('timeout', $results[$this->mutantOn('$n -= 1;', 'Assignment')]);
        self::assertSame('killed', $results[$this->mutantOn('$steps++;', 'Increment')]);
        self::assertLessThan(10.0, $seconds);
    }

    public function testHardDeadlineKillsAChildThatIgnoresTheAlarm(): void
    {
        $started = hrtime(true);
        $results = $this->mutate(['--timeout=1'], ['FIXTURE_IGNORE_ALARM' => '1']);
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertSame('timeout', $results[$this->mutantOn('$n -= 1;', 'MinusEqual')]);
        // The alarm is ignored, so only the parent's SIGKILL after timeout + 2 s ends the child. Each looping mutant
        // then runs once more alone, again until the SIGKILL: about 3 s each, one after another.
        self::assertGreaterThan(2.5, $seconds);
        self::assertLessThan(25.0, $seconds);
    }

    public function testExitInMutatedCodeIsKilledAndOutputStaysClean(): void
    {
        [$code, $out, $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--timeout=1']);

        self::assertSame(0, $code, $err);
        self::assertSame('', $out);
        self::assertSame('', $err);
        $results = $this->results();
        self::assertSame('killed', $results[$this->mutantOn('if ($stop) {', 'IfNegation')]);
        // Mutants of `exit(0)` itself are never reached by a test.
        self::assertSame('uncovered', $results[$this->mutantOn('exit(0);', 'IncrementInteger')]);
    }

    public function testWarmAndColdGiveIdenticalResults(): void
    {
        $warm = $this->mutate();
        $cold = $this->mutate(['--no-warm']);

        self::assertSame($warm, $cold);
    }

    /**
     * With a PHPUnit extension (phpunit.extension-gate.xml, whose tests pass only after the extension saw
     * TestRunner\Started) the suite records with every test passing and mutates, warm and cold, to the true states.
     * The run's start events reach the extension once, in the process that builds the suite (the record run, the
     * mutation parent before its warm-up or, cold, before its children are forked), and the end events once, at the
     * end of that process: never in a child. Each child runs its tests with the extension it inherited.
     */
    public function testExtensionsRunInTheProcessThatBuildsTheSuiteAndEndTheRunOnce(): void
    {
        $config = 'phpunit.extension-gate.xml';
        $log = $this->cache . '/extension.log';
        $env = ['STRAIN_EXTENSION_LOG' => $log];

        [$code, $out, $err] = $this->worker(['record'], $env, $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        self::assertSame('', $out . $err);
        $g = 'Fixture\TestsExtension\GateTest';
        self::assertSame(["$g::testTheRunHasStarted", "$g::testAdd", "$g::testMax"], array_keys($this->recording()['tests']));
        $record = self::extensionLog($log);
        $pid = $record[0][1];
        self::assertSame(
            ['bootstrap mark=gate', 'TestRunner\Started', 'TestSuite\Sorted', 'TestRunner\ExecutionStarted', 'TestSuite\Started',
                'Test\PreparationStarted', 'Test\PreparationStarted', 'Test\PreparationStarted',
                'TestRunner\ExecutionFinished', 'TestRunner\Finished'],
            array_column($record, 0),
        );
        self::assertSame([$pid], array_values(array_unique(array_column($record, 1))));

        foreach (['warm' => [], 'cold' => ['--no-warm']] as $mode => $options) {
            unlink($log);
            $results = $this->mutate(['--jobs=2', '--timeout=5', ...$options], $env, $config);

            self::assertSame('killed', $results[$this->mutantOn('return $a + $b;', 'Plus')], $mode);
            self::assertSame('escaped', $results[$this->mutantOn('if ($a > $b) {', 'GreaterThan')], $mode);
            $lines = self::extensionLog($log);
            [$first, $parent] = $lines[0];
            self::assertSame('bootstrap mark=gate', $first, $mode);
            $inParent = array_values(array_filter($lines, static fn (array $line): bool => $line[1] === $parent));
            $inChildren = array_values(array_filter($lines, static fn (array $line): bool => $line[1] !== $parent));
            $runEvents = static fn (array $lines): array => array_values(array_filter(
                array_column($lines, 0),
                static fn (string $event): bool => str_starts_with($event, 'TestRunner\\') || $event === 'TestSuite\Sorted' || str_starts_with($event, 'bootstrap'),
            ));
            self::assertSame(
                ['bootstrap mark=gate', 'TestRunner\Started', 'TestSuite\Sorted', 'TestRunner\ExecutionStarted', 'TestRunner\ExecutionFinished', 'TestRunner\Finished'],
                $runEvents($inParent),
                $mode,
            );
            self::assertSame('TestRunner\Finished', $lines[count($lines) - 1][0], $mode);
            // The warm-up runs the tests in the parent; cold, only the children run them.
            self::assertSame($mode === 'warm', in_array('Test\PreparationStarted', array_column($inParent, 0), true), $mode);
            self::assertContains('Test\PreparationStarted', array_column($inChildren, 0), $mode);
            self::assertSame([], $runEvents($inChildren), $mode);
        }
    }

    /**
     * executionOrder="random" with no seed given: PHPUnit takes the clock's second as the seed in every process, so
     * two recordings started in different seconds order the tests differently. The mutation run, warm and cold, runs
     * them in the order of the recording, as every run of the class (the warm-up, each check and mutant) shows; on
     * PHPUnit 13, which seeds the random number generator per test from the same seed, each test also draws the same
     * numbers. A recording of a configuration that is not random holds no seed.
     */
    public function testRandomOrderOfTheRecordingIsTheOrderOfTheMutationRun(): void
    {
        self::assertArrayNotHasKey('randomSeed', $this->recording());
        $config = 'phpunit.order-random-log.xml';
        $log = $this->cache . '/order.log';
        $env = ['STRAIN_ORDER_LOG' => $log];
        $record = function () use ($config, $log, $env): array {
            @unlink($log);
            [$code, $out, $err] = $this->worker(['record'], $env, $config);
            self::assertSame(0, $code, "record failed:\n$out\n$err");
            $runs = self::runsLogged($log);
            self::assertCount(1, $runs);
            self::assertCount(8, $runs[0]);

            return $runs[0];
        };

        $earlier = $record();
        self::waitForTheNextSecond();
        $recorded = $record();
        self::assertNotSame(array_keys($earlier), array_keys($recorded), 'two recordings in different seconds ran the tests in the same order');

        foreach ([[], ['--no-warm']] as $options) {
            self::waitForTheNextSecond();
            @unlink($log);
            // One job: the runs log one after another.
            $results = $this->mutate(['--jobs=1', '--timeout=10', ...$options], $env, $config);
            self::assertContains('escaped', $results);
            $runs = self::runsLogged($log);
            // Warm: the warm-up, the shared check and the mutant of Calc::add() the tests run; cold: the mutant.
            self::assertGreaterThanOrEqual($options === [] ? 3 : 1, count($runs));
            foreach ($runs as $i => $run) {
                $label = sprintf('mutate %s, run %d of %d', $options === [] ? 'warm' : '--no-warm', $i + 1, count($runs));
                self::assertSame(array_keys($recorded), array_keys($run), $label);
                if (FixturePhpunit::major() >= 13) {
                    self::assertSame($recorded, $run, "$label: the random numbers");
                }
            }
        }
    }

    /** A recording written before the seed was kept (no randomSeed) runs as before, with an order of its own. */
    public function testRecordingWithoutASeedStillRuns(): void
    {
        $config = 'phpunit.order-random-log.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        $recording = $this->recording();
        self::assertIsInt($recording['randomSeed'] ?? null);
        unset($recording['randomSeed']);
        file_put_contents($this->cache . '/cache/recording.json', json_encode($recording, JSON_THROW_ON_ERROR));

        self::assertContains('escaped', $this->mutate(['--timeout=10'], config: $config));
    }

    public function testJobsLimitIsRespectedAndResultsAreComplete(): void
    {
        $results = $this->mutate(['--jobs=4']);

        $plan = MutationPlan::build($this->mutants, $this->recording(), false, 10.0);
        self::assertNotSame([], $plan['toRun']);
        foreach ($plan['toRun'] as $mutant) {
            self::assertContains($results[$mutant['id']] ?? null, ['killed', 'escaped', 'timeout'], (string) $mutant['id']);
        }
        // Every mutant of the manifest has a state, the decided ones as the plan decided them.
        self::assertSame(array_column($this->mutants, 'id'), array_keys($results));
        foreach ($plan['decided'] as $id => $state) {
            self::assertSame($state, $results[$id]);
        }
    }

    public function testNoMoreChildrenThanJobsAreAliveAndNoneOutliveTheWorker(): void
    {
        if (!is_dir('/proc/self')) {
            self::markTestSkipped('needs /proc to watch the children');
        }

        // Three mutants loop until their 1 s alarm, so two jobs are both busy for a while.
        $process = proc_open(
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', self::root() . '/bin/strain-worker', 'mutate',
                self::root() . '/tests/fixtures/project', self::CONFIG, $this->cache . '/cache', '--jobs=2', '--timeout=1', '--no-progress'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $worker = proc_get_status($process)['pid'];

        $most = 0;
        while (proc_get_status($process)['running']) {
            $most = max($most, count(self::childrenOf($worker)));
            usleep(5000);
        }
        self::assertSame(0, proc_close($process));

        self::assertSame(2, $most);
        self::assertSame([], self::processesMentioning($this->cache));
        self::assertCount(count($this->mutants), $this->results());
    }

    /**
     * PHP's shutdown in a forked copy of the warm process (destructors, freeing its heap) cost more
     * than the tests themselves, so a child ends right after sending its verdict.
     */
    public function testChildrenEndWithoutPhpShutdownAndKeepTheirVerdicts(): void
    {
        $markers = $this->cache . '/markers';
        mkdir($markers);

        // Without the warm-up only the children run the test that registers the shutdown function.
        $results = $this->mutate(['--no-warm', '--timeout=1'], ['FIXTURE_SHUTDOWN_MARKERS' => $markers]);

        self::assertSame('killed', $results[$this->mutantOn('$steps++;', 'Increment')]);
        self::assertSame('escaped', $results[$this->mutantOn('if ($a > $b) {', 'GreaterThan')]);
        self::assertSame('timeout', $results[$this->mutantOn('$n -= 1;', 'MinusEqual')]);
        self::assertSame([], array_values(array_diff((array) scandir($markers), ['.', '..'])));
    }

    public function testWarningTriggeringTestKillsTheMutant(): void
    {
        $results = $this->mutate();

        self::assertSame('killed', $results[$this->mutantOn('return $items[0];', 'IncrementInteger')]);
    }

    /**
     * A file open that fails in the bootstrap, before PHPUnit installs its error handler, must not keep
     * PHPUnit from installing it: the warning of the moved index still kills the mutant, warm and cold.
     */
    public function testFailedOpenInTheBootstrapKeepsWarningsKilling(): void
    {
        $config = 'phpunit.bootstrap-open.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        foreach ([[], ['--no-warm']] as $options) {
            $results = $this->mutate($options, config: $config);
            self::assertSame('killed', $results[$this->mutantOn('return $items[0];', 'IncrementInteger')], implode(' ', $options));
        }
    }

    /** Issues PHPUnit's issue filter drops do not fail the recording run, as they do not fail PHPUnit's run. */
    public function testIssuesPhpunitIgnoresDoNotFailTheRecording(): void
    {
        [$code, $out, $err] = $this->worker(['record'], config: 'phpunit.issue-filter.xml');

        self::assertSame(0, $code, "record failed:\n$out\n$err");
    }

    /** Issues in the baseline file do not fail the recording run, as they do not fail PHPUnit's run. */
    public function testIssuesInTheBaselineDoNotFailTheRecording(): void
    {
        [$code, $out, $err] = $this->worker(['record'], config: 'phpunit.baseline.xml');

        self::assertSame(0, $code, "record failed:\n$out\n$err");
    }

    /** A deprecation PHPUnit ignores only because of a <deprecationTrigger> does not fail the recording run. */
    public function testDeprecationTriggersAreHonouredInTheRecording(): void
    {
        // Deprecation triggers are new in PHPUnit 11; PHPUnit 10.5 rejects the configuration (a runner warning, exit 1).
        FixturePhpunit::requireMajor($this, 11, 12, 13);
        [$code, $out, $err] = $this->worker(['record'], config: 'phpunit.deprecation-trigger.xml');

        self::assertSame(0, $code, "record failed:\n$out\n$err");
    }

    /**
     * A baseline, deprecation trigger, configuration or test class PHPUnit warns about fails its run, so the recording
     * fails too and says why. PHPUnit 10 knows no deprecation triggers: its schema rejects the element, which it warns about.
     */
    public function testPhpunitWarningsAboutTheConfigurationFailTheRecording(): void
    {
        unlink($this->cache . '/cache/recording.json');
        foreach ([
            'phpunit.baseline-missing.xml' => 'Cannot read baseline',
            'phpunit.deprecation-trigger-undeclared.xml' => FixturePhpunit::major() >= 11
                ? 'cannot be configured as a deprecation trigger'
                : "Element 'deprecationTrigger': This element is not expected.",
            'phpunit.runner-warning-unknown-attribute.xml' => 'the XML configuration file did not pass validation',
            'phpunit.runner-warning-no-tests.xml' => 'No tests found in class "Fixture\\TestsRunnerWarningNoTests\\NoTestsTest".',
        ] as $config => $warning) {
            [$code, , $err] = $this->worker(['record'], config: $config);

            self::assertSame(2, $code, $config);
            self::assertStringContainsString('Baseline tests failed', $err, $config);
            self::assertStringContainsString($warning, $err, $config);
            self::assertFileDoesNotExist($this->cache . '/cache/recording.json', $config);
        }
    }

    /** With failOnPhpunitWarning="false" PHPUnit's run passes despite its warnings about the configuration, and so does the recording. */
    public function testPhpunitWarningsAboutTheConfigurationDoNotFailTheRecordingWhenTurnedOff(): void
    {
        foreach (['phpunit.phpunit-warnings-off.xml', 'phpunit.runner-warnings-off.xml'] as $config) {
            [$code, $out, $err] = $this->worker(['record'], config: $config);

            self::assertSame(0, $code, "$config: record failed:\n$out\n$err");
        }
    }

    /**
     * A deprecation the covering test ignores (#[IgnoreDeprecations]) or that is in the baseline never decides
     * a mutant: the assertion does, as in PHPUnit's run. The deprecation comes from a mutated source, so the
     * baseline must match the issue PHPUnit's error handler sees in the variant the worker serves (its line
     * numbers are those of the original, and Baseline\Issue hashes the original file's line on disk).
     */
    public function testIgnoredAndBaselinedDeprecationsLeaveTheMutantStatesToTheAssertions(): void
    {
        $root = self::root();
        $this->removeDir($this->cache . '/cache');
        file_put_contents($this->cache . '/sources.txt', $root . '/tests/fixtures/project/src/Legacy.php' . "\n");
        [$code, $out, $err] = self::php([
            $root . '/bin/strain-compile', $this->cache . '/cache', $this->cache . '/sources.txt', $this->cache . '/settings.json',
        ]);
        self::assertSame(0, $code, "compile failed:\n$out\n$err");
        $this->mutants = json_decode((string) file_get_contents($this->cache . '/cache/manifest.json'), true)['mutants'];

        foreach (['phpunit.legacy-ignored.xml', 'phpunit.legacy-baseline.xml'] as $config) {
            [$code, $out, $err] = $this->worker(['record'], config: $config);
            self::assertSame(0, $code, "$config: record failed:\n$out\n$err");

            foreach ([[], ['--no-warm']] as $options) {
                $results = $this->mutate($options, config: $config);
                $label = $config . ' ' . implode(' ', $options);

                // Removing the deprecation changes nothing the test can see; neither does the boundary of the cap.
                self::assertSame('escaped', $results[$this->mutantOn('trigger_error(', 'FunctionCallRemoval', 'Legacy.php')], $label);
                self::assertSame('escaped', $results[$this->mutantOn('if ($n > 100) {', 'GreaterThan', 'Legacy.php')], $label);
                self::assertSame('killed', $results[$this->mutantOn('if ($n > 100) {', 'GreaterThanNegotiation', 'Legacy.php')], $label);
                self::assertSame('killed', $results[$this->mutantOn('return $n + $n;', 'Plus', 'Legacy.php')], $label);
            }
        }
    }

    /**
     * A test runner deprecation PHPUnit 11.5 emits while the tests run (expects() on a test stub in tearDownAfterClass())
     * fails its run under failOnPhpunitDeprecation, so the recording fails too and says why. PHPUnit 10.5 emits
     * nothing there and PHPUnit 12 and 13 have no expects() on stubs (see the configuration's comment).
     */
    public function testRunnerIssuesWhileTheTestsRunFailTheRecording(): void
    {
        FixturePhpunit::requireMajor($this, 11);
        unlink($this->cache . '/cache/recording.json');

        [$code, $out, $err] = $this->worker(['record'], config: 'phpunit.runner-deprecation-at-run.xml');

        self::assertSame(2, $code, "$out\n$err");
        self::assertStringContainsString("Baseline tests failed:\n  PHPUnit test runner deprecation: Expectations configured on test doubles that are created as test stubs", $err);
        self::assertFileDoesNotExist($this->cache . '/cache/recording.json');
    }

    /** The same test runner deprecation with the setting off fails nothing, and decides no mutant, warm or not. */
    public function testRunnerIssuesWhileTheTestsRunDecideNothingWhenTheyDoNotFailTheRun(): void
    {
        FixturePhpunit::requireMajor($this, 11);
        $this->compile('StubUse.php');
        $config = 'phpunit.runner-deprecation-at-run-off.xml';

        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        $warm = $this->mutate(config: $config);
        $cold = $this->mutate(['--no-warm'], config: $config);
        self::assertSame($warm, $cold);
        // The test asserts nothing about StubUse.
        self::assertSame('escaped', $warm[$this->mutantOn('return $count > 1', 'GreaterThan', 'StubUse.php')]);
    }

    /**
     * A test runner deprecation raised only under a mutant would fail PHPUnit's run of that mutant under
     * failOnPhpunitDeprecation (PHPUnit 11.5 exits 1, see the configuration), so the mutant is killed, warm or not.
     */
    public function testRunnerIssueRaisedOnlyUnderAMutantKillsIt(): void
    {
        FixturePhpunit::requireMajor($this, 11);
        $this->compile('StubUse.php');
        $config = 'phpunit.runner-deprecation-mutant.xml';

        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        foreach ([[], ['--no-warm']] as $options) {
            $results = $this->mutate($options, config: $config);
            $label = implode(' ', $options);

            // `$count >= 1` configures the expectation; `$count <= 100` does not, and nothing else sees the change.
            self::assertSame('killed', $results[$this->mutantOn('return $count > 1', 'GreaterThan', 'StubUse.php')], $label);
            self::assertSame('escaped', $results[$this->mutantOn('return $count > 1', 'LessThan', 'StubUse.php')], $label);
        }
    }

    /**
     * A test runner issue that fails PHPUnit's run in the warm-up (here only there: the fixture misbehaves only in
     * the mutation run) aborts the run, named as a runner issue, not as a failing test.
     */
    public function testRunnerIssueInTheWarmUpAbortsTheRunAndIsNamedAsOne(): void
    {
        FixturePhpunit::requireMajor($this, 11);
        $config = 'phpunit.runner-issue-warm.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress'], config: $config);

        self::assertSame(2, $code, $err);
        self::assertStringContainsString(
            'PHPUnit reported a test runner issue that fails its run in the warm-up of the mutation run, with no mutant'
            . ' active, although the recording run passed: PHPUnit test runner deprecation: Expectations configured on test'
            . ' doubles that are created as test stubs',
            $err,
        );
        self::assertStringContainsString('(runner issue)', $err);
        self::assertStringNotContainsString('Tests that passed in the recording run failed', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /**
     * A test runner issue raised only when the tests run again after the warm-up (state the warm-up leaves behind)
     * fails the check with no mutant active as a failure, not as a skip: it is named as a runner issue, and --no-warm,
     * which the message offers for tests that can run only once per process, makes the run pass.
     */
    public function testRunnerIssueAfterTheWarmUpIsNoSkipAndAdvisesNoWarm(): void
    {
        FixturePhpunit::requireMajor($this, 11);
        $config = 'phpunit.runner-issue-after-warm.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, $out, $err] = $this->worker(['mutate', '--jobs=2', '--no-progress'], config: $config);

        self::assertSame(2, $code, $err);
        self::assertSame('', $out);
        self::assertStringContainsString(
            'With no mutant active, PHPUnit reports a test runner issue that fails its run when the tests run again in a'
            . ' child after the warm-up (PHPUnit test runner deprecation: Expectations configured on test doubles that are'
            . ' created as test stubs',
            $err,
        );
        self::assertStringContainsString(
            '(runner issue)), although the recording run passed. Something the warm-up leaves behind in the process causes'
            . ' it, and it would decide every mutant those tests cover. If the tests can run only once per process, run with'
            . ' --no-warm: each child then runs its tests in a process where no test ran before, and nothing checks them.',
            $err,
        );
        self::assertStringNotContainsString('skipped', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');

        // The test's own assertion kills it; without the warm-up the class runs once per process and raises nothing.
        $results = $this->mutate(['--no-warm'], config: $config);
        self::assertSame('killed', $results[$this->mutantOn('return $a + $b;', 'Plus')]);
    }

    /** An empty test suite fails the recording (exit 2) when the configuration fails on it, as PHPUnit's run (exit 1). */
    public function testEmptyTestSuiteFailsTheRecordingWhenTheConfigurationFailsOnIt(): void
    {
        unlink($this->cache . '/cache/recording.json');

        [$code, $out, $err] = $this->worker(['record'], config: 'phpunit.empty-fails.xml');

        self::assertSame(2, $code, "$out\n$err");
        self::assertStringContainsString("Baseline tests failed:\n  No tests executed! (the configuration fails on an empty test suite)", $err);
        self::assertFileDoesNotExist($this->cache . '/cache/recording.json');
    }

    /** A PHPUnit error while the suite is built fails the recording (exit 2), naming the test, on every major. */
    public function testPhpunitErrorWhileTheSuiteIsBuiltFailsTheRecording(): void
    {
        unlink($this->cache . '/cache/recording.json');

        [$code, $out, $err] = $this->worker(['record'], config: 'phpunit.provider-throws.xml');

        self::assertSame(2, $code, "$out\n$err");
        self::assertStringContainsString(
            "Baseline tests failed:\n  PHPUnit error in Fixture\TestsProviderThrows\ProviderThrowsTest::testAddsFromTheProvider: The data provider ",
            $err,
        );
        self::assertStringContainsString('the provider cannot provide', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/recording.json');
    }

    /**
     * A PHPUnit error raised while the suite is built only in the mutation run fails it as it fails the recording,
     * warm or not: no mutant is scored by it. PHPUnit 10.5 does not catch an exception of a generator provider (it
     * crashes, exit 255, see the configuration), so neither does the mutation run, which ends with it (exit 2).
     */
    public function testPhpunitErrorWhileTheSuiteIsBuiltInTheMutationRunFailsIt(): void
    {
        $config = 'phpunit.provider-throws-mutating.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        foreach ([[], ['--no-warm']] as $options) {
            [$code, $out, $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', ...$options], ['STRAIN_PROVIDER_THROWS' => '1'], $config);
            $label = implode(' ', $options);

            self::assertSame(2, $code, "$label\n$out\n$err");
            self::assertSame('', $out, $label);
            self::assertStringContainsString(
                FixturePhpunit::major() >= 11
                    ? "Baseline tests failed: PHPUnit error in Fixture\\TestsProviderThrowsWhenMutating\\ProviderThrowsWhenMutatingTest::testAddsFromTheProvider: The data provider "
                    : 'RuntimeException: the provider cannot provide',
                $err,
                $label,
            );
            self::assertFileDoesNotExist($this->cache . '/cache/results.json', $label);
        }
    }

    /**
     * A test runner issue raised only when a test left out of the warm-up runs on its own in its check fails that
     * check, named as a runner issue and blamed on the undeclared dependency, not on the warm-up.
     */
    public function testRunnerIssueOfATestRunOnItsOwnIsNamedAsOne(): void
    {
        FixturePhpunit::requireMajor($this, 11);
        $config = 'phpunit.runner-issue-alone.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, $out, $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--warm-max-test=0.2'], config: $config);

        self::assertSame(2, $code, $err);
        self::assertSame('', $out);
        self::assertStringContainsString(
            'Test Fixture\TestsRunnerIssueAlone\RunnerIssueAloneTest::testSlowAdd passed in the recording run, but with no'
            . ' mutant active, when run on its own as the mutants run it, PHPUnit reports a test runner issue that fails'
            . ' its run (PHPUnit test runner deprecation: Expectations configured on test doubles that are created as test stubs',
            $err,
        );
        self::assertStringContainsString('(runner issue)). It most likely depends on another test without declaring it', $err);
        self::assertStringNotContainsString('--no-warm', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /**
     * The bootstrap installs a project error handler that turns marked warnings into exceptions. A mutant raising a
     * marked warning is killed on every major. One raising another warning is killed on PHPUnit 13, whose handler
     * chains to the project's and records the warning (failOnWarning), and escapes on 10.5 to 12, which install no
     * handler of their own when they find one: as PHPUnit itself reports for the same change (see the configuration).
     * The children run with the source interceptor active.
     */
    public function testMutantsRaisingWarningsUnderAProjectErrorHandlerAreDecidedAsPhpunitDecides(): void
    {
        $this->compile('WarningSource.php');
        $config = 'phpunit.error-handler-mutant.xml';

        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        foreach ([[], ['--no-warm']] as $options) {
            $results = $this->mutate($options, config: $config);
            $label = implode(' ', $options);

            self::assertSame('killed', $results[$this->mutantOn('if ($count > 1) {', 'GreaterThan', 'WarningSource.php')], $label);
            self::assertSame(
                FixturePhpunit::major() >= 13 ? 'killed' : 'escaped',
                $results[$this->mutantOn('$values[0];', 'IncrementInteger', 'WarningSource.php')],
                $label,
            );
        }
    }

    /**
     * Test runner issues the configuration does not fail on are emitted again at every build; the mutation run builds
     * more than once (warm-up, then the children's build) and must not fail on them, warm or not.
     */
    public function testRunnerIssuesThatDoNotFailTheRunDoNotFailTheMutationRun(): void
    {
        $this->compile('StubUse.php');

        foreach (['phpunit.runner-warnings-off.xml', 'phpunit.runner-deprecation-off.xml'] as $config) {
            [$code, $out, $err] = $this->worker(['record'], config: $config);
            self::assertSame(0, $code, "$config: record failed:\n$out\n$err");

            $warm = $this->mutate(config: $config);
            $cold = $this->mutate(['--no-warm'], config: $config);
            self::assertSame($warm, $cold, $config);
            self::assertSame('killed', $warm[$this->mutantOn('return $count > 1', 'GreaterThan', 'StubUse.php')], $config);
            self::assertSame('escaped', $warm[$this->mutantOn('return $count > 1', 'LessThan', 'StubUse.php')], $config);
        }
    }

    /**
     * PHPUnit 11.5 deprecates doc-comment metadata with a test runner deprecation, which fails its run under
     * failOnPhpunitDeprecation (exit 1), so the recording fails; PHPUnit 10.5, 12.5 and 13.5 report OK (exit 0). On 13
     * this also shows that the adapter itself raises no PHPUnit deprecation (13 deprecates --do-not-cache-result).
     */
    public function testDocCommentMetadataFailsTheRecordingWherePhpunitDeprecatesIt(): void
    {
        unlink($this->cache . '/cache/recording.json');

        [$code, $out, $err] = $this->worker(['record'], config: 'phpunit.annotation-depends-deprecation.xml');

        if (FixturePhpunit::major() === 11) {
            self::assertSame(2, $code, "$out\n$err");
            self::assertStringContainsString(
                'PHPUnit test runner deprecation: Metadata found in doc-comment for method Fixture\\TestsAnnotationDepends\\AnnotationDependsTest::testConsumer()',
                $err,
            );
        } else {
            self::assertSame(0, $code, "$out\n$err");
        }
    }

    /** A suite of PHPT tests only, which take no part, still fails the recording when PHPUnit warns about its configuration. */
    public function testPhpunitWarningsFailTheRecordingOfASuiteOfExcludedTests(): void
    {
        unlink($this->cache . '/cache/recording.json');
        foreach (['phpunit.unsupported-trigger.xml', 'phpunit.unsupported-baseline.xml'] as $config) {
            [$code, $out, $err] = $this->worker(['record'], config: $config);

            self::assertSame(2, $code, "$config:\n$out\n$err");
            self::assertStringContainsString('PHPUnit test runner warning', $err, $config);
            self::assertFileDoesNotExist($this->cache . '/cache/recording.json', $config);
        }
    }

    /**
     * A child runs the class-level hooks of every class it selects, so their time is part of the timeout:
     * the recording keeps each class's overhead and the plan adds it with the same factor as the tests.
     */
    public function testClassLevelHookTimeIsPartOfTheTimeout(): void
    {
        $config = 'phpunit.slow-hook.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        // The worker's default cap of 10 s: the hook alone takes 2.2 s, so a limit of 1 s would end every child.
        $results = $this->mutate(['--no-warm', '--timeout=10'], config: $config);

        self::assertSame('escaped', $results[$this->mutantOn('return $a + $b;', 'Plus')]);
        self::assertGreaterThanOrEqual(2100.0, $this->recording()['classes']['Fixture\TestsSlowHook\SlowHookTest']['overheadMs']);
    }

    /**
     * Tests the plan names but this process's build of the suite does not have (here a data-set name with
     * the process id) would fail inside the tool in every child; the parent refuses to fork instead.
     */
    public function testPlannedTestsMissingFromTheBuildAbortTheRunBeforeForking(): void
    {
        $config = 'phpunit.rand.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        foreach ([[], ['--no-warm']] as $options) {
            [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', ...$options], config: $config);

            self::assertSame(2, $code, implode(' ', $options));
            self::assertStringContainsString('Fixture\TestsRand\RandTest::testAdd with data set "case ', $err);
            self::assertFileDoesNotExist($this->cache . '/cache/results.json');
        }
    }

    /**
     * A child that fails inside the tool says so and the run stops instead of scoring it: here PHPUnit,
     * stopped by a skip in the warm-up, never runs the child's tests.
     */
    public function testAChildFailingInsideTheToolAbortsTheRun(): void
    {
        $config = 'phpunit.stop.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress'], config: $config);
        self::assertSame(2, $code);
        self::assertStringContainsString('Fixture\TestsStop\BAddTest::testAdd', $err);
        self::assertStringContainsString('did not run', $err);
        self::assertStringContainsString('--no-warm', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');

        $results = $this->mutate(['--no-warm'], config: $config);
        self::assertSame('killed', $results[$this->mutantOn('return $a + $b;', 'Plus')]);
    }

    /**
     * A stop the mutant itself triggers (here a skip under stopOnSkipped) leaves the remaining selected tests
     * without an event; that is PHPUnit's own behaviour, not a tool failure. The tests that ran decide: escaped.
     */
    public function testStopTriggeredByTheMutantDecidesByTheTestsThatRan(): void
    {
        $config = 'phpunit.stop-skip.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        foreach ([[], ['--no-warm']] as $options) {
            $results = $this->mutate($options, config: $config);
            self::assertSame('escaped', $results[$this->mutantOn('return $a && ($b === true);', 'Identical')], implode(' ', $options));
        }
    }

    /** A failing test that stops PHPUnit under stopOnFailure kills the mutant, whatever did not run after it. */
    public function testStopOnFailureTriggeredByTheMutantKillsIt(): void
    {
        $config = 'phpunit.stop-failure.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        foreach ([[], ['--no-warm']] as $options) {
            $results = $this->mutate($options, config: $config);
            self::assertSame('killed', $results[$this->mutantOn('return $a && ($b === true);', 'Identical')], implode(' ', $options));
        }
    }

    /** The warm-up runs the mutation variants with no mutant active; a failure there is not a result to score. */
    public function testFailingWarmUpAbortsTheRunAndNamesTheTests(): void
    {
        $config = 'phpunit.warmup-fails.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress'], config: $config);

        self::assertSame(2, $code);
        self::assertStringContainsString('warm-up', $err);
        self::assertStringContainsString('Fixture\TestsWarmupFails\FailsWhenMutatingTest::testAdd', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /**
     * Tests that do not pass their check with no mutant active move to the fallback run, and the run goes on: one that
     * fails when it runs again after the warm-up (with the test that depends on it, which PHPUnit skips then), one that
     * is skipped then, and one that fails its own check (left out of the warm-up under a low threshold) or, warmed,
     * fails when it runs again. Every mutant gets the state the same
     * suite gives with those tests in process isolation (phpunit.moved-twin.xml), the report names each moved test with
     * its reason, and recording.json holds the reasons.
     */
    public function testTestsFailingTheirChecksMoveToTheFallbackRunAndGiveTheStatesOfIsolatedTests(): void
    {
        $twinConfig = 'phpunit.moved-twin.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $twinConfig);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        $twin = $this->mutate(['--jobs=3', '--timeout=10', '--warm-max-test=0.2'], config: $twinConfig);
        self::assertSame('escaped', $twin[$this->mutantOn('return $a + $b;', 'Plus')]);
        self::assertSame('escaped', $twin[$this->mutantOn('if ($a > $b) {', 'GreaterThan')]);
        self::assertSame('killed', $twin[$this->mutantOn('if ($a > $b) {', 'GreaterThanNegotiation')]);
        self::assertSame('killed', $twin[$this->mutantOn('return $a && ($b === true);', 'LogicalAnd')]);

        $config = 'phpunit.moved.xml';
        $once = 'Fixture\TestsMoved\OnceTest::testMaxOnce';
        $skip = 'Fixture\TestsMoved\SkipOnceTest::testBothOnce';
        $slow = 'Fixture\TestsMoved\SlowCheckTest::testSlowAdd';
        foreach (['0.2' => 'fails its check without a mutant', '10' => 'fails when run again in the same process'] as $threshold => $slowReason) {
            [$code, $out, $err] = $this->worker(['record'], config: $config);
            self::assertSame(0, $code, "record failed:\n$out\n$err");

            [$code, , $err] = $this->worker(['mutate', '--jobs=3', '--no-progress', '--timeout=10', "--warm-max-test=$threshold"], config: $config);

            self::assertSame(0, $code, $err);
            $reasons = [
                $once => 'fails when run again in the same process',
                'Fixture\TestsMoved\OnceTest::testAfterMaxOnce' => 'depends on a fallback test',
                $skip => 'skipped when run again after the warm-up',
                $slow => $slowReason,
            ];
            foreach ($reasons as $test => $reason) {
                self::assertStringContainsString("Moved to the fallback run: $test ($reason)\n", $err, (string) $threshold);
            }
            self::assertSame(4, substr_count($err, 'Moved to the fallback run: '), $err);
            self::assertSame($reasons, array_map(
                static fn (array $test): string => $test['fallback'],
                array_filter($this->recording()['tests'], static fn (array $test): bool => isset($test['fallback'])),
            ));
            self::assertSame($twin, $this->results(), (string) $threshold);
        }
    }

    /**
     * A mutant decided by a test before that test failed its check is decided again once the test moved: here every
     * mutant of add(), which only SlowCheckTest::testSlowAdd reaches, was killed by it in a child of the warm process
     * (the test fails there whatever the mutant) before its check failed; each is then decided by its fallback run and
     * escapes, as the weak test lets every mutant of add() escape.
     */
    public function testAMutantDecidedByAMovedTestIsDecidedAgainInTheFallbackRun(): void
    {
        $config = 'phpunit.moved.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        $add = array_values(array_filter(
            $this->mutants,
            fn (array $mutant): bool => $mutant['line'] === $this->lineOf('return $a + $b;') && $mutant['state'] !== 'unsupported',
        ));
        self::assertNotSame([], $add);
        $dir = $this->cache . '/moved';
        mkdir($dir);

        [$code, , $err] = $this->worker(
            ['mutate', '--jobs=3', '--no-progress', '--timeout=10', '--warm-max-test=0.2'],
            ['FIXTURE_MOVED_DIR' => $dir, 'FIXTURE_MOVED_MUTANTS' => (string) count($add)],
            $config,
        );

        self::assertSame(0, $code, $err);
        self::assertCount(count($add), glob($dir . '/m.*') ?: [], 'each mutant of add() ran in a child before the check failed');
        $results = $this->results();
        foreach ($add as $mutant) {
            self::assertSame('escaped', $results[$mutant['id']], $mutant['mutator']);
            self::assertNotSame([], glob($this->cache . "/cache/fallback/mutant-{$mutant['id']}/*", GLOB_ONLYDIR) ?: [], $mutant['mutator']);
        }
    }

    /**
     * The tests of a class whose class-level hook errors when it runs again in a process all move to the fallback run.
     * The mutants the hook alone reaches stay out-of-reach, as the shared recording counted its points as reached outside
     * any test (outsidePoints), while the twin with process isolation decides them in its fallback runs; the mutants of
     * the tests themselves get the twin's states, and the run ends normally. A known limitation, pinned here.
     */
    public function testMutantsOnlyTheHookOfAMovedClassReachesStayOutOfReach(): void
    {
        $doubled = array_values(array_filter(
            $this->mutants,
            fn (array $mutant): bool => $mutant['line'] === $this->lineOf('return $a * 2;') && $mutant['state'] !== 'unsupported',
        ));
        self::assertNotSame([], $doubled);
        $hook = array_column($doubled, 'id');

        [$code, $out, $err] = $this->worker(['record'], config: 'phpunit.moved-hook-twin.xml');
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        $twin = $this->mutate(['--jobs=3', '--timeout=10'], config: 'phpunit.moved-hook-twin.xml');

        $config = 'phpunit.moved-hook.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        [$code, , $err] = $this->worker(['mutate', '--jobs=3', '--no-progress', '--timeout=10'], config: $config);

        self::assertSame(0, $code, $err);
        self::assertSame(
            "Moved to the fallback run: Fixture\\TestsMovedHook\\HookOnceTest::testAdd (fails when run again in the same process)\n"
            . "Moved to the fallback run: Fixture\\TestsMovedHook\\HookOnceTest::testMax (fails when run again in the same process)\n",
            $err,
        );
        self::assertSame(array_fill_keys($hook, 'killed'), array_intersect_key($twin, array_flip($hook)));
        $results = $this->results();
        self::assertSame(array_fill_keys($hook, 'out-of-reach'), array_intersect_key($results, array_flip($hook)));
        self::assertSame(array_diff_key($twin, array_flip($hook)), array_diff_key($results, array_flip($hook)));
        self::assertSame('killed', $results[$this->mutantOn('return $a + $b;', 'Plus')]);
        self::assertSame('escaped', $results[$this->mutantOn('if ($a > $b) {', 'GreaterThan')]);
    }

    /**
     * --no-warm runs no checks, so nothing moves to the fallback run: every child builds its tests and runs them cold,
     * once, and here the states are those of the twin with process isolation anyway.
     */
    public function testWithoutTheWarmUpNoTestMoves(): void
    {
        $config = 'phpunit.moved.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        $recording = $this->recording();

        [$code, , $err] = $this->worker(['mutate', '--jobs=3', '--no-progress', '--timeout=10', '--no-warm'], config: $config);

        self::assertSame(0, $code, $err);
        self::assertSame('', $err);
        self::assertSame($recording, $this->recording());
        $results = $this->results();
        self::assertSame('escaped', $results[$this->mutantOn('return $a + $b;', 'Plus')]);
        self::assertSame('escaped', $results[$this->mutantOn('if ($a > $b) {', 'GreaterThan')]);
    }

    /**
     * State the warm-up leaves behind can make tests fail in every child whatever the mutant (false kills). One child
     * with no mutant active runs every test the plan selects first; a test that fails there moves to the fallback run,
     * where each process runs it once, and the mutants get the states the cold run gives.
     */
    public function testTestsFailingAfterTheWarmUpWithNoMutantMoveToTheFallbackRun(): void
    {
        $config = 'phpunit.warm.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--timeout=10'], config: $config);
        self::assertSame(0, $code, $err);
        self::assertSame("Moved to the fallback run: Fixture\\TestsWarm\\WarmTest::testAddRegistersOnce (fails when run again in the same process)\n", $err);
        $moved = $this->results();

        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        $results = $this->mutate(['--no-warm', '--timeout=10'], config: $config);
        self::assertSame('escaped', $results[$this->mutantOn('return $a + $b;', 'Plus')]);
        self::assertSame($results, $moved);
    }

    /**
     * A run on the recording a move rewrote finds the test in the fallback run already: no test moves again, and the
     * mutants get the same states.
     */
    public function testARunOnTheRewrittenRecordingMovesNothingAndGivesTheSameStates(): void
    {
        $config = 'phpunit.warm.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--timeout=10'], config: $config);
        self::assertSame(0, $code, $err);
        self::assertStringContainsString('Moved to the fallback run: ', $err);
        $first = $this->results();
        $recording = $this->recording();

        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--timeout=10'], config: $config);

        self::assertSame(0, $code, $err);
        self::assertSame('', $err);
        self::assertSame($first, $this->results());
        self::assertSame($recording, $this->recording());
    }

    /**
     * The warm-up leaves out tests recorded as slower than the threshold and the tests depending on them;
     * the run with no mutant active still runs them, and the mutants end as they do with everything warmed.
     */
    public function testWarmUpLeavesOutSlowTestsAndTheTestsDependingOnThem(): void
    {
        $config = 'phpunit.warm-slow.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        $quick = $this->cache . '/markers-quick';
        mkdir($quick);
        // Its slow test sleeps 0.25 s: the worker's default cap keeps that far from the limit on a loaded host.
        $skipping = $this->mutate(['--warm-max-test=0.2', '--timeout=10'], ['FIXTURE_WARM_MARKERS' => $quick], $config);
        $all = $this->cache . '/markers-all';
        mkdir($all);
        $warmingAll = $this->mutate(['--timeout=10'], ['FIXTURE_WARM_MARKERS' => $all], $config);

        // The worker is this process's child, so a test whose parent is this process ran in the warm-up.
        self::assertSame(['fast'], self::markedIn($quick, warmUp: true));
        self::assertSame(['dependent', 'fast', 'slow'], self::markedIn($quick, warmUp: false));
        self::assertSame(['dependent', 'fast', 'slow'], self::markedIn($all, warmUp: true));
        self::assertSame($warmingAll, $skipping);
        self::assertSame('killed', $skipping[$this->mutantOn('return $a + $b;', 'Plus')]);
    }

    /**
     * A slow test that fails when run again in one process: warmed, it runs a second time in the run with no mutant
     * active and moves to the fallback run; left out, its own check runs it once, as the mutants do, and passes. Either
     * way the mutants get the states of the cold run.
     */
    public function testSlowTestFailingOnlyWhenRunAgainPassesItsOwnCheckWhenNotWarmed(): void
    {
        $config = 'phpunit.warm-slow-once.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--timeout=10'], config: $config);
        self::assertSame(0, $code, $err);
        self::assertSame(
            "Moved to the fallback run: Fixture\\TestsWarmSlowOnce\\OnceSlowTest::testSlowRegistersOnce (fails when run again in the same process)\n",
            $err,
            'warmed by the default threshold, the test runs twice in the null mutant',
        );
        $moved = $this->results();

        // The worker's default cap, far from the 0.25 s the slow test sleeps.
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        [$code, , $err] = $this->worker(['mutate', '--jobs=4', '--no-progress', '--warm-max-test=0.2', '--timeout=10'], config: $config);
        self::assertSame(0, $code, $err);
        self::assertSame('', $err, 'left out, the test passes its own check');
        $skipping = $this->results();
        self::assertSame($this->mutate(['--no-warm', '--timeout=10'], config: $config), $skipping);
        self::assertSame($skipping, $moved);
        self::assertSame('escaped', $skipping[$this->mutantOn('return $a + $b;', 'Plus')]);
    }

    /**
     * A test the warm-up left out never ran in this process before its own check, so its failure there is not state the
     * warm-up left behind: it moves to the fallback run with the reason that it fails its check, and is decided there
     * (here it fails only in the mutation phase's own process, standing for what fails only there).
     */
    public function testLeftOutTestFailingWithNoMutantMovesToTheFallbackRun(): void
    {
        $config = 'phpunit.warm-slow-fails.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--warm-max-test=0.2', '--timeout=10'], config: $config);

        self::assertSame(0, $code, $err);
        self::assertSame(
            "Moved to the fallback run: Fixture\\TestsWarmSlowFails\\SlowFailsWhenMutatingTest::testSlowAdd (fails its check without a mutant)\n",
            $err,
        );
        self::assertSame('fails its check without a mutant', $this->recording()['tests']['Fixture\TestsWarmSlowFails\SlowFailsWhenMutatingTest::testSlowAdd']['fallback']);
        self::assertSame('killed', $this->results()[$this->mutantOn('return $a + $b;', 'Plus')]);
    }

    /**
     * The defect the checks exist for: a slow test needing what an earlier test built, without declaring it, fails on
     * its own in every mutant that selects only it, which would score those mutants as killed. It moves to the fallback
     * run and fails there too, in its own PHPUnit process: the run ends and names it.
     */
    public function testLeftOutTestFailingOnItsOwnAbortsTheRunAndNamesIt(): void
    {
        $config = 'phpunit.order-dependent.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--warm-max-test=0.2'], config: $config);

        self::assertSame(2, $code, $err);
        self::assertStringStartsWith(
            "Moved to the fallback run: Fixture\\TestsOrderDependent\\OrderTest::testUse (fails its check without a mutant)\n"
            . 'Mutation run failed: RuntimeException: Tests moved to the fallback run, as they did not pass their check with'
            . ' no mutant active, do not pass there either, each in a PHPUnit process of its own with no mutant active:'
            . ' Fixture\\TestsOrderDependent\\OrderTest::testUse (in a separate PHPUnit process: ',
            $err,
        );
        self::assertStringContainsString('#[Depends]', $err);
        self::assertStringNotContainsString('--no-warm', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /**
     * Every test a check runs passed in the recording run, so a test skipped on its own does not behave as recorded:
     * every mutant that selects only it would skip it too and come out escaped. It moves to the fallback run, is
     * skipped in its own PHPUnit process too, and the run ends saying so.
     */
    public function testLeftOutTestSkippedOnItsOwnAbortsTheRunAndSaysItIsSkipped(): void
    {
        $config = 'phpunit.skip-alone.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, $out, $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--warm-max-test=0.2'], config: $config);

        self::assertSame(2, $code, $err);
        self::assertSame('', $out);
        self::assertStringContainsString(
            "Moved to the fallback run: Fixture\\TestsSkipAlone\\SkipAloneTest::testUse (fails its check without a mutant)\n",
            $err,
        );
        self::assertStringContainsString(
            'Fixture\TestsSkipAlone\SkipAloneTest::testUse (skipped in a separate PHPUnit process, although it ran in the recording run)',
            $err,
        );
        self::assertStringNotContainsString('--no-warm', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /**
     * A test that ends the process when run again after the warm-up (it declares a class with eval()) ends the check's
     * process: it moves to the fallback run with a reason of its own, and the check runs again for the rest of its
     * tests, where the next test that cannot run twice fails and moves too. The mutants get the states of the cold run;
     * those only the moved test reaches are decided in the fallback run.
     */
    public function testATestThatEndsTheCheckProcessMovesToTheFallbackRunAndTheCheckGoesOn(): void
    {
        $config = 'phpunit.redeclare.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--timeout=10'], config: $config);

        self::assertSame(0, $code, $err);
        self::assertSame(
            "Moved to the fallback run: Fixture\\TestsRedeclare\\RedeclareTest::testDeclaresAClass with data set \"class 1\" (ends the process when run again after the warm-up)\n"
            . "Moved to the fallback run: Fixture\\TestsRedeclare\\RedeclareTest::testRegistersOnce (fails when run again in the same process)\n",
            $err,
        );
        $tests = $this->recording()['tests'];
        self::assertSame('ends the process when run again after the warm-up', $tests['Fixture\TestsRedeclare\RedeclareTest::testDeclaresAClass with data set "class 1"']['fallback']);
        self::assertSame('fails when run again in the same process', $tests['Fixture\TestsRedeclare\RedeclareTest::testRegistersOnce']['fallback']);
        self::assertArrayNotHasKey('fallback', $tests['Fixture\TestsRedeclare\RedeclareTest::testAdd']);
        $warm = $this->results();
        $max = $this->mutantOn('if ($a > $b) {', 'GreaterThanNegotiation');
        self::assertSame('killed', $warm[$max]);
        self::assertContains($max, json_decode((string) file_get_contents($this->cache . '/cache/fallback-mutants.json'), true));

        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        self::assertSame($this->mutate(['--no-warm', '--timeout=10'], config: $config), $warm);
    }

    /**
     * A check whose process ends outside of any test (here in a class-level hook that cannot run twice) cannot move a
     * test: the run ends and names the fatal error.
     */
    public function testACheckProcessEndingOutsideOfATestAbortsTheRunAndNamesTheError(): void
    {
        $config = 'phpunit.redeclare.xml';
        $env = ['FIXTURE_REDECLARE_HOOK' => '1'];
        [$code, $out, $err] = $this->worker(['record'], $env, $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--timeout=10'], $env, $config);

        self::assertSame(2, $code, $err);
        self::assertMatchesRegularExpression(
            '~^Mutation run failed: RuntimeException: With no mutant active, tests fail when run again in a child after the'
                . ' warm-up \(the process ended while they ran, outside of any test: Fatal error: Cannot (re)?declare class'
                . ' Fixture\\\\TestsRedeclare\\\\DeclaredInHook.* in \S+/tests-redeclare/RedeclareTest\.php\(\d+\) : eval\(\)\'d code'
                . ' on line 1\), although they passed in the recording run\. .* --no-warm.*\n\z~',
            $err,
        );
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /**
     * At most 20 tests move to the fallback run because they ended a check's process; the next one ends the run, named
     * with its fatal error.
     */
    public function testTheTwentyFirstTestThatEndsTheCheckProcessAbortsTheRun(): void
    {
        $config = 'phpunit.redeclare.xml';
        $env = ['FIXTURE_REDECLARE_MANY' => '21'];
        [$code, $out, $err] = $this->worker(['record'], $env, $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--timeout=10'], $env, $config);

        self::assertSame(2, $code, $err);
        $lines = explode("\n", rtrim($err, "\n"));
        $last = array_pop($lines);
        $moved = [];
        for ($n = 1; $n <= 20; $n++) {
            $moved[] = "Moved to the fallback run: Fixture\\TestsRedeclare\\RedeclareTest::testDeclaresAClass with data set \"class $n\" (ends the process when run again after the warm-up)";
        }
        self::assertSame($moved, $lines);
        self::assertMatchesRegularExpression(
            '~^Mutation run failed: RuntimeException: With no mutant active, tests fail when run again in a child after the'
                . ' warm-up \(the process ended while Fixture\\\\TestsRedeclare\\\\RedeclareTest::testDeclaresAClass with data set'
                . ' "class 21" ran: Fatal error: Cannot (re)?declare class Fixture\\\\TestsRedeclare\\\\Declared21.*; 20 tests that'
                . ' ended it before moved to the fallback run, the most one run moves that way\), although~',
            $last,
        );
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /**
     * A quick test declaring a dependency on a slow test of another class: the cheaper class would go first and
     * PHPUnit would skip the dependent, so a selection with a dependency across classes keeps the recording order.
     */
    public function testLeftOutTestWithASlowerDependencyInAnotherClassGivesTheSameStatesAsWhenWarmed(): void
    {
        $config = 'phpunit.cross-class.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        $recording = $this->recording();
        self::assertSame(['Fixture\TestsCrossClass\ADepTest::testSlow'], $recording['tests']['Fixture\TestsCrossClass\BUseTest::testQuick']['depends']);
        self::assertSame([], WarmUpPlan::select($recording, 0.2));

        // The worker's default cap, far from the 0.3 s the dependency sleeps.
        $leftOut = $this->mutate(['--warm-max-test=0.2', '--timeout=10'], config: $config);
        $warmed = $this->mutate(['--warm-max-test=100', '--timeout=10'], config: $config);

        self::assertSame($warmed, $leftOut);
        // Only the dependent covers max(), so it ran in that mutant's child.
        self::assertSame('killed', $leftOut[$this->mutantOn('if ($a > $b) {', 'GreaterThanNegotiation')]);
    }

    public function testLeftOutTestWithADeclaredDependencyPassesItsCheck(): void
    {
        $config = 'phpunit.order-declared.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        // The worker's default cap, far from the 0.5 s the dependent test and its dependency sleep.
        $results = $this->mutate(['--warm-max-test=0.2', '--timeout=10'], config: $config);

        self::assertSame('escaped', $results[$this->mutantOn('if ($a > $b) {', 'GreaterThan')]);
    }

    public function testLeftOutTestPassingOnItsOwnGivesTheSameStatesAsWhenWarmed(): void
    {
        $config = 'phpunit.warm-slow.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        self::assertArrayNotHasKey('Fixture\TestsWarmSlow\SlowTest', WarmUpPlan::select($this->recording(), 0.2));
        self::assertArrayHasKey('Fixture\TestsWarmSlow\SlowTest', WarmUpPlan::select($this->recording(), 10.0));

        // The worker's default cap, far from the 0.25 s the slow test sleeps.
        $leftOut = $this->mutate(['--warm-max-test=0.2', '--timeout=10'], config: $config);
        $warmed = $this->mutate(['--warm-max-test=10', '--timeout=10'], config: $config);

        self::assertSame($warmed, $leftOut);
    }

    /** With every test left out there is no run of the warmed tests, only one check per selected test. */
    public function testWithNoWarmedTestSelectedOnlyTheSingleTestChecksRun(): void
    {
        $recording = $this->recording();
        self::assertSame([], WarmUpPlan::select($recording, 0.000001));
        $checks = WarmUpPlan::checks($recording, MutationPlan::build($this->mutants, $recording, false, 10.0)['toRun'], []);
        self::assertNotContains(0, array_column($checks, 'id'));
        self::assertGreaterThan(1, count($checks));

        self::assertSame($this->mutate(), $this->mutate([self::LEAVE_ALL_OUT]));
    }

    /**
     * The run with no mutant active takes one of the jobs and the mutants start beside it: here it waits until
     * every mutant has ended and been reaped, which could never happen if the mutants waited for it.
     */
    public function testMutantsRunAndFinishWhileTheNullMutantRuns(): void
    {
        [$code, $err, $dir, $count] = $this->runNullCheck('wait', ['--jobs=2']);

        self::assertSame(0, $code, $err);
        self::assertSame((string) $count, (string) @file_get_contents($dir . '/seen'));
        self::assertCount(1, glob($dir . '/null.*'));
        self::assertMatchesRegularExpression('/^[.MTE]{' . $count . '}\n$/', $err);
        self::assertCount(count($this->mutants), $this->results());
    }

    /**
     * The run with no mutant active failing after every mutant has ended moves its tests to the fallback run, and no
     * mutant was reported before: here the tests fail in their own PHPUnit process too, and the run ends.
     */
    public function testNullMutantFailingAfterTheMutantsFinishedMovesItsTestsBeforeAnyMutantIsReported(): void
    {
        [$code, $err, $dir, $count] = $this->runNullCheck('wait-fail', ['--jobs=3']);

        self::assertSame(2, $code, $err);
        self::assertSame((string) $count, (string) @file_get_contents($dir . '/seen'));
        self::assertStringStartsWith(
            "Moved to the fallback run: Fixture\\TestsNullCheck\\NullCheckTest::testAdd (fails when run again in the same process)\n"
            . "Moved to the fallback run: Fixture\\TestsNullCheck\\NullCheckTest::testMaxAndBoth (fails when run again in the same process)\n",
            $err,
        );
        self::assertStringContainsString('do not pass there either', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /** The run with no mutant active running out of its time is a failed check, also after the mutants ended. */
    public function testNullMutantRunningOutOfTimeAbortsTheRun(): void
    {
        // Two slots for the mutants and 5 s for all of them to end before the null mutant's limit, also on a loaded host.
        [$code, $err, $dir, $count] = $this->runNullCheck('wait-hang', ['--jobs=3', '--null-timeout=5']);

        self::assertSame(2, $code, $err);
        self::assertSame((string) $count, (string) @file_get_contents($dir . '/seen'));
        self::assertStringContainsString('did not finish within 5.0 s', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /** With one job the run with no mutant active runs first and alone: never two children at a time. */
    public function testWithOneJobTheNullMutantRunsAlone(): void
    {
        [$code, $err, $dir] = $this->runNullCheck('lock', ['--jobs=1']);

        self::assertSame(0, $code, $err);
        self::assertCount(1, glob($dir . '/null.*'));
        self::assertNotSame([], glob($dir . '/m.*'));
        self::assertSame(['1'], self::contentsOf(glob($dir . '/m.*')));
        self::assertSame([], glob($dir . '/overlap.*'));
        self::assertCount(count($this->mutants), $this->results());
    }

    /** With one job the checks run one at a time, and the first mutant starts only after the last check ended. */
    public function testWithOneJobTheChecksRunOneAtATimeBeforeTheMutants(): void
    {
        [$code, $err, $dir] = $this->runNullCheck('lock', ['--jobs=1', self::LEAVE_ALL_OUT]);

        self::assertSame(0, $code, $err);
        self::assertCount(2, glob($dir . '/null.*'));
        self::assertNotSame([], glob($dir . '/m.*'));
        // Every check had started before any mutant, and none overlapped another process.
        self::assertSame(['2'], self::contentsOf(glob($dir . '/m.*')));
        self::assertSame([], glob($dir . '/overlap.*'));
        self::assertCount(count($this->mutants), $this->results());
    }

    /**
     * As many checks as jobs, each waiting until every mutant has ended: only the slot kept for the mutants
     * lets them run, otherwise the checks would wait out their 20 s and fail.
     */
    public function testWithSeveralJobsOneSlotStaysForTheMutants(): void
    {
        [$code, $err, $dir, $count] = $this->runNullCheck('wait', ['--jobs=2', self::LEAVE_ALL_OUT]);

        self::assertSame(0, $code, $err);
        self::assertCount(2, glob($dir . '/null.*'));
        self::assertSame((string) $count, (string) @file_get_contents($dir . '/seen'));
        self::assertMatchesRegularExpression('/^[.MTE]{' . $count . '}\n$/', $err);
        self::assertCount(count($this->mutants), $this->results());
    }

    /**
     * A check of one test failing after every mutant has ended moves the test to the fallback run, and no mutant was
     * reported before: here the test fails in its own PHPUnit process too, and the run ends.
     */
    public function testCheckFailingAfterTheMutantsFinishedMovesItsTestBeforeAnyMutantIsReported(): void
    {
        [$code, $err, $dir, $count] = $this->runNullCheck('wait-fail', ['--jobs=3', self::LEAVE_ALL_OUT]);

        self::assertSame(2, $code, $err);
        self::assertSame((string) $count, (string) @file_get_contents($dir . '/seen'));
        self::assertMatchesRegularExpression(
            '/^Moved to the fallback run: Fixture\\\\TestsNullCheck\\\\NullCheckTest::test\\w+ \\(fails its check without a mutant\\)\n/',
            $err,
        );
        self::assertStringContainsString('do not pass there either', $err);
        self::assertStringNotContainsString('--no-warm', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /** A check of one test running out of its time aborts the run, also after the mutants ended. */
    public function testCheckRunningOutOfTimeAbortsTheRun(): void
    {
        // One slot for the mutants and 5 s for all of them to end before the checks' limit, also on a loaded host.
        [$code, $err, $dir, $count] = $this->runNullCheck('wait-hang', ['--jobs=3', '--null-timeout=5', self::LEAVE_ALL_OUT]);

        self::assertSame(2, $code, $err);
        self::assertSame((string) $count, (string) @file_get_contents($dir . '/seen'));
        self::assertMatchesRegularExpression(
            '/Test Fixture\\\\TestsNullCheck\\\\NullCheckTest::test\w+ passed in the recording run but did not pass with no mutant'
            . ' active when run on its own \\(it did not finish within 5\\.0 s\\)\\. That would decide every mutant it covers\\./',
            $err,
        );
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /**
     * A timeout can come from what runs beside the mutant. A mutant that timed out while its tests fit in its limit
     * runs once more at the end, alone, and only that run is reported: here each loops only on its first run.
     */
    public function testMutantTimingOutOnlyOnItsFirstRunGetsTheStateOfItsRerun(): void
    {
        [$plus, $greater] = [$this->mutantOn('return $a + $b;', 'Plus'), $this->mutantOn('if ($a > $b) {', 'GreaterThan')];
        [$code, $err, $dir] = $this->runRerun('once', [$plus, $greater], ['--jobs=4', '--no-progress', '--timeout=1']);

        self::assertSame(0, $code, $err);
        $results = $this->results();
        self::assertSame('killed', $results[$plus]);
        self::assertSame('escaped', $results[$greater]);
        self::assertSame(2, self::runsOf($dir, $plus));
        self::assertSame(2, self::runsOf($dir, $greater));
    }

    public function testMutantTimingOutAgainStaysTimeoutAndRunsExactlyTwice(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        [$code, $err, $dir] = $this->runRerun('always', [$plus], ['--jobs=4', '--no-progress', '--timeout=1']);

        self::assertSame(0, $code, $err);
        self::assertSame('timeout', $this->results()[$plus]);
        self::assertSame(2, self::runsOf($dir, $plus));
        // Every other mutant ran once.
        foreach (glob($dir . '/runs.*') ?: [] as $runs) {
            self::assertSame($runs === "$dir/runs.$plus" ? 2 : 1, count(file($runs) ?: []), $runs);
        }
    }

    /** Tests recorded as longer than the mutant's limit time out whatever runs beside them: no re-run. */
    public function testMutantWhoseTestsAreRecordedLongerThanItsLimitIsNotRerun(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        $slower = static function (array $recording): array {
            $recording['tests']['Fixture\TestsRerun\RerunTest::testAdd']['ms'] = 20000.0;

            return $recording;
        };
        [$code, $err, $dir] = $this->runRerun('always', [$plus], ['--jobs=4', '--no-progress', '--timeout=1'], $slower);

        self::assertSame(0, $code, $err);
        $planned = array_column(MutationPlan::build($this->mutants, $this->recording(), false, 1.0)['toRun'], null, 'id')[$plus];
        self::assertGreaterThanOrEqual($planned['timeout'], $planned['recorded']);
        self::assertSame('timeout', $this->results()[$plus]);
        self::assertSame(1, self::runsOf($dir, $plus));
    }

    /** A mutant that had the processor for its whole limit was not held up by what ran beside it: no re-run. */
    public function testMutantThatUsedItsLimitAsCpuTimeIsNotRerun(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        $trace = $this->cache . '/trace.jsonl';
        // The limit is a little over 1 s and the alarm comes at 2 s.
        [$code, $err, $dir] = $this->runRerun('busy', [$plus], ['--jobs=2', '--no-progress', '--timeout=10'], env: ['STRAIN_TRACE' => $trace]);

        self::assertSame(0, $code, $err);
        self::assertSame('timeout', $this->results()[$plus]);
        if (self::traceOf($trace, $plus)[0]['cpu'] < 1.8) {
            self::markTestSkipped('the machine is too loaded: the mutant did not get a processor for its whole limit');
        }
        self::assertSame(1, self::runsOf($dir, $plus));
    }

    /**
     * The alarm comes at the limit rounded up to a whole second, so a mutant that used its limit as CPU time but not the
     * time until the alarm was held up: alone it gets further.
     */
    public function testMutantThatUsedItsLimitButNotTheTimeUntilItsAlarmIsRerun(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        // The limit is a little over 1 s, the alarm comes at 2 s, and the mutant uses 1.3 s.
        [$code, $err, $dir] = $this->runRerun('partly-busy', [$plus], ['--jobs=4', '--no-progress', '--timeout=10']);

        self::assertSame(0, $code, $err);
        self::assertSame('timeout', $this->results()[$plus]);
        self::assertSame(2, self::runsOf($dir, $plus));
    }

    /**
     * Load can also make the same work take more CPU time. Where the limit leaves the tests little room (the cap cut it),
     * a mutant that used all of it as CPU time may be such a case and runs once more.
     */
    public function testMutantThatUsedItsLimitAsCpuTimeIsRerunWhenItsTestsNeedMuchOfIt(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        $slower = static function (array $recording): array {
            $recording['tests']['Fixture\TestsRerun\RerunTest::testAdd']['ms'] = 500.0;

            return $recording;
        };
        [$code, $err, $dir] = $this->runRerun('busy', [$plus], ['--jobs=4', '--no-progress', '--timeout=1'], $slower);

        self::assertSame(0, $code, $err);
        self::assertSame('timeout', $this->results()[$plus]);
        self::assertSame(2, self::runsOf($dir, $plus));
    }

    /** A re-run starts only when no other child is alive, and no child starts beside it. */
    public function testNoOtherChildIsAliveDuringARerun(): void
    {
        if (!is_dir('/proc/self')) {
            self::markTestSkipped('needs /proc to watch the children');
        }

        [$plus, $greater] = [$this->mutantOn('return $a + $b;', 'Plus'), $this->mutantOn('if ($a > $b) {', 'GreaterThan')];
        [$code, $err, $dir] = $this->runRerun('once', [$plus, $greater], ['--jobs=3', '--no-progress', '--timeout=1']);

        self::assertSame(0, $code, $err);
        self::assertCount(2, glob($dir . '/rerun.*') ?: []);
        self::assertSame([], glob($dir . '/overlap.*'));
        self::assertSame(2, self::runsOf($dir, $plus));
        self::assertSame(2, self::runsOf($dir, $greater));
    }

    /** With one job every mutant already ran alone. */
    public function testWithOneJobNothingIsRerun(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        [$code, $err, $dir] = $this->runRerun('always', [$plus], ['--jobs=1', '--no-progress', '--timeout=1']);

        self::assertSame(0, $code, $err);
        self::assertSame('timeout', $this->results()[$plus]);
        self::assertSame(1, self::runsOf($dir, $plus));
        self::assertSame([], glob($dir . '/rerun.*'));
    }

    /** A mutant to re-run is not reported after its first run; it is reported once, at the end, with its final state. */
    public function testEveryMutantIsReportedExactlyOnce(): void
    {
        [$plus, $greater] = [$this->mutantOn('return $a + $b;', 'Plus'), $this->mutantOn('if ($a > $b) {', 'GreaterThan')];
        [$code, $err, , $count] = $this->runRerun('once', [$plus, $greater], ['--jobs=3', '--timeout=1']);

        self::assertSame(0, $code, $err);
        self::assertMatchesRegularExpression('/^[.MTE]{' . $count . '}\n$/', $err);
        $raw = (string) file_get_contents($this->cache . '/cache/results.json');
        foreach ($this->mutants as $mutant) {
            self::assertSame(1, substr_count($raw, sprintf('"%d":', $mutant['id'])), (string) $mutant['id']);
        }
        self::assertCount(count($this->mutants), $this->results());
        // The two re-runs are the last to report, in either order.
        $last = str_split(substr($err, -3, 2));
        sort($last);
        self::assertSame(['.', 'M'], $last);
        self::assertSame(['killed', 'escaped'], [$this->results()[$plus], $this->results()[$greater]]);
    }

    public function testToolFailureInARerunAbortsTheRun(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        [$code, $err, $dir] = $this->runRerun('fail-rerun', [$plus], ['--jobs=3', '--no-progress', '--timeout=1']);

        self::assertSame(2, $code, $err);
        self::assertStringContainsString("The tool failed while running mutant #$plus: the tool failed in a re-run", $err);
        self::assertSame(2, self::runsOf($dir, $plus));
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /**
     * A check failing after every mutant has ended moves its test while a re-run waits: the re-run of a mutant whose plan
     * changes is dropped. Here the test fails in its own PHPUnit process too, and the run ends.
     */
    public function testCheckFailingWhileRerunsWaitAbortsTheRunWithoutRerunning(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        // The checks wait for the looping mutant, so they get a limit well past its 1 s.
        [$code, $err, $dir] = $this->runRerun('check-fail', [$plus], ['--jobs=3', '--no-progress', '--timeout=1', '--null-timeout=20', self::LEAVE_ALL_OUT]);

        self::assertSame(2, $code, $err);
        self::assertMatchesRegularExpression('/^Moved to the fallback run: Fixture\\\\TestsRerun\\\\RerunTest::test\w+ \\(fails its check without a mutant\\)\n/', $err);
        self::assertStringContainsString('do not pass there either', $err);
        self::assertSame(1, self::runsOf($dir, $plus));
        self::assertSame([], glob($dir . '/rerun.*'));
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    /**
     * A mutant waiting for its re-run when the checks of its tests fail is decided again: the tests pass in their own
     * PHPUnit processes, so they move, the waiting re-run is dropped, and the mutant is decided by its fallback run
     * (where it runs normally, as on a re-run) instead.
     */
    public function testAMutantWaitingForItsRerunIsDecidedAgainWhenItsTestsMove(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        $trace = $this->cache . '/trace.jsonl';
        // The checks wait for the looping mutant, so they get a limit well past its own (5 times its recorded time plus 1 s).
        [$code, $err, $dir] = $this->runRerun(
            'check-fail-shared',
            [$plus],
            ['--jobs=3', '--no-progress', '--timeout=10', '--null-timeout=20', self::LEAVE_ALL_OUT],
            env: ['STRAIN_TRACE' => $trace],
        );

        self::assertSame(0, $code, $err);
        self::assertSame(3, substr_count($err, 'Moved to the fallback run: '), $err);
        self::assertStringContainsString('Moved to the fallback run: Fixture\\TestsRerun\\RerunTest::testAdd (fails its check without a mutant)', $err);
        // Fallback lines carry a class too, so not through traceOf().
        $lines = array_values(array_filter(
            array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($trace, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []),
            static fn (array $line): bool => $line['id'] === $plus,
        ));
        // Its first run timed out in a child of the warm process and waited for its re-run, which never ran there.
        self::assertSame([[1, 'timeout', true]], array_map(
            static fn (array $line): array => [$line['attempt'], $line['state'], $line['queued']],
            array_values(array_filter($lines, static fn (array $line): bool => $line['kind'] === 'shared')),
        ));
        $fallback = array_values(array_filter($lines, static fn (array $line): bool => $line['kind'] === 'fallback'));
        // (Its fallback run may time out once beside its siblings and run again alone.)
        self::assertNotSame([], $fallback);
        self::assertSame('killed', end($fallback)['state']);
        self::assertSame('killed', $this->results()[$plus]);
    }

    public function testInterruptDuringARerunLeavesNoChildrenBehind(): void
    {
        if (!is_dir('/proc/self')) {
            self::markTestSkipped('needs /proc to watch the children');
        }

        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        $config = 'phpunit.rerun.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        $dir = $this->cache . '/rerun';
        mkdir($dir);

        // The default limit: its alarm leaves the looping re-run 2 s to be interrupted, also on a loaded host.
        $process = proc_open(
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', self::root() . '/bin/strain-worker', 'mutate',
                self::root() . '/tests/fixtures/project', $config, $this->cache . '/cache', '--jobs=3', '--no-progress'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv() + $this->rerunEnv($dir, 'always', [$plus]),
        );
        self::assertIsResource($process);
        $worker = proc_get_status($process)['pid'];
        $until = microtime(true) + 30.0;
        while (glob($dir . '/rerun.*') === [] && proc_get_status($process)['running'] && microtime(true) < $until) {
            usleep(5000);
        }
        $reruns = glob($dir . '/rerun.*') ?: [];
        self::assertCount(1, $reruns);
        posix_kill($worker, SIGTERM);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        self::assertSame(2, proc_close($process), $err);

        self::assertStringContainsString('Interrupted by signal ' . SIGTERM, $err);
        self::assertDirectoryDoesNotExist('/proc/' . substr((string) strrchr($reruns[0], '.'), 1));
        self::assertSame([], self::processesMentioning($this->cache));
        self::assertFileDoesNotExist($this->cache . '/cache/results.json');
    }

    public function testRerunsHappenWithoutTheWarmUpToo(): void
    {
        [$plus, $greater] = [$this->mutantOn('return $a + $b;', 'Plus'), $this->mutantOn('if ($a > $b) {', 'GreaterThan')];
        [$code, $err, $dir] = $this->runRerun('once', [$plus, $greater], ['--jobs=4', '--no-progress', '--timeout=1', '--no-warm']);

        self::assertSame(0, $code, $err);
        $results = $this->results();
        self::assertSame('killed', $results[$plus]);
        self::assertSame('escaped', $results[$greater]);
        self::assertSame(2, self::runsOf($dir, $plus));
        self::assertSame(2, self::runsOf($dir, $greater));
    }

    /** STRAIN_TRACE: a timed-out first attempt and its re-run each leave one line, written by the parent. */
    public function testTraceRecordsATimeoutAndItsRerun(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        $trace = $this->cache . '/trace.jsonl';
        [$code, $err] = $this->runRerun('once', [$plus], ['--jobs=4', '--no-progress', '--timeout=1'], env: ['STRAIN_TRACE' => $trace]);

        self::assertSame(0, $code, $err);
        self::assertSame('killed', $this->results()[$plus]);
        $lines = self::traceOf($trace, $plus);
        self::assertCount(2, $lines);
        [$first, $second] = $lines;
        self::assertSame([1, 'timeout', 'alarm', true], [$first['attempt'], $first['state'], $first['endedBy'], $first['queued']]);
        // The alarm comes at the limit rounded up to a whole second, inside the time from spawn to reap.
        self::assertGreaterThanOrEqual($first['limit'], $first['wall']);
        self::assertSame([2, 'killed', 'signal:' . SIGKILL, false, 0], [$second['attempt'], $second['state'], $second['endedBy'], $second['queued'], $second['alive']]);
        self::assertSame($first['limit'], $second['limit']);
    }

    public function testTraceRecordsBothTimeoutsOfAnEndlessLoop(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        $trace = $this->cache . '/trace.jsonl';
        [$code, $err] = $this->runRerun('always', [$plus], ['--jobs=4', '--no-progress', '--timeout=1'], env: ['STRAIN_TRACE' => $trace]);

        self::assertSame(0, $code, $err);
        $lines = self::traceOf($trace, $plus);
        self::assertSame([[1, 'timeout', true], [2, 'timeout', false]], array_map(
            static fn (array $line): array => [$line['attempt'], $line['state'], $line['queued']],
            $lines,
        ));
        self::assertSame(0, $lines[1]['alive']);
    }

    public function testTraceRecordsATimeoutThatIsNotRerun(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        $slower = static function (array $recording): array {
            $recording['tests']['Fixture\TestsRerun\RerunTest::testAdd']['ms'] = 20000.0;

            return $recording;
        };
        $trace = $this->cache . '/trace.jsonl';
        [$code, $err] = $this->runRerun('always', [$plus], ['--jobs=4', '--no-progress', '--timeout=1'], $slower, ['STRAIN_TRACE' => $trace]);

        self::assertSame(0, $code, $err);
        $lines = self::traceOf($trace, $plus);
        self::assertCount(1, $lines);
        self::assertSame([1, 'timeout', false], [$lines[0]['attempt'], $lines[0]['state'], $lines[0]['queued']]);
        self::assertGreaterThanOrEqual($lines[0]['limit'], $lines[0]['recorded']);
    }

    /** A child that ended with a verdict after its limit (before its whole-second alarm) leaves a line too. */
    public function testTraceRecordsAVerdictPastTheLimit(): void
    {
        $config = 'phpunit.cross-class.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        $trace = $this->cache . '/trace.jsonl';

        // ADepTest::testSlow sleeps 0.3 s, the limit is 0.2 s and the alarm comes at 1 s.
        $results = $this->mutate(['--timeout=0.2'], ['STRAIN_TRACE' => $trace], $config);

        $lines = self::traceOf($trace);
        self::assertNotSame([], $lines);
        foreach ($lines as $line) {
            self::assertSame(1, $line['attempt']);
            self::assertSame($results[$line['id']], $line['state']);
            self::assertNotSame('timeout', $line['state']);
            self::assertFalse($line['queued']);
            self::assertGreaterThan($line['limit'], $line['wall']);
        }
    }

    public function testTraceThatCannotBeWrittenChangesNothing(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        // A directory cannot be appended to.
        [$code, $err, $dir] = $this->runRerun('once', [$plus], ['--jobs=4', '--no-progress', '--timeout=1'], env: ['STRAIN_TRACE' => $this->cache]);

        self::assertSame(0, $code, $err);
        self::assertSame('', $err);
        self::assertSame('killed', $this->results()[$plus]);
        self::assertSame(2, self::runsOf($dir, $plus));
    }

    public function testWithoutStrainTraceNoTraceIsWritten(): void
    {
        $plus = $this->mutantOn('return $a + $b;', 'Plus');
        self::assertFalse(getenv('STRAIN_TRACE'));
        [$code, $err, $dir] = $this->runRerun('once', [$plus], ['--jobs=4', '--no-progress', '--timeout=1']);

        self::assertSame(0, $code, $err);
        self::assertSame(2, self::runsOf($dir, $plus));
        self::assertSame(['cache', 'rerun', 'settings.json', 'sources.txt'], array_values(array_diff((array) scandir($this->cache), ['.', '..'])));
    }

    /**
     * A test skipped when it runs again after the warm-up would leave its mutants escaped: it moves to the fallback run,
     * where each process runs it once, and the mutants get the states of the cold run.
     */
    public function testSharedCheckSkippingATestMovesItToTheFallbackRun(): void
    {
        $config = 'phpunit.warm-skip.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        [$code, $out, $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--timeout=10'], config: $config);

        self::assertSame(0, $code, $err);
        self::assertSame('', $out);
        self::assertSame("Moved to the fallback run: Fixture\\TestsWarmSkip\\WarmSkipTest::testAddOnce (skipped when run again after the warm-up)\n", $err);
        $moved = $this->results();
        self::assertSame('killed', $moved[$this->mutantOn('return $a + $b;', 'Plus')]);

        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        self::assertSame($this->mutate(['--no-warm', '--timeout=10'], config: $config), $moved);
    }

    /** Only the parent's kill at the hard deadline and the child's own alarm make a timeout. */
    public function testChildEndedBySigkillNotFromTheParentIsAnError(): void
    {
        $results = $this->mutate([], ['FIXTURE_KILL_CHILDREN' => '1']);

        self::assertSame('error', $results[$this->mutantOn('if ($stop) {', 'IfNegation')]);
        self::assertSame('killed', $results[$this->mutantOn('return $a + $b;', 'Plus')]);
    }

    public function testAlarmLeftByTheWarmUpDoesNotEndTheParent(): void
    {
        $normal = $this->mutate(['--timeout=1']);
        $alarmed = $this->mutate(['--timeout=1'], ['FIXTURE_LEAVE_ALARM' => '1']);

        self::assertSame($normal, $alarmed);
    }

    public function testSigchldIgnoredByTheWarmUpDoesNotChangeResults(): void
    {
        $normal = $this->mutate(['--timeout=1']);
        $started = hrtime(true);
        $ignored = $this->mutate(['--timeout=1'], ['FIXTURE_IGNORE_SIGCHLD' => '1']);

        self::assertSame($normal, $ignored);
        self::assertSame('timeout', $ignored[$this->mutantOn('$n -= 1;', 'MinusEqual')]);
        self::assertLessThan(10.0, (hrtime(true) - $started) / 1e9);
    }

    public function testThrowingResultCallbackLeavesNoChildrenBehind(): void
    {
        if (!is_dir('/proc/self')) {
            self::markTestSkipped('needs /proc to watch the children');
        }

        // The three looping mutants go first, so they are still running when the first quick one reports.
        $looping = [
            $this->mutantOn('$n -= 1;', 'MinusEqual'),
            $this->mutantOn('$n -= 1;', 'Assignment'),
            $this->mutantOn('$n -= 1;', 'DecrementInteger'),
        ];
        $root = self::root();
        $project = $root . '/tests/fixtures/project';
        $script = $this->cache . '/throwing.php';
        file_put_contents($script, sprintf(
            <<<'PHP'
                <?php
                declare(strict_types=1);
                [$project, $cache, $looping] = [%s, %s, %s];
                require $project . '/vendor/autoload.php';
                require %s;
                $manifest = json_decode(file_get_contents($cache . '/manifest.json'), true);
                $map = [];
                foreach ($manifest['files'] as $source => $variants) {
                    $map[realpath($source)] = $variants['mutate'];
                }
                \Strain\Runtime\SourceInterceptor::enable($map);
                $recording = json_decode(file_get_contents($cache . '/recording.json'), true);
                $toRun = \Strain\Runtime\MutationPlan::build($manifest['mutants'], $recording, false, 10.0)['toRun'];
                usort($toRun, static fn (array $a, array $b): int => (int) !in_array($a['id'], $looping, true) <=> (int) !in_array($b['id'], $looping, true));
                $runner = new \Strain\Runtime\ForkRunner(\Strain\Runtime\PhpUnitAdapter::boot($project . '/phpunit.mutate.xml'), 4, false);
                $started = hrtime(true);
                try {
                    $runner->run($toRun, static function (): void { throw new \RuntimeException('report failed'); });
                    $caught = null;
                } catch (\RuntimeException $e) {
                    $caught = $e->getMessage();
                }
                $children = array_filter(glob('/proc/[0-9]*/stat'), static fn (string $f): bool => preg_match('/\) \S (\d+)/', (string) @file_get_contents($f), $m) === 1 && (int) $m[1] === getmypid());
                fwrite(STDOUT, json_encode(['caught' => $caught, 'children' => count($children), 'seconds' => (hrtime(true) - $started) / 1e9]));
                PHP,
            var_export($project, true),
            var_export($this->cache . '/cache', true),
            var_export($looping, true),
            var_export($root . '/src/Runtime/autoload.php', true),
        ));

        [$code, $out, $err] = self::php([$script], ['-d', 'opcache.enable_cli=0'], null, $project);
        self::assertSame(0, $code, "$out\n$err");
        $result = json_decode($out, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('report failed', $result['caught']);
        self::assertSame(0, $result['children']);
        // The looping children were killed, not waited for until their 1 s alarm.
        self::assertLessThan(0.9, $result['seconds']);
    }

    public function testRuntimeUsesNoSignalWaitMissingOnMacos(): void
    {
        foreach (glob(self::root() . '/src/Runtime/*.php') as $file) {
            self::assertDoesNotMatchRegularExpression(
                '/\bpcntl_sig(timedwait|waitinfo)\s*\(/',
                (string) file_get_contents($file),
                basename($file),
            );
        }
    }

    /**
     * A PHPUnit the runtime does not support ends both modes with exit 3 and writes nothing: another major (here 9.6,
     * whose Version has no majorVersionNumber()), or a 10.x or 13.x below the minimum minor.
     */
    public function testUnsupportedPhpunitVersionExitsWithCode3InBothModes(): void
    {
        // A cache with no recording for the record mode; the one setUp() recorded for the mutate mode.
        $recordCache = $this->cache . '/record-cache';
        mkdir($recordCache);
        copy($this->cache . '/cache/manifest.json', $recordCache . '/manifest.json');

        foreach (['9.6.0', '10.4.2', '13.4.3'] as $version) {
            $project = $this->cache . '/phpunit-' . $version;
            mkdir($project . '/vendor', recursive: true);
            file_put_contents($project . '/phpunit.xml', '<phpunit/>');
            file_put_contents($project . '/vendor/autoload.php', sprintf(<<<'PHP'
                <?php
                namespace PHPUnit\Runner;
                final class Version
                {
                    public static function id(): string { return '%1$s'; }
                    public static function getVersionString(): string { return 'PHPUnit %1$s by Sebastian Bergmann and contributors.'; }
                }
                PHP, $version));

            foreach ([['record', $recordCache, 'recording.json'], ['mutate', $this->cache . '/cache', 'results.json']] as [$mode, $cache, $output]) {
                $options = $mode === 'mutate' ? ['--jobs=2', '--no-progress'] : [];
                [$code, $out, $err] = self::php(
                    [self::root() . '/bin/strain-worker', $mode, $project, 'phpunit.xml', $cache, ...$options],
                    ['-d', 'opcache.enable_cli=0'],
                );

                self::assertSame(3, $code, "$version $mode:\n$out\n$err");
                self::assertStringContainsString("PHPUnit $version is not supported; php-strain supports PHPUnit 10.5, 11.5, 12, 13.5.", $err, "$version $mode");
                self::assertFileDoesNotExist($cache . '/' . $output, "$version $mode");
            }
        }
    }

    public function testOptionsWithoutTheirValueOrWithAnUnexpectedValueExitWithCode2(): void
    {
        foreach (['--jobs', '--timeout', '--jobs=', '--no-warm=1', '--precise=yes', '--warm-max-test', '--warm-max-test=', '--warm-max-test=0', '--warm-max-test=-1', '--warm-max-test=fast', '--null-timeout', '--null-timeout=0', '--null-timeout=x'] as $option) {
            [$code, , $err] = $this->worker(['mutate', '--no-progress', $option]);

            self::assertSame(2, $code, $option);
            self::assertStringContainsString('Usage', $err, $option);
        }
    }

    public function testMissingRecordingExitsWithCode2(): void
    {
        unlink($this->cache . '/cache/recording.json');
        [$code, , $err] = $this->worker(['mutate', '--jobs=1']);

        self::assertSame(2, $code);
        self::assertStringContainsString('recording.json', $err);
    }

    public function testUnknownOptionExitsWithCode2(): void
    {
        [$code, , $err] = $this->worker(['mutate', '--jobs=1', '--bogus']);

        self::assertSame(2, $code);
        self::assertStringContainsString('Usage', $err);
    }

    public function testProgressPrintsOneCharacterPerExecutedMutant(): void
    {
        [$code, $out, $err] = $this->worker(['mutate', '--jobs=2', '--timeout=1']);

        self::assertSame(0, $code, $err);
        self::assertSame('', $out);
        $plan = MutationPlan::build($this->mutants, $this->recording(), false, 10.0);
        self::assertMatchesRegularExpression('/^[.MTE]{' . count($plan['toRun']) . '}\n$/', $err);
    }

    /**
     * Tests that write to STDERR and STDOUT through PHP's constants (phpunit.std-streams.xml) get the states they get
     * without the writes (FIXTURE_QUIET=1), warm and cold: a child keeps the standard streams the worker got. bin/strain
     * starts the worker with them on /dev/null, so nothing reaches the tool's output, which holds the progress only.
     */
    public function testTestsWritingToTheStandardStreamsGetTheirTrueStates(): void
    {
        $config = 'phpunit.std-streams.xml';
        $truth = $this->statesOf($config, ['FIXTURE_QUIET' => '1']);
        self::assertSame('killed', $truth[$this->mutantOn('return $a + $b;', 'Plus')]);
        self::assertSame('escaped', $truth[$this->mutantOn('if ($a > $b) {', 'GreaterThan')]);
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");

        foreach ([[], ['--no-warm']] as $options) {
            [$code, $out, $err] = $this->worker(['mutate', '--jobs=2', '--timeout=5', ...$options], config: $config);

            $label = $options === [] ? 'warm' : '--no-warm';
            self::assertSame(0, $code, "$label:
$err");
            self::assertSame('', $out);
            self::assertMatchesRegularExpression('/^[.M]+\n\z/', $err, $label);
            self::assertSame($truth, $this->results(), $label);
        }
    }

    /**
     * A test that reads error_log (phpunit.error-log.xml) sees what PHPUnit's own run sees, PHP's configured value, in
     * the recording run and in the mutation run, warm and cold, whatever the configuration, so its mutants get their
     * true states (those of the same tests in phpunit.std-streams.xml).
     */
    public function testTheErrorLogSettingIsTheProjectsOwnInEveryMode(): void
    {
        $truth = $this->statesOf('phpunit.std-streams.xml', ['FIXTURE_QUIET' => '1']);
        $config = 'phpunit.error-log.xml';
        foreach ([...self::PHP_OUTPUT_INI, 'error_log set' => ['log_errors' => '1', 'error_log' => $this->cache . '/php.log']] as $name => $ini) {
            [$code, $out, $err] = $this->worker(['record'], config: $config, ini: $ini);
            self::assertSame(0, $code, "$name: record failed:\n$out\n$err");

            foreach ([[], ['--no-warm']] as $options) {
                $label = $name . ($options === [] ? ', warm' : ', --no-warm');
                [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--timeout=5', ...$options], config: $config, ini: $ini);

                self::assertSame(0, $code, "$label:\n$err");
                self::assertSame('', $err, $label);
                self::assertSame($truth, $this->results(), $label);
            }
        }
    }

    /**
     * A fatal error or exit() that ends the parent (here in the warm-up, which the recording run passed) is named on the
     * worker's report, as the record mode names one, whatever PHP's own display and log of errors are set to: PHP's own
     * message goes where the worker's standard streams go, /dev/null under bin/strain.
     */
    public function testAnEarlyEndOfTheParentIsNamedOnEveryConfiguration(): void
    {
        $config = 'phpunit.php-output.xml';
        $prefix = 'Mutation run failed: the PHP process ended before the run was complete (exit() or a fatal error in the'
            . ' bootstrap, a test or the code it runs).';
        foreach (self::PHP_OUTPUT_INI as $name => $ini) {
            [$code, $out, $err] = $this->worker(['record'], config: $config, ini: $ini);
            self::assertSame(0, $code, "$name: record failed:\n$out\n$err");

            [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress'], ['FIXTURE_PHP_OUTPUT_END' => 'fatal'], $config, $ini);
            self::assertSame(2, $code, "$name:\n$err");
            self::assertMatchesRegularExpression(
                '~^' . preg_quote($prefix, '~') . ' Fatal error: Allowed memory size of 33554432 bytes exhausted'
                    . ' \(tried to allocate \d+ bytes\) in \S+/tests-php-output/PhpOutputTest\.php on line \d+\.'
                    . ' The workers run with the memory_limit of PHP\'s ini files: php -d memory_limit=\S+ vendor/bin/strain does'
                    . ' not reach them\. Raise it in an ini file, for example memory_limit=512M in a file of a directory'
                    . ' added with PHP_INI_SCAN_DIR=:/that/directory \(see "PHP settings of fallback processes" in the README\)\.\n\z~',
                $err,
                $name,
            );

            [$code, , $err] = $this->worker(['mutate', '--jobs=2'], ['FIXTURE_PHP_OUTPUT_END' => 'exit'], $config, $ini);
            self::assertSame(2, $code, "$name:\n$err");
            self::assertSame($prefix . "\n", $err, $name);
        }
    }

    /**
     * Run directly, without --report-fd, the worker reports on its stderr, and a child keeps the worker's standard
     * streams: what the tests write there in the children is visible (a development aid; bin/strain gives the worker
     * /dev/null). The states are the same.
     */
    public function testWithoutAReportDescriptorTheWorkerReportsOnStderr(): void
    {
        $config = 'phpunit.std-streams.xml';
        $truth = $this->statesOf($config, ['FIXTURE_QUIET' => '1']);
        [$code, $out, $err] = $this->worker(['mutate', '--jobs=1', '--timeout=5', '--no-warm'], config: $config, direct: true);

        self::assertSame(0, $code, $err);
        self::assertSame($truth, $this->results());
        self::assertStringContainsString('fixture: STDOUT in test add', $out);
        self::assertStringContainsString('fixture: STDERR in test add', $err);
        self::assertMatchesRegularExpression('/[.M]\n\z/', $err);

        [$code, , $err] = $this->worker(['mutate', '--jobs=1', '--report-fd=x'], direct: true);
        self::assertSame(2, $code);
        self::assertStringContainsString('Usage', $err);
    }

    /**
     * Records $config and runs the mutate mode over it (warm, two jobs), both with $env.
     *
     * @param array<string, string> $env
     * @return array<int, string>
     */
    private function statesOf(string $config, array $env): array
    {
        [$code, $out, $err] = $this->worker(['record'], $env, $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        [$code, , $err] = $this->worker(['mutate', '--jobs=2', '--no-progress', '--timeout=5'], $env, $config);
        self::assertSame(0, $code, "mutate failed:\n$err");

        return $this->results();
    }

    /** Compiles the fixture source $source (in src/) in place of what setUp() compiled. */
    private function compile(string $source): void
    {
        $root = self::root();
        $this->removeDir($this->cache . '/cache');
        file_put_contents($this->cache . '/sources.txt', $root . '/tests/fixtures/project/src/' . $source . "\n");
        [$code, $out, $err] = self::php([
            $root . '/bin/strain-compile', $this->cache . '/cache', $this->cache . '/sources.txt', $this->cache . '/settings.json',
        ]);
        self::assertSame(0, $code, "compile failed:\n$out\n$err");
        $this->mutants = json_decode((string) file_get_contents($this->cache . '/cache/manifest.json'), true)['mutants'];
    }

    /**
     * Runs the mutate mode with four jobs and a limit of 1 s (the worker's own default is 10 s), so that each looping
     * mutant of the main fixture costs a 1 s alarm, twice; a --timeout in $options replaces it (the last one counts).
     *
     * @param list<string> $options
     * @param array<string, string> $env
     * @return array<int, string>
     */
    private function mutate(array $options = [], array $env = [], string $config = self::CONFIG): array
    {
        [$code, $out, $err] = $this->worker(['mutate', '--jobs=4', '--no-progress', '--timeout=1', ...$options], $env, $config);
        self::assertSame(0, $code, "mutate failed:\n$out\n$err");
        self::assertSame('', $out);

        return $this->results();
    }

    /**
     * Records the null-check fixture and runs the mutate mode over it with progress, its run with no mutant
     * active acting by $mode (see NullCheckTest).
     *
     * @param list<string> $options
     * @return array{int, string, string, int} exit code, stderr, marker directory, number of mutants to run
     */
    private function runNullCheck(string $mode, array $options): array
    {
        $config = 'phpunit.null-check.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        $count = count(MutationPlan::build($this->mutants, $this->recording(), false, 10.0)['toRun']);
        self::assertGreaterThan(2, $count);

        $dir = $this->cache . '/null-check';
        mkdir($dir);
        [$code, $out, $err] = $this->worker(['mutate', ...$options], [
            'FIXTURE_NULL_DIR' => $dir,
            'FIXTURE_NULL_MODE' => $mode,
            'FIXTURE_NULL_MUTANTS' => (string) $count,
            'FIXTURE_HARNESS_PID' => (string) getmypid(),
        ], $config);
        self::assertSame('', $out);

        return [$code, $err, $dir, $count];
    }

    /**
     * Records the re-run fixture (its recording changed by $editRecording, when given) and runs the mutate mode
     * over it, the listed mutants acting by $mode (see RerunTest).
     *
     * @param list<int> $ids
     * @param list<string> $options
     * @param (callable(array<string, mixed>): array<string, mixed>)|null $editRecording
     * @param array<string, string> $env added to the worker's environment
     * @return array{int, string, string, int} exit code, stderr, marker directory, number of mutants to run
     */
    private function runRerun(string $mode, array $ids, array $options, ?callable $editRecording = null, array $env = []): array
    {
        $config = 'phpunit.rerun.xml';
        [$code, $out, $err] = $this->worker(['record'], config: $config);
        self::assertSame(0, $code, "record failed:\n$out\n$err");
        if ($editRecording !== null) {
            file_put_contents($this->cache . '/cache/recording.json', json_encode($editRecording($this->recording()), JSON_THROW_ON_ERROR));
        }

        $dir = $this->cache . '/rerun';
        mkdir($dir);
        [$code, $out, $err] = $this->worker(['mutate', ...$options], $env + $this->rerunEnv($dir, $mode, $ids), $config);
        self::assertSame('', $out);

        return [$code, $err, $dir, count(MutationPlan::build($this->mutants, $this->recording(), false, 10.0)['toRun'])];
    }

    /**
     * @param list<int> $ids
     * @return array<string, string>
     */
    private function rerunEnv(string $dir, string $mode, array $ids): array
    {
        return [
            'FIXTURE_RERUN_DIR' => $dir,
            'FIXTURE_RERUN_MODE' => $mode,
            'FIXTURE_RERUN_IDS' => implode(',', $ids),
            'FIXTURE_RERUN_MUTANTS' => (string) count(MutationPlan::build($this->mutants, $this->recording(), false, 10.0)['toRun']),
            'FIXTURE_HARNESS_PID' => (string) getmypid(),
        ];
    }

    /**
     * The lines of a STRAIN_TRACE file (of mutant $id only, when given), each checked for its fields and their types.
     *
     * @return list<array<string, mixed>>
     */
    private static function traceOf(string $file, ?int $id = null): array
    {
        self::assertFileExists($file);
        $lines = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $text) {
            $line = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
            $keys = ['id', 'kind', 'attempt', 'state', 'limit', 'recorded', 'wall', 'cpu', 'maxrss', 'endedBy', 'queued', 'alive'];
            self::assertSame(array_key_exists('recorded', $line) ? $keys : array_values(array_diff($keys, ['recorded'])), array_keys($line), $text);
            self::assertIsInt($line['id']);
            // No fallback tests here.
            self::assertSame('shared', $line['kind'], $text);
            self::assertContains($line['attempt'], [1, 2]);
            self::assertContains($line['state'], ['killed', 'escaped', 'timeout', 'error']);
            foreach (['limit', 'wall', 'cpu'] as $seconds) {
                self::assertTrue(is_float($line[$seconds]) || is_int($line[$seconds]), $text);
                self::assertGreaterThanOrEqual(0, $line[$seconds], $text);
            }
            self::assertIsInt($line['maxrss']);
            self::assertGreaterThan(0, $line['maxrss']);
            self::assertMatchesRegularExpression('/^(alarm|deadline|exit|signal:\d+)$/', $line['endedBy']);
            self::assertIsBool($line['queued']);
            self::assertIsInt($line['alive']);
            self::assertGreaterThanOrEqual(0, $line['alive']);
            if ($id === null || $line['id'] === $id) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /** How many times the mutant's child started its tests (see RerunTest). */
    private static function runsOf(string $dir, int $id): int
    {
        return count(@file("$dir/runs.$id") ?: []);
    }

    /**
     * @param list<string>|false $files
     * @return list<string> the distinct contents, sorted
     */
    private static function contentsOf(array|false $files): array
    {
        $contents = array_values(array_unique(array_map(static fn (string $file): string => (string) file_get_contents($file), $files ?: [])));
        sort($contents);

        return $contents;
    }

    /**
     * The runs of OrderLogTest a log holds, one per process in the order they wrote (the processes ran one after
     * another): test => the number it drew.
     *
     * @return list<array<string, int>>
     */
    private static function runsLogged(string $log): array
    {
        $runs = [];
        $pid = null;
        foreach (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$linePid, $test, $number] = explode(' ', $line);
            if ($linePid !== $pid) {
                $runs[] = [];
                $pid = $linePid;
            }
            $runs[count($runs) - 1][$test] = (int) $number;
        }

        return $runs;
    }

    /**
     * The lines the fixture extension Fixture\Extension\StartedGate appended to $log, each as [what, pid].
     *
     * @return list<array{string, int}>
     */
    private static function extensionLog(string $log): array
    {
        self::assertFileExists($log);
        $lines = [];
        foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            self::assertMatchesRegularExpression('/^.+ \d+$/', $line);
            $at = (int) strrpos($line, ' ');
            $lines[] = [substr($line, 0, $at), (int) substr($line, $at + 1)];
        }
        self::assertNotSame([], $lines);

        return $lines;
    }

    private static function waitForTheNextSecond(): void
    {
        $second = time();
        while (time() === $second) {
            usleep(10_000);
        }
    }

    /** @return array<int, string> */
    private function results(): array
    {
        $results = json_decode((string) file_get_contents($this->cache . '/cache/results.json'), true, flags: JSON_THROW_ON_ERROR);
        $keys = array_map('intval', array_keys($results));

        return array_combine($keys, array_values($results));
    }

    /** @return array<string, mixed> */
    private function recording(): array
    {
        return json_decode((string) file_get_contents($this->cache . '/cache/recording.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Starts the worker; the mutate mode as bin/strain starts it, with its standard streams on /dev/null and its report
     * on a descriptor of its own (--report-fd=3), unless $direct. Stdout is then always empty and stderr is the report.
     *
     * @param list<string> $args mode followed by options
     * @param array<string, string> $env added to the inherited environment
     * @param string $config the fixture project's phpunit configuration
     * @param array<string, string> $ini PHP settings the worker is started with (-d name=value)
     * @param bool $direct start the mutate mode with this process's pipes for stdout and stderr and no --report-fd
     * @return array{int, string, string}
     */
    private function worker(array $args, array $env = [], string $config = self::CONFIG, array $ini = [], bool $direct = false): array
    {
        $mode = array_shift($args);
        $phpArgs = ['-d', 'opcache.enable_cli=0'];
        foreach ($ini as $name => $value) {
            array_push($phpArgs, '-d', "$name=$value");
        }
        $command = [self::root() . '/bin/strain-worker', $mode, self::root() . '/tests/fixtures/project', $config, $this->cache . '/cache', ...$args];
        $env = $env === [] ? null : getenv() + $env;
        if ($mode !== 'mutate' || $direct) {
            return self::php($command, $phpArgs, $env);
        }

        $process = proc_open(
            [PHP_BINARY, ...$phpArgs, ...$command, '--report-fd=3'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($process);
        $report = (string) stream_get_contents($pipes[3]);
        fclose($pipes[3]);

        return [proc_close($process), '', $report];
    }

    /** The number of the first line of the fixture source $source (in src/) that contains $needle. */
    private function lineOf(string $needle, string $source = 'Calc.php'): int
    {
        foreach (file(self::root() . '/tests/fixtures/project/src/' . $source) ?: [] as $i => $text) {
            if (str_contains($text, $needle)) {
                return $i + 1;
            }
        }
        self::fail("no line containing $needle");
    }

    private function mutantOn(string $needle, string $mutator, string $source = 'Calc.php'): int
    {
        $lines = file(self::root() . '/tests/fixtures/project/src/' . $source);
        foreach ($lines as $i => $text) {
            if (!str_contains($text, $needle)) {
                continue;
            }
            foreach ($this->mutants as $m) {
                if ($m['line'] === $i + 1 && $m['mutator'] === $mutator) {
                    return $m['id'];
                }
            }
        }
        self::fail("no $mutator mutant on a line containing $needle");
    }

    /**
     * Names of the fixture tests that left a marker in $dir from the warm-up (their parent is this
     * process) or from elsewhere (a child of the worker), sorted and without repeats.
     *
     * @return list<string>
     */
    private static function markedIn(string $dir, bool $warmUp): array
    {
        $names = [];
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $file) {
            [$name, , $parent] = explode('.', (string) $file);
            if (((int) $parent === getmypid()) === $warmUp) {
                $names[$name] = true;
            }
        }
        $names = array_keys($names);
        sort($names);

        return $names;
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

    /** @return list<int> pids of live processes whose command line contains $needle */
    private static function processesMentioning(string $needle): array
    {
        $pids = [];
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $cmdline = @file_get_contents($file);
            if ($cmdline !== false && str_contains($cmdline, $needle)) {
                $pids[] = (int) basename(dirname($file));
            }
        }

        return $pids;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param list<string> $args script and its arguments
     * @param list<string> $phpArgs
     * @param array<string, string>|null $env null = inherit
     * @param string|null $cwd working directory of the process
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private static function php(array $args, array $phpArgs = [], ?array $env = null, ?string $cwd = null): array
    {
        $process = proc_open([PHP_BINARY, ...$phpArgs, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
        self::assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), (string) $out, (string) $err];
    }

    private function removeDir(string $dir): void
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

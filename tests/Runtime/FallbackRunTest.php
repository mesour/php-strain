<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strain\Runtime\FallbackCommand;
use Strain\Runtime\FallbackJob;
use Strain\Runtime\FallbackResult;
use Strain\Tests\Support\FixturePhpunit;

/**
 * One fallback run: the project's own vendor/bin/phpunit over the compiled fixture sources, started with proc_open
 * from the command FallbackCommand builds in a stand-in for the worker (tests/fixtures/fallback-worker.php), and
 * read by FallbackResult. The suites of tests-isolation/ run their tests in processes PHPUnit starts itself.
 */
final class FallbackRunTest extends TestCase
{
    private const METHOD = 'Fixture\TestsIsolation\MethodIsolationTest';
    private const KLASS = 'Fixture\TestsIsolation\ClassIsolationTest';
    private const SUITE = 'Fixture\TestsIsolation\SuiteIsolationTest';

    private string $tmp = '';

    /** @var list<array<string, mixed>> */
    private array $mutants = [];

    private int $runs = 0;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/strain-fallback-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        self::removeDir($this->tmp);
    }

    /** @return iterable<string, array{string, array<string, list<string>|null>, list<string>}> config, selection, ids run */
    public static function selections(): iterable
    {
        yield 'RunInSeparateProcess' => [
            'phpunit.isolation-method.xml',
            [self::METHOD => [self::METHOD . '::testAddInItsOwnProcess']],
            [self::METHOD . '::testAddInItsOwnProcess'],
        ];
        yield 'RunTestsInSeparateProcesses, whole class' => [
            'phpunit.isolation-class.xml',
            [self::KLASS => null],
            [self::KLASS . '::testAdd', self::KLASS . '::testMax with data set #0', self::KLASS . '::testMax with data set "second is larger"'],
        ];
        yield 'processIsolation' => [
            'phpunit.isolation-suite.xml',
            [self::SUITE => [self::SUITE . '::testAdd']],
            [self::SUITE . '::testAdd'],
        ];
    }

    /** @param array<string, list<string>|null> $tests */
    #[DataProvider('selections')]
    public function testWithNoMutantTheSelectedTestsRunAndPass(string $config, array $tests, array $ran): void
    {
        $run = $this->fallback($this->job('mutate', 0, $config, $tests));

        self::assertSame('passed', $run['result']['outcome'], $run['diagnostics']);
        self::assertSame($ran, array_keys($run['result']['tests']));
        foreach ($run['result']['tests'] as $seconds) {
            self::assertIsFloat($seconds);
            self::assertGreaterThanOrEqual(0.0, $seconds);
        }
        // PHPUnit's own process and the child it started for the isolated test ran the prepend file.
        self::assertGreaterThanOrEqual(2, count(glob($run['outDir'] . '/started.*')), $run['diagnostics']);
    }

    /** @return iterable<string, array{string, string, string, string}> config, class, its isolated test of add(), of max() ('' = none) */
    public static function isolatedTests(): iterable
    {
        yield 'RunInSeparateProcess' => ['phpunit.isolation-method.xml', self::METHOD, 'testAddInItsOwnProcess', ''];
        yield 'RunTestsInSeparateProcesses' => ['phpunit.isolation-class.xml', self::KLASS, 'testAdd', 'testMax'];
        yield 'processIsolation' => ['phpunit.isolation-suite.xml', self::SUITE, 'testAdd', 'testMax'];
    }

    /** The mutant is active inside the child PHPUnit starts: the isolated test kills it there, or passes with it. */
    #[DataProvider('isolatedTests')]
    public function testAMutantTheIsolatedTestKillsFailsAndOneItDoesNotKillPasses(string $config, string $class, string $add, string $max): void
    {
        $killing = $this->fallback($this->job('mutate', $this->mutantOn('return $a + $b;', 'Plus'), $config, [$class => ["$class::$add"]]));
        self::assertSame('failed', $killing['result']['outcome'], $killing['diagnostics']);
        self::assertSame(["$class::$add"], array_keys($killing['result']['tests']));

        // MethodIsolationTest's test of max() is not isolated; GreaterThan escapes its isolated test of add() as well.
        $test = $max === '' ? $add : $max;
        $escaping = $this->fallback($this->job('mutate', $this->mutantOn('if ($a > $b) {', 'GreaterThan'), $config, [$class => ["$class::$test"]]));
        self::assertSame('passed', $escaping['result']['outcome'], $escaping['diagnostics']);
    }

    public function testRecordModeCollectsTheHitsOfTheIsolatedTest(): void
    {
        $run = $this->fallback($this->job('record', 0, 'phpunit.isolation-method.xml', [self::METHOD => [self::METHOD . '::testAddInItsOwnProcess']]));

        self::assertSame('passed', $run['result']['outcome'], $run['diagnostics']);
        $hits = $run['result']['hits'];
        self::assertSame(array_values(array_unique($hits)), $hits);
        // add() runs only in the child; boot() in the bootstrap of both processes.
        self::assertContains($this->mutantOn('return $a + $b;', 'Plus'), $hits);
        self::assertContains($this->mutantOn('if ($n < 0) {', 'LessThan'), $hits);
        // max() and unused() are not reached, Calc is not touched at all.
        foreach ($this->mutants as $mutant) {
            if (str_ends_with($mutant['file'], '/Calc.php') || in_array($mutant['line'], [self::lineOf('if ($a > $b) {'), self::lineOf('return $a - 1;')], true)) {
                self::assertNotContains($mutant['id'], $hits);
            }
        }
        self::assertGreaterThanOrEqual(2, count(glob($run['outDir'] . '/hits.*.json')), $run['diagnostics']);
    }

    public function testRecordModeCollectsNoHitsOfMutantsWhoseCodeIsNotReached(): void
    {
        $run = $this->fallback($this->job('record', 0, 'phpunit.isolation-class.xml', [self::KLASS => [self::KLASS . '::testMax']]));

        self::assertSame('passed', $run['result']['outcome'], $run['diagnostics']);
        self::assertContains($this->mutantOn('if ($a > $b) {', 'GreaterThan'), $run['result']['hits']);
        self::assertNotContains($this->mutantOn('return $a + $b;', 'Plus'), $run['result']['hits']);
        self::assertNotContains($this->mutantOn('return $a + $b;', 'Plus', 'src/Calc.php'), $run['result']['hits']);
    }

    /** Review focus 1: PHPUnit runs nothing for a filter naming a test that does not exist (exit 0 on 10 and 11, 1 on 12 and 13). */
    public function testASelectedTestThatDidNotRunIsAToolError(): void
    {
        $missing = self::METHOD . '::testDoesNotExist';
        $run = $this->fallback($this->job('mutate', 0, 'phpunit.isolation-method.xml', [self::METHOD => [$missing]]));

        self::assertSame('tool-error', $run['result']['outcome'], $run['diagnostics']);
        self::assertStringContainsString('selected tests did not run', $run['result']['message']);
        self::assertStringContainsString($missing, $run['result']['message']);

        $run = $this->fallback($this->job('mutate', 0, 'phpunit.isolation-method.xml', [
            self::METHOD => [self::METHOD . '::testAddInItsOwnProcess', $missing],
        ]));
        self::assertSame('tool-error', $run['result']['outcome'], $run['diagnostics']);
        self::assertStringContainsString($missing, $run['result']['message']);
    }

    /** Review focus 2: the mutant made PHPUnit fail before it ran a test, which is the mutant's doing. */
    public function testAMutantThatMakesTheBootstrapThrowFails(): void
    {
        $run = $this->fallback($this->job('mutate', $this->mutantOn('if ($n < 0) {', 'LessThanNegotiation'), 'phpunit.isolation-method.xml', [
            self::METHOD => [self::METHOD . '::testAddInItsOwnProcess'],
        ]));

        self::assertSame('failed', $run['result']['outcome'], $run['diagnostics']);
    }

    /** @return iterable<string, array{string}> */
    public static function beforeClassTests(): iterable
    {
        yield 'RunTestsInSeparateProcesses' => ['Fixture\TestsIsolation\BeforeClassIsolatedTest'];
        yield 'no isolation' => ['Fixture\TestsIsolation\BeforeClassTest'];
    }

    /**
     * A mutant that makes setUpBeforeClass() throw kills the class's tests, which PHPUnit then never runs: the JUnit
     * log has the class's <testsuite> and no <testcase> of it.
     */
    #[DataProvider('beforeClassTests')]
    public function testAMutantThatMakesSetUpBeforeClassThrowFails(string $class): void
    {
        $config = 'phpunit.isolation-before-class.xml';
        foreach ([[$class => ["$class::testAdd"]], [$class => null]] as $tests) {
            $run = $this->fallback($this->job('mutate', 0, $config, $tests));
            self::assertSame('passed', $run['result']['outcome'], $run['diagnostics']);

            $run = $this->fallback($this->job('mutate', $this->mutantOn('if ($n > 9) {', 'GreaterThanNegotiation'), $config, $tests));
            self::assertSame('failed', $run['result']['outcome'], $run['diagnostics']);
        }
    }

    /** Review focus 2: without the compiled sources the run decides nothing; PHPUnit does not even start. */
    public function testAnUnreadableMapFileIsAToolError(): void
    {
        $job = $this->job('mutate', 0, 'phpunit.isolation-method.xml', [self::METHOD => [self::METHOD . '::testAddInItsOwnProcess']]);
        $job['mapFile'] = $this->tmp . '/missing-manifest.json';
        $run = $this->fallback($job);

        self::assertSame('tool-error', $run['result']['outcome'], $run['diagnostics']);
        self::assertStringContainsString($this->tmp . '/missing-manifest.json', $run['result']['message']);
        self::assertSame([], glob($run['outDir'] . '/started.*'));
        self::assertFileDoesNotExist($run['outDir'] . '/junit.xml');
    }

    /** Review focus 2: a run the prepend file did not reach ran the original sources, whatever PHPUnit's exit code says. */
    public function testARunWithoutTheMarkerOfThePrependFileIsAToolError(): void
    {
        $unset = static function (array $env): array {
            unset($env['STRAIN_FALLBACK_JOB']);

            return $env;
        };
        $job = $this->job('mutate', $this->mutantOn('return $a + $b;', 'Plus'), 'phpunit.isolation-method.xml', [
            self::METHOD => [self::METHOD . '::testAddInItsOwnProcess'],
        ]);
        // The original add() passes: PHPUnit exits 0.
        $run = $this->fallback($job, editEnv: $unset);
        self::assertSame(0, $run['exit'], $run['diagnostics']);
        self::assertSame('tool-error', $run['result']['outcome'], $run['diagnostics']);
        self::assertStringContainsString('prepend file', $run['result']['message']);

        // A configuration that does not exist: PHPUnit exits non-zero.
        $job['phpunitXml'] = $this->tmp . '/missing.xml';
        $run = $this->fallback($job, editEnv: $unset);
        self::assertNotSame(0, $run['exit'], $run['diagnostics']);
        self::assertSame('tool-error', $run['result']['outcome'], $run['diagnostics']);
        self::assertStringContainsString('prepend file', $run['result']['message']);
    }

    /**
     * Review focus 5: the worker's PHP_INI_SCAN_DIR (here the compiled-in directory and one more) keeps applying in the
     * fallback processes, and an auto_prepend_file it sets still runs there, after the tool's.
     */
    public function testTheIniDirectoriesAndThePrependFileOfTheWorkerApplyInEveryFallbackProcess(): void
    {
        $existing = $this->tmp . '/project-ini';
        mkdir($existing);
        file_put_contents($existing . '/project.ini', "memory_limit=77M\nauto_prepend_file=" . self::project() . "/tests-isolation/prepend.php\n");
        mkdir($markers = $this->tmp . '/project-prepend');
        $log = $this->tmp . '/ini.log';

        $run = $this->fallback(
            $this->job('mutate', 0, 'phpunit.isolation-method.xml', [self::METHOD => [self::METHOD . '::testAddInItsOwnProcess']]),
            workerEnv: ['PHP_INI_SCAN_DIR' => ':' . $existing],
            editEnv: static fn (array $env): array => $env + ['STRAIN_FIXTURE_PREPEND_DIR' => $markers, 'STRAIN_FIXTURE_INI_LOG' => $log],
        );

        self::assertSame('passed', $run['result']['outcome'], $run['diagnostics']);
        self::assertSame(self::project() . '/tests-isolation/prepend.php', $run['prependFile']);
        self::assertStringStartsWith(':' . $existing . ':', $run['command']['env']['PHP_INI_SCAN_DIR']);
        // The isolated test runs in the child.
        self::assertSame(['77M'], self::loggedMemoryLimits($log));
        $started = self::pidsOf(glob($run['outDir'] . '/started.*'));
        self::assertGreaterThanOrEqual(2, count($started));
        self::assertSame($started, self::pidsOf(glob($markers . '/project-prepend.*')));
    }

    /**
     * PHP has no list of the -d settings a process was started with ($_SERVER['argv'] does not hold them), so a fallback
     * process gets the ones RunCommand starts every worker with, and not others: a worker started with
     * -d memory_limit=99M gives its fallback processes the memory_limit of the ini files.
     */
    public function testFallbackProcessesGetTheSettingsTheWorkersAreStartedWithAndNotOtherDSettings(): void
    {
        $log = $this->tmp . '/ini.log';
        $run = $this->fallback(
            $this->job('mutate', 0, 'phpunit.isolation-method.xml', [self::METHOD => [self::METHOD . '::testAddInItsOwnProcess']]),
            workerIni: ['memory_limit' => '99M'],
            editEnv: static fn (array $env): array => $env + ['STRAIN_FIXTURE_INI_LOG' => $log],
        );

        self::assertSame('passed', $run['result']['outcome'], $run['diagnostics']);
        self::assertSame([PHP_BINARY, '-d', 'opcache.enable_cli=0', self::project() . '/vendor/bin/phpunit'], array_slice($run['command']['argv'], 0, 4));
        [, $iniLimit] = self::php(['-r', 'echo ini_get("memory_limit");']);
        self::assertNotSame('99M', $iniLimit);
        self::assertSame([$iniLimit], self::loggedMemoryLimits($log));
    }

    /**
     * PHPUnit passes no -d setting of its own process to the children it starts, so the ini directory turns opcache off
     * for the CLI in every fallback process, over the worker's ini files; a process that has it on anyway (here by -d)
     * is not set up, as opcache could serve the original sources.
     */
    public function testOpcacheIsOffInEveryFallbackProcess(): void
    {
        if (!extension_loaded('Zend OPcache')) {
            self::markTestSkipped('needs the opcache extension, which this PHP does not load: without it no process can have opcache on');
        }
        $existing = $this->tmp . '/project-ini';
        mkdir($existing);
        file_put_contents($existing . '/project.ini', "opcache.enable_cli=1\n");
        $log = $this->tmp . '/ini.log';
        $job = $this->job('mutate', 0, 'phpunit.isolation-method.xml', [self::METHOD => [self::METHOD . '::testAddInItsOwnProcess']]);

        $run = $this->fallback(
            $job,
            workerEnv: ['PHP_INI_SCAN_DIR' => ':' . $existing],
            editEnv: static fn (array $env): array => $env + ['STRAIN_FIXTURE_INI_LOG' => $log],
        );
        self::assertSame('passed', $run['result']['outcome'], $run['diagnostics']);
        // The isolated test runs in the child.
        self::assertSame(["'0'"], self::loggedOpcache($log));

        $job = $this->job('mutate', 0, 'phpunit.isolation-method.xml', [self::METHOD => [self::METHOD . '::testAddInItsOwnProcess']]);
        $run = $this->fallback(
            $job,
            editArgv: static fn (array $argv): array => array_map(static fn (string $arg): string => $arg === 'opcache.enable_cli=0' ? 'opcache.enable_cli=1' : $arg, $argv),
        );
        self::assertSame('tool-error', $run['result']['outcome'], $run['diagnostics']);
        self::assertStringContainsString('opcache', $run['result']['message']);
        self::assertSame([], glob($run['outDir'] . '/started.*'));
    }

    /** Any PHP process that inherits the ini directory without a job loads the prepend file and is left alone. */
    public function testThePrependFileDoesNothingWithoutAJob(): void
    {
        $run = $this->fallback($this->job('mutate', 0, 'phpunit.isolation-method.xml', [self::METHOD => [self::METHOD . '::testAddInItsOwnProcess']]));
        $env = $run['command']['env'];
        unset($env['STRAIN_FALLBACK_JOB']);

        // A script file: PHP applies no auto_prepend_file to code given with -r.
        $script = $this->tmp . '/script.php';
        file_put_contents($script, '<?php echo json_encode([ini_get("auto_prepend_file"), class_exists("Strain\\\\Runtime\\\\M", false), get_included_files()]);');
        [$code, $out, $err] = self::php([$script], [], $env);

        self::assertSame(0, $code, $err);
        self::assertSame('', $err);
        [$prepend, $loaded, $included] = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(self::root() . '/src/Runtime/fallback-prepend.php', $prepend);
        self::assertFalse($loaded);
        self::assertSame([$script, $prepend], $included);
    }

    /**
     * Review focus 4: names a filter could match more of than meant (data sets named with regular expression
     * metacharacters, with "with data set" or "#" in them, a method name that is a prefix of another's, the same method
     * name in two classes whose names are prefixes of each other). The filter selects exactly the given tests, as the
     * JUnit log of the run shows.
     *
     * @return iterable<string, array{array<string, list<string>|null>, list<string>}> selection, the ids that run
     */
    public static function filterSelections(): iterable
    {
        $foo = 'Fixture\TestsFallbackFilter\FooTest';
        $case = 'Fixture\TestsFallbackFilter\FooTestCase';
        $sets = ['#0', '"a.b"', '"a+b"', '"(a)"', '"a|b"', '".*"', '"a/b"', '"x$"', '"#1"', '"say "hi""', '"with data set "a|b""'];
        foreach ($sets as $set) {
            $id = "$foo::testValue with data set $set";
            yield "data set $set" => [[$foo => [$id]], [$id]];
        }
        $values = array_map(static fn (string $set): string => "$foo::testValue with data set $set", $sets);
        yield 'two data sets' => [[$foo => [$values[4], $values[10]]], [$values[4], $values[10]]];
        yield 'a method with its data sets' => [[$foo => ["$foo::testValue"]], $values];
        yield 'a method whose name is a prefix of another' => [[$foo => ["$foo::testValueTwice"]], ["$foo::testValueTwice"]];
        yield 'a method of the class whose name is a prefix of the other' => [[$foo => ["$foo::testSame"]], ["$foo::testSame"]];
        yield 'the same method of the other class' => [[$case => ["$case::testSame"]], ["$case::testSame"]];
        yield 'a whole class whose name is a prefix of another' => [[$foo => null], [...$values, "$foo::testValueTwice", "$foo::testSame"]];
        yield 'tests of both classes' => [[$foo => [$values[0]], $case => ["$case::testValue"]], [$values[0], "$case::testValue"]];
    }

    /**
     * @param array<string, list<string>|null> $tests
     * @param list<string> $ran
     */
    #[DataProvider('filterSelections')]
    public function testTheFilterRunsExactlyTheSelectedTests(array $tests, array $ran): void
    {
        $run = $this->fallback($this->job('mutate', 0, 'phpunit.fallback-filter.xml', $tests));

        self::assertSame('passed', $run['result']['outcome'], $run['diagnostics']);
        self::assertSame($ran, array_keys($run['result']['tests']));
    }

    /**
     * Why PHPT tests take no part in mutation testing: PHPUnit starts the process of a PHPT test with
     * -d auto_prepend_file= (Runner\PhptTestCase, Runner\PHPT\PhptTestCase, Runner\Phpt\TestCase), so the prepend file
     * of the fallback run never runs there and the original sources do: the PHPT test passes with a mutant that the
     * same test written for PHPUnit kills.
     */
    public function testAPhptTestPassesWithAMutantItsPhpunitTwinKills(): void
    {
        $mutant = $this->mutantOn('return $n * 3;', 'IncrementInteger', 'src-fallback/Subject.php');
        $twin = 'Fixture\TestsFallbackPhptTwin\TripleTest';

        self::assertSame('passed', $this->fallback($this->job('mutate', 0, 'phpunit.fallback-phpt-twin.xml', [$twin => null]))['result']['outcome']);
        $killed = $this->fallback($this->job('mutate', $mutant, 'phpunit.fallback-phpt-twin.xml', [$twin => null]));
        self::assertSame('failed', $killed['result']['outcome'], $killed['diagnostics']);

        // The PHPT test alone, with no filter: a filter selects test methods only.
        $withoutFilter = static function (array $argv): array {
            $at = array_search('--filter', $argv, true);
            array_splice($argv, $at, 2);

            return $argv;
        };
        $phpt = $this->fallback($this->job('mutate', $mutant, 'phpunit.fallback-phpt-only.xml', []), editArgv: $withoutFilter);
        self::assertSame(0, $phpt['exit'], $phpt['diagnostics']);
        $log = (string) file_get_contents($phpt['outDir'] . '/junit.xml');
        self::assertStringContainsString('name="triple.phpt"', $log);
        self::assertStringNotContainsString('<failure', $log);
        // Only PHPUnit's own process ran the prepend file.
        self::assertCount(1, glob($phpt['outDir'] . '/started.*'), $phpt['diagnostics']);
    }

    public function testTheJobSurvivesItsFile(): void
    {
        $job = new FallbackJob('record', 7, '/m.json', '/out', '/p', '/p/phpunit.xml', ['A\B' => ['A\B::t'], 'C' => null], '/pre.php');
        $job->toFile($this->tmp . '/job.json');

        self::assertEquals($job, FallbackJob::fromFile($this->tmp . '/job.json'));
        self::assertSame((string) ini_get('auto_prepend_file'), (new FallbackJob('mutate', 0, '/m.json', '/out', '/p', '/p/x.xml', []))->prependFile);
    }

    public function testAJobFileThatCannotBeReadIsNamed(): void
    {
        file_put_contents($this->tmp . '/job.json', '{"mode": "mutate"}');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($this->tmp . '/job.json');
        FallbackJob::fromFile($this->tmp . '/job.json');
    }

    /**
     * What the run left besides the marker of the prepend file (file name => content), the wait status, the outcome,
     * a part of the message, whether the marker is there and the mutant (default 1), for what no real run above
     * produces.
     *
     * @return iterable<string, array{0: array<string, string>, 1: int, 2: string, 3: string, 4?: bool, 5?: int}>
     */
    public static function leftovers(): iterable
    {
        $log = static fn (string ...$cases): string => '<?xml version="1.0"?><testsuites><testsuite name="s">' . implode('', $cases) . '</testsuite></testsuites>';
        $passing = '<testcase name="testA" class="T" time="0.5"/>';
        $failing = '<testcase name="testA" class="T" time="0.5"><failure type="x">no</failure></testcase>';
        $other = '<testcase name="testB" class="T" time="0.1"/>';

        yield 'ended by a signal' => [['junit.xml' => $log($passing)], 9, 'tool-error', 'signal 9'];
        yield 'error file of a process' => [['junit.xml' => $log($passing), 'error.77.0000004d' => 'Cannot write x.'], 0, 'tool-error', 'Cannot write x.'];
        yield 'no marker' => [['junit.xml' => $log($passing)], 0, 'tool-error', 'prepend file did not run', false];
        yield 'exit 0 with an unselected test' => [['junit.xml' => $log($passing, $other)], 0, 'tool-error', 'T::testB'];
        yield 'exit 1 with an unselected test' => [['junit.xml' => $log($failing, $other)], 1 << 8, 'tool-error', 'selected tests did not run'];
        yield 'exit 0 with a failure' => [['junit.xml' => $log($failing)], 0, 'tool-error', 'failed tests: T::testA'];
        yield 'exit 0 without a log' => [[], 0, 'tool-error', 'no JUnit log'];
        yield 'unreadable log' => [['junit.xml' => '<testsuites><testcase'], 1 << 8, 'tool-error', 'cannot read the JUnit log'];
        yield 'exit 1 with every test passing (e.g. failOnWarning)' => [['junit.xml' => $log($passing)], 1 << 8, 'failed', 'every selected test passing in its JUnit log: an issue PHPUnit fails the run on (see its output).'];
        yield 'exit 1 with no test run' => [['junit.xml' => $log()], 1 << 8, 'tool-error', 'selected tests did not run'];
        yield 'exit 255 without a log (a fatal error)' => [[], 255 << 8, 'failed', 'exited 255'];
        // No mutant can have ended PHPUnit before its log.
        yield 'exit 255 without a log and no mutant' => [[], 255 << 8, 'tool-error', 'no mutant active', true, 0];
        $classOnly = '<testsuite name="T" file="/t.php" tests="0" assertions="0" errors="0" failures="0" skipped="0" time="0"/>';
        yield 'exit 2 with only the suite of the selected class (setUpBeforeClass errored)' => [['junit.xml' => $log($classOnly)], 2 << 8, 'failed', 'ran no test of T'];
        // The class's tests did not pass with no mutant: the caller names them as failing the baseline.
        yield 'exit 2 with only the suite of the selected class and no mutant' => [['junit.xml' => $log($classOnly)], 2 << 8, 'failed', 'ran no test of T', true, 0];
        yield 'exit 0 with only the suite of the selected class' => [['junit.xml' => $log($classOnly)], 0, 'tool-error', 'selected tests did not run'];
        yield 'malformed hit file' => [['junit.xml' => $log($passing), 'hits.5.00000005.json' => '{"a": 1}'], 0, 'tool-error', 'hits.5.00000005.json', true, 0];
    }

    /** @param array<string, string> $files */
    #[DataProvider('leftovers')]
    public function testTheResultIsReadFromWhatTheRunLeft(array $files, int $waitStatus, string $outcome, string $message, bool $marker = true, int $mutant = 1): void
    {
        $outDir = $this->tmp . '/left';
        mkdir($outDir);
        foreach (($marker ? ['started.1.00000001' => ''] : []) + $files as $name => $content) {
            file_put_contents("$outDir/$name", $content);
        }
        $job = new FallbackJob($mutant === 0 ? 'record' : 'mutate', $mutant, '/m.json', $outDir, '/p', '/p/phpunit.xml', ['T' => ['T::testA']], '');

        $result = FallbackResult::read($job, $waitStatus);

        self::assertSame($outcome, $result['outcome'], $result['message']);
        self::assertStringContainsString($message, $result['message']);
    }

    /** A class suite that holds a test is no before-class failure: a selected method missing from it did not run. */
    public function testAMethodMissingFromANonEmptyClassSuiteIsAToolError(): void
    {
        foreach ([0, 1 << 8, 2 << 8] as $waitStatus) {
            $outDir = $this->tmp . '/left-' . $waitStatus;
            mkdir($outDir);
            touch("$outDir/started.1.00000001");
            file_put_contents("$outDir/junit.xml", '<?xml version="1.0"?><testsuites><testsuite name="T" tests="1">'
                . '<testcase name="testA" class="T" time="0.1"/></testsuite></testsuites>');
            $job = new FallbackJob('mutate', 1, '/m.json', $outDir, '/p', '/p/phpunit.xml', ['T' => ['T::testA', 'T::testC']], '');

            $result = FallbackResult::read($job, $waitStatus);

            self::assertSame('tool-error', $result['outcome'], "wait status $waitStatus: {$result['message']}");
            self::assertStringContainsString('selected tests did not run', $result['message']);
            self::assertStringContainsString('T::testC', $result['message']);
        }
    }

    /**
     * As the shared process, a fallback run fails on a risky test and on a warning unless the configuration file sets
     * failOnRisky and failOnWarning itself (Infection adds them when they are missing): PHPUnit gets --fail-on-risky
     * and --fail-on-warning then. The JUnit log shows such a test passing; PHPUnit's exit code 1 makes the run failed.
     */
    public function testARiskyTestOrAWarningFailsTheRunUnlessTheConfigurationAllowsIt(): void
    {
        $class = 'Fixture\TestsFallbackRisky\RiskyTest';
        foreach (['testAssertsNothing', 'testWarns'] as $test) {
            $run = $this->fallback($this->job('mutate', 0, 'phpunit.fallback-risky.xml', [$class => ["$class::$test"]]));
            self::assertSame('failed', $run['result']['outcome'], $run['diagnostics']);
            self::assertSame(1, $run['exit'], $run['diagnostics']);
            self::assertSame(["$class::$test"], array_keys($run['result']['tests']));
            self::assertStringContainsString('PHPUnit exited 1 with every selected test passing in its JUnit log', $run['result']['message']);
            self::assertContains('--fail-on-risky', $run['command']['argv']);
            self::assertContains('--fail-on-warning', $run['command']['argv']);

            $run = $this->fallback($this->job('mutate', 0, 'phpunit.fallback-risky-allowed.xml', [$class => ["$class::$test"]]));
            self::assertSame('passed', $run['result']['outcome'], $run['diagnostics']);
            self::assertNotContains('--fail-on-risky', $run['command']['argv']);
            self::assertNotContains('--fail-on-warning', $run['command']['argv']);
        }
    }

    /**
     * The files a process of the run leaves are named by its PID and a random part, so a PID the system gives again to
     * a later child of the same run cannot replace an earlier child's file.
     */
    public function testTheFilesOfAProcessAreNamedByItsPidAndARandomPart(): void
    {
        $run = $this->fallback($this->job('record', 0, 'phpunit.isolation-method.xml', [self::METHOD => [self::METHOD . '::testAddInItsOwnProcess']]));

        self::assertSame('passed', $run['result']['outcome'], $run['diagnostics']);
        $names = array_map(basename(...), glob($run['outDir'] . '/{started,hits,error}.*', GLOB_BRACE) ?: []);
        self::assertGreaterThanOrEqual(4, count($names), $run['diagnostics']);
        foreach ($names as $name) {
            self::assertMatchesRegularExpression('/^(?:started\.\d+\.[0-9a-f]{8}|hits\.\d+\.[0-9a-f]{8}\.json)$/D', $name);
        }

        // Two hit files of one PID are both read.
        $outDir = $this->tmp . '/left';
        mkdir($outDir);
        touch("$outDir/started.7.0000000a");
        file_put_contents("$outDir/hits.7.0000000a.json", '[5]');
        file_put_contents("$outDir/hits.7.0000000b.json", '[9]');
        file_put_contents("$outDir/junit.xml", '<?xml version="1.0"?><testsuites><testsuite name="T"><testcase name="testA" class="T" time="0.25"/></testsuite></testsuites>');
        $result = FallbackResult::read(new FallbackJob('record', 0, '/m.json', $outDir, '/p', '/p/phpunit.xml', ['T' => ['T::testA']], ''), 0);
        self::assertSame([5, 9], $result['hits'], $result['message']);
    }

    /**
     * The recording's random seed orders a fallback run as it ordered the shared process: PHPUnit 13 gets it as
     * --random-seed (which also seeds the random numbers, as in the shared process), 10.5 to 12.5 as --random-order-seed
     * with --order-by=random (12.5 warns about the seed without it, and the warning fails the run). With seed 1234 every
     * major runs RandomATest in the order phpunit.order-random.xml documents.
     */
    public function testTheRecordedSeedOrdersTheFallbackRun(): void
    {
        $class = 'Fixture\TestsOrderRandom\RandomATest';
        $run = $this->fallback($this->job('mutate', 0, 'phpunit.order-random.xml', [$class => null]), seed: 1234);

        self::assertSame('passed', $run['result']['outcome'], $run['diagnostics']);
        $argv = implode(' ', $run['command']['argv']);
        if (FixturePhpunit::major() >= 13) {
            self::assertStringContainsString(' --random-seed=1234', $argv);
            self::assertStringNotContainsString('--order-by', $argv);
        } else {
            self::assertStringContainsString(' --order-by=random --random-order-seed=1234', $argv);
        }
        self::assertSame(
            array_map(static fn (string $test): string => "$class::$test", [
                'testThird', 'testFourth', 'testWithData with data set "three"', 'testWithData with data set "two"',
                'testWithData with data set "one"', 'testDependsOnTheFourth', 'testSixth', 'testFirst',
            ]),
            array_keys($run['result']['tests']),
        );

        $unseeded = $this->fallback($this->job('mutate', 0, 'phpunit.order-random.xml', [$class => null]));
        self::assertStringNotContainsString('seed', implode(' ', $unseeded['command']['argv']));
    }

    /**
     * A run in mutate mode ends by itself after the job's alarm, with no one to kill it: PHPUnit's process by SIGALRM,
     * and the child it started for the isolated test, which sleeps, by its own alarm.
     */
    public function testARunEndsByItsOwnAlarmWithNoOneToKillIt(): void
    {
        if (!is_dir('/proc/self')) {
            self::markTestSkipped('needs /proc to see whether the test\'s process is gone');
        }
        $class = 'Fixture\TestsFallbackMutate\IsolatedClassTest';
        $hooks = $this->tmp . '/hooks';
        mkdir($hooks);
        $job = $this->job('mutate', 1, 'phpunit.fallback-mutate.xml', [$class => ["$class::testTwice"]]) + [
            // Time for PHPUnit's process to build the suite and its child to reach the test also on a loaded host.
            'alarm' => 4,
        ];
        $sleep = static fn (array $env): array => [
            'FIXTURE_FALLBACK_DIR' => $hooks,
            'FIXTURE_FALLBACK_MODE' => 'sleep',
            'FIXTURE_FALLBACK_TEST' => 'IsolatedClassTest::testTwice',
            'FIXTURE_FALLBACK_IDS' => '1',
        ] + $env;

        $started = hrtime(true);
        $run = $this->fallback($job, editEnv: $sleep);

        self::assertSame(SIGALRM, $run['signal'], $run['diagnostics']);
        // The test sleeps for 120 s.
        self::assertLessThan(60.0, (hrtime(true) - $started) / 1e9);
        self::assertSame(4, FallbackJob::fromFile($job['outDir'] . '.job.json')->alarm);
        $pids = @file($hooks . '/fallback.1.IsolatedClassTest::testTwice', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(1, $pids, $run['diagnostics']);
        $test = (int) $pids[0];
        self::assertNotSame($run['pid'], $test, 'the test runs in a child of PHPUnit\'s process');
        // Its alarm comes a little after that of PHPUnit's process, which started before it.
        $deadline = hrtime(true) + 30_000_000_000;
        while (self::alive($test) && hrtime(true) < $deadline) {
            usleep(10_000);
        }
        self::assertFalse(self::alive($test), 'the test\'s process is still running');
    }

    /**
     * A process a test forks inherits the prepend file's shutdown function: what it writes is named by its own PID, so
     * it does not replace the file of the process it was forked from.
     */
    public function testAProcessForkedByATestNamesItsFilesByItsOwnPid(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('needs pcntl in the fallback process');
        }
        $log = $this->tmp . '/fork.log';
        $run = $this->fallback(
            $this->job('record', 0, 'phpunit.isolation-fork.xml', ['Fixture\TestsIsolation\ForkingTest' => null]),
            editEnv: static fn (array $env): array => $env + ['STRAIN_FIXTURE_FORK_LOG' => $log],
        );

        self::assertSame('passed', $run['result']['outcome'], $run['diagnostics']);
        $child = (int) file_get_contents($log);
        $hits = glob($run['outDir'] . '/hits.*.json') ?: [];
        self::assertSame([$child], array_values(array_filter(self::pidsOf($hits), static fn (int $pid): bool => $pid === $child)), $run['diagnostics']);
        self::assertCount(2, $hits, $run['diagnostics']);
        // The child reached add(), the parent only max().
        self::assertContains($this->mutantOn('return $a + $b;', 'Plus'), $run['result']['hits']);
    }

    /**
     * An empty PHP_INI_SCAN_DIR turns PHP's compiled-in scan directory off; a fallback process keeps it off. (proc_open()
     * drops a variable with an empty value, so the command is built here, in this process.)
     */
    public function testAnEmptyIniScanDirectoryStaysWithoutTheCompiledInOne(): void
    {
        $job = new FallbackJob('mutate', 0, '/m.json', $this->tmp, '/p', '/p/phpunit.xml', ['T' => null], '');
        $previous = getenv('PHP_INI_SCAN_DIR');
        try {
            putenv('PHP_INI_SCAN_DIR=');
            self::assertSame('/ini', FallbackCommand::for($job, '/job.json', '/ini', FixturePhpunit::major())['env']['PHP_INI_SCAN_DIR']);
            putenv('PHP_INI_SCAN_DIR');
            self::assertSame(':/ini', FallbackCommand::for($job, '/job.json', '/ini', FixturePhpunit::major())['env']['PHP_INI_SCAN_DIR']);
            putenv('PHP_INI_SCAN_DIR=/a:/b');
            self::assertSame('/a:/b:/ini', FallbackCommand::for($job, '/job.json', '/ini', FixturePhpunit::major())['env']['PHP_INI_SCAN_DIR']);
        } finally {
            putenv($previous === false ? 'PHP_INI_SCAN_DIR' : "PHP_INI_SCAN_DIR=$previous");
        }
    }

    /**
     * With an extension that requires code coverage collection, PHPUnit 10.5 to 12 end a run with --no-coverage and no
     * coverage report with an error of their own: where PHP has a coverage driver, a fallback run asks for a PHP report
     * in its own directory, which --no-coverage leaves (it turns off the configuration's reports only). Without a driver
     * PHPUnit cannot collect coverage either way, and nothing is added.
     */
    public function testAFallbackRunOfASuiteThatRequiresCoverageWritesItsOwnReport(): void
    {
        $job = new FallbackJob('mutate', 1, '/m.json', $this->tmp, '/p', '/p/phpunit.xml', ['T' => null], '');
        $driver = extension_loaded('pcov') || extension_loaded('xdebug');

        $argv = FallbackCommand::for($job, '/job.json', '/ini', FixturePhpunit::major(), coverage: true)['argv'];

        self::assertContains('--no-coverage', $argv);
        self::assertSame($driver ? [$this->tmp . '/coverage.php'] : [], array_values(array_map(
            static fn (string $arg): string => substr($arg, strlen('--coverage-php=')),
            array_filter($argv, static fn (string $arg): bool => str_starts_with($arg, '--coverage-')),
        )));
        self::assertSame([], array_filter(
            FallbackCommand::for($job, '/job.json', '/ini', FixturePhpunit::major())['argv'],
            static fn (string $arg): bool => str_starts_with($arg, '--coverage-'),
        ));
    }

    /**
     * A fallback run writes nothing into the project, with options its major accepts without a deprecation: PHPUnit 13.5
     * deprecates --do-not-cache-result and gets a cache directory of the run's own instead; every major gets
     * --no-coverage and --no-logging, in the run and in the listing alike.
     */
    public function testAFallbackRunGetsTheOptionsOfItsMajorThatKeepItOutOfTheProject(): void
    {
        $job = new FallbackJob('mutate', 1, '/m.json', $this->tmp, '/p', '/p/phpunit.xml', ['T' => null], '');
        foreach ([10, 11, 12, 13] as $major) {
            $history = $major >= 13 ? '--cache-directory=' . $this->tmp . '/phpunit-cache' : '--do-not-cache-result';
            foreach ([FallbackCommand::for($job, '/job.json', '/ini', $major), FallbackCommand::forListing($job, '/job.json', '/ini', $major)] as $command) {
                foreach (['--no-coverage', '--no-logging'] as $option) {
                    self::assertContains($option, $command['argv'], "PHPUnit $major");
                }
                self::assertSame([$history], array_values(array_filter(
                    $command['argv'],
                    static fn (string $arg): bool => str_starts_with($arg, '--do-not-') || str_starts_with($arg, '--cache-'),
                )), "PHPUnit $major");
            }
        }
    }

    /**
     * The ini file is read by every PHP process a fallback run starts, also while the mutation parent prepares it again
     * for a recording of moved tests: one that already holds the content is left as it is, and a different one is
     * replaced whole (written beside it, then renamed), never truncated in place.
     */
    public function testTheIniFileIsLeftAloneWhenUnchangedAndOtherwiseReplacedWhole(): void
    {
        $dir = FallbackCommand::prepareIniDir($this->tmp);
        $ini = "$dir/strain.ini";
        $content = (string) file_get_contents($ini);
        touch($ini, 1_000_000);
        clearstatcache();
        $inode = fileinode($ini);

        self::assertSame($dir, FallbackCommand::prepareIniDir($this->tmp));
        clearstatcache();
        self::assertSame([$inode, 1_000_000, $content], [fileinode($ini), filemtime($ini), file_get_contents($ini)]);

        file_put_contents($ini, "auto_prepend_file=\"/elsewhere.php\"\n");
        clearstatcache();
        $inode = fileinode($ini);
        FallbackCommand::prepareIniDir($this->tmp);
        clearstatcache();
        self::assertSame($content, file_get_contents($ini));
        self::assertNotSame($inode, fileinode($ini), 'the file was rewritten in place');
        self::assertSame(['strain.ini'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
    }

    /**
     * The path of the prepend file goes into the ini file as a quoted string that PHP reads back as it is, whatever
     * characters it holds that mean something there (", $, ${…}, \, ;); one that no ini line can hold (a line break, a
     * NUL byte) is refused with a message saying so, which the worker gives with exit 3 before any work.
     */
    public function testThePrependFilePathIsWrittenSoThatPhpReadsItBackOrRefused(): void
    {
        foreach (['/opt/a "quoted" dir/x.php', '/opt/${HOME}/$x/x.php', '/opt/back\\slash\\/x.php', '/opt/a;b=c/x.php', "/opt/it's/x.php"] as $path) {
            $dir = FallbackCommand::prepareIniDir($this->tmp, $path);
            self::assertSame($path, parse_ini_file("$dir/strain.ini", false, INI_SCANNER_NORMAL)['auto_prepend_file'] ?? null, $path);
        }
        foreach (["/opt/line\nbreak/x.php", "/opt/nul\0/x.php", "/opt/cr\r/x.php"] as $path) {
            try {
                FallbackCommand::prepareIniDir($this->tmp, $path);
                self::fail('accepted ' . json_encode($path));
            } catch (\RuntimeException $e) {
                self::assertStringStartsWith('php-strain cannot run fallback runs from ', $e->getMessage());
                self::assertStringContainsString('its path holds a line break or a NUL byte', $e->getMessage());
                // The worker checks the same before any work, and exits with 3 on it.
                self::assertSame($e->getMessage(), FallbackCommand::unusablePrependFile($path));
            }
        }
        self::assertNull(FallbackCommand::unusablePrependFile());

        // A copy of the worker and the runtime under such a path: the worker refuses before any work, with exit 3.
        $copy = $this->tmp . "/line\nbreak";
        mkdir("$copy/bin", 0777, true);
        mkdir("$copy/src/Runtime", 0777, true);
        copy(self::root() . '/bin/strain-worker', "$copy/bin/strain-worker");
        foreach (glob(self::root() . '/src/Runtime/*.php') ?: [] as $file) {
            copy($file, "$copy/src/Runtime/" . basename($file));
        }
        [$code, $out, $err] = self::php(["$copy/bin/strain-worker", 'record', self::project(), 'phpunit.xml', $this->tmp], ['-d', 'opcache.enable_cli=0']);
        self::assertSame([3, '', FallbackCommand::unusablePrependFile("$copy/src/Runtime/fallback-prepend.php") . "\n"], [$code, $out, $err]);
    }

    public function testTheHitsAreTheUnionOfTheHitFilesAndTheTimesComeFromTheLog(): void
    {
        $outDir = $this->tmp . '/left';
        mkdir($outDir);
        touch("$outDir/started.1.00000001");
        file_put_contents("$outDir/hits.1.00000001.json", '[5, 3]');
        file_put_contents("$outDir/hits.2.00000002.json", '[3, 9]');
        file_put_contents("$outDir/hits.3.00000003.json.tmp", '[11]');
        file_put_contents("$outDir/junit.xml", '<?xml version="1.0"?><testsuites><testsuite name="T::testA"><testcase name="testA with data set #0" class="T" time="0.25"/>'
            . '<testcase name="testA with data set &quot;b&quot;" class="T" time="1.5"/></testsuite><testcase name="testC" class="T"/></testsuites>');
        $job = new FallbackJob('record', 0, '/m.json', $outDir, '/p', '/p/phpunit.xml', ['T' => ['T::testA', 'T::testC']], '');

        $result = FallbackResult::read($job, 0);

        self::assertSame('passed', $result['outcome'], $result['message']);
        self::assertSame([3, 5, 9], $result['hits']);
        self::assertSame(['T::testA with data set #0' => 0.25, 'T::testA with data set "b"' => 1.5, 'T::testC' => 0.0], $result['tests']);
        // In mutate mode hit files are not read.
        self::assertSame([], FallbackResult::read(new FallbackJob('mutate', 1, '/m.json', $outDir, '/p', '/p/x.xml', ['T' => null], ''), 0)['hits']);
    }

    /** A hit file holds the probes as negative numbers; a skipped or incomplete test is named. */
    public function testProbesComeFromTheHitFilesAndSkippedTestsAreNamed(): void
    {
        $outDir = $this->tmp . '/left';
        mkdir($outDir);
        touch("$outDir/started.1.00000001");
        file_put_contents("$outDir/hits.1.00000001.json", '[5, -2, 3]');
        file_put_contents("$outDir/hits.2.00000002.json", '[-7, 3, -2]');
        file_put_contents("$outDir/junit.xml", '<?xml version="1.0"?><testsuites><testsuite name="T"><testcase name="testA" class="T" time="0.25"/>'
            . '<testcase name="testB" class="T" time="0.1"><skipped/></testcase></testsuite></testsuites>');
        $job = new FallbackJob('record', 0, '/m.json', $outDir, '/p', '/p/phpunit.xml', ['T' => ['T::testA', 'T::testB']], '');

        $result = FallbackResult::read($job, 0);

        self::assertSame('passed', $result['outcome'], $result['message']);
        self::assertSame([3, 5], $result['hits']);
        self::assertSame([2, 7], $result['probes']);
        self::assertSame(['T::testB'], $result['skipped']);
    }

    /**
     * PHPUnit 13 logs each run of a test #[Repeat] or #[Retry] runs more than once ("(repetition 1 of 2)", "(attempt 2
     * of 3)"): one test, failed when a run failed, its time the sum. A name like that of a test that was not selected
     * stays a test that was not selected.
     */
    public function testTheRunsOfARepeatedOrRetriedTestAreOneTest(): void
    {
        $outDir = $this->tmp . '/left';
        mkdir($outDir);
        touch("$outDir/started.1.00000001");
        file_put_contents("$outDir/junit.xml", '<?xml version="1.0"?><testsuites><testsuite name="T">'
            . '<testcase name="testA with data set &quot;x&quot; (repetition 1 of 2)" class="T" time="0.25"/>'
            . '<testcase name="testA with data set &quot;x&quot; (repetition 2 of 2)" class="T" time="0.5"/>'
            . '<testcase name="testB (attempt 2 of 3)" class="T" time="0.125"/></testsuite></testsuites>');
        $job = new FallbackJob('record', 0, '/m.json', $outDir, '/p', '/p/phpunit.xml', ['T' => ['T::testA with data set "x"', 'T::testB']], '');

        $result = FallbackResult::read($job, 0);
        self::assertSame('passed', $result['outcome'], $result['message']);
        self::assertSame(['T::testA with data set "x"' => 0.75, 'T::testB' => 0.125], $result['tests']);

        file_put_contents("$outDir/junit.xml", '<?xml version="1.0"?><testsuites><testsuite name="T">'
            . '<testcase name="testA (repetition 1 of 2)" class="T" time="0.25"/>'
            . '<testcase name="testA (repetition 2 of 2)" class="T" time="0.5"><failure type="x">no</failure></testcase></testsuite></testsuites>');
        $result = FallbackResult::read(new FallbackJob('mutate', 1, '/m.json', $outDir, '/p', '/p/x.xml', ['T' => ['T::testA']], ''), 1 << 8);
        self::assertSame('failed', $result['outcome'], $result['message']);
        self::assertSame('Failed: T::testA.', $result['message']);

        $result = FallbackResult::read(new FallbackJob('mutate', 1, '/m.json', $outDir, '/p', '/p/x.xml', ['T' => ['T::testC']], ''), 1 << 8);
        self::assertSame('tool-error', $result['outcome'], $result['message']);
    }

    /** Compiles the fixture's src-isolation/Isolation.php, src/Calc.php and src-fallback/Subject.php into <tmp>/cache, once per test. */
    private function compile(): void
    {
        if ($this->mutants !== []) {
            return;
        }
        $project = self::project();
        file_put_contents($this->tmp . '/sources.txt', "$project/src-isolation/Isolation.php\n$project/src/Calc.php\n$project/src-fallback/Subject.php\n");
        file_put_contents($this->tmp . '/settings.json', '{"@default": true}');
        [$code, $out, $err] = self::php([
            self::root() . '/bin/strain-compile', $this->tmp . '/cache', $this->tmp . '/sources.txt', $this->tmp . '/settings.json',
        ]);
        self::assertSame(0, $code, "compile failed:\n$out\n$err");
        $this->mutants = json_decode((string) file_get_contents($this->tmp . '/cache/manifest.json'), true)['mutants'];
    }

    /**
     * The constructor arguments of a job over the compiled fixture, with an empty directory of its own for the run.
     *
     * @param array<string, list<string>|null> $tests
     * @return array<string, mixed>
     */
    private function job(string $mode, int $mutant, string $config, array $tests): array
    {
        $this->compile();
        $outDir = $this->tmp . '/out-' . ++$this->runs;
        mkdir($outDir);

        return [
            'mode' => $mode,
            'mutant' => $mutant,
            'mapFile' => $this->tmp . '/cache/manifest.json',
            'outDir' => $outDir,
            'projectDir' => self::project(),
            'phpunitXml' => self::project() . '/' . $config,
            'tests' => $tests,
        ];
    }

    /**
     * Builds the command in the stand-in worker, started as RunCommand starts workers (-d opcache.enable_cli=0) plus
     * $workerIni and with $workerEnv added to this process's environment, then starts it from the project directory
     * with its streams on files and reads the result from the wait status.
     *
     * @param array<string, mixed> $job
     * @param array<string, string> $workerIni
     * @param array<string, string> $workerEnv
     * @param (callable(array<string, string>): array<string, string>)|null $editEnv changes the command's environment
     * @param (callable(list<string>): list<string>)|null $editArgv changes the command's argv
     * @param int|null $seed the random seed of the recording, if any
     * @return array{result: array<string, mixed>, exit: int, outDir: string, prependFile: string, command: array{argv: list<string>, env: array<string, string>}, diagnostics: string}
     */
    private function fallback(array $job, array $workerIni = [], array $workerEnv = [], ?callable $editEnv = null, ?callable $editArgv = null, ?int $seed = null): array
    {
        $jobFile = $job['outDir'] . '.job.json';
        $phpArgs = ['-d', 'opcache.enable_cli=0'];
        foreach ($workerIni as $name => $value) {
            array_push($phpArgs, '-d', "$name=$value");
        }
        [$code, $out, $err] = self::php(
            [self::root() . '/tests/fixtures/fallback-worker.php', json_encode($job, JSON_THROW_ON_ERROR), $jobFile, $this->tmp . '/work', (string) FixturePhpunit::major(), ...($seed === null ? [] : [(string) $seed])],
            $phpArgs,
            $workerEnv === [] ? null : $workerEnv + getenv(),
        );
        self::assertSame(0, $code, "fallback-worker failed:\n$out\n$err");
        ['prependFile' => $prependFile, 'command' => $command] = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        $env = $editEnv === null ? $command['env'] : $editEnv($command['env']);
        $argv = $editArgv === null ? $command['argv'] : $editArgv($command['argv']);

        $stdout = $job['outDir'] . '.stdout';
        $stderr = $job['outDir'] . '.stderr';
        $process = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']], $pipes, self::project(), $env);
        self::assertIsResource($process);
        do {
            usleep(10_000);
            $status = proc_get_status($process);
        } while ($status['running']);
        proc_close($process);
        // A wait status as pcntl_waitpid() gives it (the exit code in the second byte, on Linux and macOS alike).
        $waitStatus = $status['signaled'] ? $status['termsig'] : $status['exitcode'] << 8;

        $result = FallbackResult::read(FallbackJob::fromFile($jobFile), $waitStatus);

        return [
            'result' => $result,
            'exit' => $status['exitcode'],
            'signal' => $status['signaled'] ? $status['termsig'] : null,
            'pid' => $status['pid'],
            'outDir' => $job['outDir'],
            'prependFile' => $prependFile,
            'command' => $command,
            'diagnostics' => sprintf(
                "result: %s\nexit: %d\nstdout:\n%s\nstderr:\n%s",
                json_encode($result),
                $status['exitcode'],
                file_get_contents($stdout),
                file_get_contents($stderr),
            ),
        ];
    }

    private function mutantOn(string $needle, string $mutator, string $source = 'src-isolation/Isolation.php'): int
    {
        $this->compile();
        $line = self::lineOf($needle, $source);
        foreach ($this->mutants as $mutant) {
            if ($mutant['file'] === self::project() . '/' . $source && $mutant['line'] === $line && $mutant['mutator'] === $mutator) {
                return $mutant['id'];
            }
        }
        self::fail("no $mutator mutant on the line of $source containing $needle");
    }

    private static function lineOf(string $needle, string $source = 'src-isolation/Isolation.php'): int
    {
        foreach (file(self::project() . '/' . $source) as $i => $text) {
            if (str_contains($text, $needle)) {
                return $i + 1;
            }
        }
        self::fail("no line of $source contains $needle");
    }

    /** @return list<string> the memory limits STRAIN_FIXTURE_INI_LOG recorded, one per isolated test */
    private static function loggedMemoryLimits(string $log): array
    {
        self::assertFileExists($log);

        return array_map(static fn (string $line): string => explode(' ', $line)[1], file($log, FILE_IGNORE_NEW_LINES));
    }

    /** @return list<string> the opcache.enable_cli values (var_export()ed) STRAIN_FIXTURE_INI_LOG recorded */
    private static function loggedOpcache(string $log): array
    {
        self::assertFileExists($log);

        return array_map(static fn (string $line): string => explode(' ', $line)[2], file($log, FILE_IGNORE_NEW_LINES));
    }

    /**
     * @param list<string>|false $files marker files named <name>.<pid>
     * @return list<int>
     */
    private static function pidsOf(array|false $files): array
    {
        // <prefix>.<pid>[.<random part>]
        $pids = array_map(static fn (string $file): int => (int) explode('.', basename($file))[1], $files ?: []);
        sort($pids);

        return $pids;
    }

    /** Whether a process runs (a zombie, ended but not yet reaped, does not). */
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
        $process = proc_open([PHP_BINARY, ...$phpArgs, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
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

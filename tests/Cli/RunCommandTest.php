<?php

declare(strict_types=1);

namespace Strain\Tests\Cli;

use PHPUnit\Framework\TestCase;
use Strain\Cli\RunCommand;

/**
 * Runs the whole pipeline over the fixture project; tmpDir and the log go into a temporary directory.
 */
final class RunCommandTest extends TestCase
{
    /** The tests of phpunit.fallback-mutate.xml with process isolation, in the order of the recording. */
    private const FALLBACK_MUTATE_ISOLATED = [
        'Fixture\\TestsFallbackMutate\\IsolatedClassTest::testAdd',
        'Fixture\\TestsFallbackMutate\\IsolatedClassTest::testIsNegative',
        'Fixture\\TestsFallbackMutate\\IsolatedClassTest::testTwice',
        'Fixture\\TestsFallbackMutate\\IsolatedClassTest::testCountdown',
        'Fixture\\TestsFallbackMutate\\IsolatedClassTest::testPrevious',
        'Fixture\\TestsFallbackMutate\\IsolatedMethodTest::testIsNegativeAtZero',
        'Fixture\\TestsFallbackMutate\\IsolatedMethodTest::testTwice',
    ];

    private string $tmp = '';
    private string $stdout = '';
    private string $stderr = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/strain-cli-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->tmp);
    }

    public function testRunPrintsSummaryAndWritesTheJsonReport(): void
    {
        $code = $this->runCli(['--no-progress', '--log-json=' . $this->tmp . '/report.json']);

        self::assertSame(0, $code, $this->stderr);
        self::assertStringContainsString('Mutation Score Indicator', $this->stdout);
        self::assertStringContainsString('out-of-reach', $this->stdout);
        self::assertStringContainsString('unsupported', $this->stdout);
        self::assertStringContainsString('(precise ', $this->stdout);
        $report = json_decode((string) file_get_contents($this->tmp . '/report.json'), true);
        self::assertGreaterThan(0, $report['stats']['totalMutantsCount']);
        self::assertGreaterThan(0, $report['stats']['killedCount']);
    }

    public function testMinMsiAboveTheScoreExitsWith1(): void
    {
        self::assertSame(1, $this->runCli(['--no-progress', '--min-msi=100']));
        self::assertStringContainsString('below the required', $this->stderr);
    }

    public function testFailingBaselineExitsWith2AndNamesTheTests(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.outcomes.xml');

        $code = $this->runCli(['--no-progress'], $dir);

        self::assertSame(2, $code);
        self::assertStringContainsString('Baseline tests failed', $this->stderr);
        self::assertStringContainsString('OutcomesTest', $this->stderr);
    }

    /**
     * A test that fails its check after the warm-up moves to the fallback run: the output names it with its reason, as
     * does fallback.json, written from the recording the mutation phase rewrote, and the run ends with its summary.
     */
    public function testATestFailingItsCheckAfterTheWarmUpMovesToTheFallbackRun(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.warm.xml');

        $code = $this->runCli(['--no-progress', '--log-json=' . $this->tmp . '/report.json'], $dir);

        self::assertSame(0, $code, $this->stderr);
        self::assertStringContainsString(
            "Moved to the fallback run: Fixture\\TestsWarm\\WarmTest::testAddRegistersOnce (fails when run again in the same process)\n",
            $this->stderr,
        );
        self::assertStringContainsString('Mutation Score Indicator', $this->stdout);
        self::assertStringNotContainsString('Fallback run: ', $this->stdout);
        self::assertFileExists($this->tmp . '/report.json');
        self::assertSame(
            ['Fixture\TestsWarm\WarmTest::testAddRegistersOnce' => 'fails when run again in the same process'],
            $this->fallbackJson()['tests'],
        );
    }

    /** A warm-up that fails with no mutant active leaves no summary and no report behind. */
    public function testFailingWarmUpExitsWith2WithoutSummaryOrReport(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.warmup-fails.xml');

        $code = $this->runCli(['--no-progress', '--log-json=' . $this->tmp . '/report.json'], $dir);

        self::assertSame(2, $code, $this->stderr);
        self::assertStringContainsString('Fixture\\TestsWarmupFails\\FailsWhenMutatingTest::testAdd', $this->stderr);
        self::assertStringNotContainsString('Mutation Score Indicator', $this->stdout);
        self::assertSame('', $this->stdout);
        self::assertFileDoesNotExist($this->tmp . '/report.json');
        self::assertFileDoesNotExist($this->tmp . '/work/cache/results.json');
    }

    public function testPreciseChangesTheNotCoveredCountAndTheDefaultModeDerivesItWithoutASecondRun(): void
    {
        $dir = $this->tmp . '/short-circuit';
        $this->shortCircuitProject($dir);

        self::assertSame(0, $this->runCli(['--no-progress'], $dir));
        $comparison = $this->stdout;
        self::assertSame(0, self::notCovered($comparison));
        self::assertSame(0, $this->runCli(['--no-progress', '--precise'], $dir));
        $precise = $this->stdout;

        self::assertSame(8, self::notCovered($precise));
        self::assertStringNotContainsString('(precise ', $precise);
        // The default mode shows the very scores a precise run produces.
        preg_match('/Mutation Code Coverage:\s+([\d.]+)%/', $precise, $expected);
        self::assertStringContainsString('(precise ' . $expected[1] . '%)', $comparison);
        self::assertStringContainsString('100.00%', $comparison);
    }

    public function testThreadsMaxAndFilter(): void
    {
        self::assertSame(0, $this->runCli(['--no-progress', '--threads=max', '--filter=Nothing,Calc']));
        self::assertSame(3, $this->runCli(['--no-progress', '--filter=DoesNotExist']));
        self::assertStringContainsString('No source files', $this->stderr);
    }

    public function testCheckWarmFindsNoDifference(): void
    {
        self::assertSame(0, $this->runCli(['--no-progress', '--check-warm']), $this->stderr);
        self::assertStringContainsString('agree', $this->stdout);
    }

    /**
     * The warm-up fills static caches, so a child never runs the code that fills them: a mutant there is decided again in
     * a process where no test ran before (Rates, killed by its only test). A test that passes only after another one, which
     * it does not declare, fails there with no mutant too, and decides nothing (Labels, whose mutant no test detects).
     * Code that runs and changes nothing any more is decided there too (Names), and so is code that runs once in a
     * process, which the recording knows of its first test only while another test of the class detects it (Once). A test
     * of that class whose data set has another name in every process cannot be run again, and is left out.
     */
    public function testMutantsHiddenByAStaticCacheAreDecidedInAColdProcess(): void
    {
        $dir = $this->tmp . '/static-cache';
        $this->staticCacheProject($dir);

        foreach ([['--threads=1'], ['--threads=3'], ['--threads=3', '--precise'], ['--threads=3', '--check-warm']] as $options) {
            $label = implode(' ', $options);
            $code = $this->runCli(['--no-progress', '--log-json=' . $this->tmp . '/report.json', ...$options], $dir);

            // The cold run of --check-warm runs Labels' test alone, which fails with no mutant: the difference it is for.
            self::assertSame(in_array('--check-warm', $options, true) ? 1 : 0, $code, $label . "\n" . $this->stderr);
            $report = json_decode((string) file_get_contents($this->tmp . '/report.json'), true, flags: JSON_THROW_ON_ERROR);
            $files = static fn (string $list): array => array_map(static fn (array $m): string => basename($m['mutator']['originalFilePath']), $report[$list]);
            self::assertSame(['Names.php', 'Once.php', 'Rates.php'], $files('killed'), $label);
            self::assertSame(['Labels.php'], $files('escaped'), $label);
            self::assertStringContainsString("Decided without the warm-up: 3 mutants\n", $this->stdout, $label);
            if ($code === 1) {
                self::assertStringContainsString("1 mutant(s) differ between the warm and the cold run:\n", $this->stderr);
            }
        }

        self::assertSame(0, $this->runCli(['--no-progress', '--no-warm'], $dir), $this->stderr);
        self::assertStringNotContainsString('Decided without the warm-up', $this->stdout);
    }

    public function testMutantsIgnoredBySourceCodeRegexAreNotRunAndAreCounted(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.xml', <<<'JSON'
            {"source": {"directories": ["src"]}, "mutators": {"@default": false, "Plus": true, "Minus": true,
             "global-ignoreSourceCodeByRegex": ["return \\$a \\+ \\$b;"]}}
            JSON);

        $code = $this->runCli(['--no-progress', '--log-json=' . $this->tmp . '/report.json'], $dir);

        self::assertSame(0, $code, $this->stderr);
        self::assertStringContainsString('1 ignored by ignoreSourceCodeByRegex', $this->stdout);
        $report = json_decode((string) file_get_contents($this->tmp . '/report.json'), true);
        self::assertSame(1, $report['stats']['ignoredCount']);
        foreach (['killed', 'escaped', 'uncovered'] as $list) {
            foreach ($report[$list] as $mutant) {
                self::assertStringNotContainsString('return $a + $b;', $mutant['diff']);
            }
        }
    }

    public function testFilesTheCompilerSkippedAreListedInTheSummary(): void
    {
        $dir = $this->tmp . '/short-circuit';
        $this->shortCircuitProject($dir);
        file_put_contents($dir . '/src/Broken.php', "<?php\nclass {\n");

        self::assertSame(0, $this->runCli(['--no-progress'], $dir), $this->stderr);

        self::assertStringContainsString("1 file(s) skipped by the compiler, their mutants are not counted:\n", $this->stdout);
        self::assertMatchesRegularExpression('~  \S*/src/Broken\.php: cannot parse: Syntax error~', $this->stdout);
    }

    public function testCheckWarmTogetherWithNoWarmIsRejected(): void
    {
        self::assertSame(3, $this->runCli(['--no-progress', '--check-warm', '--no-warm']));
        self::assertStringContainsString('--check-warm', $this->stderr);
        self::assertDirectoryDoesNotExist($this->tmp . '/work');
    }

    /** The compiler's inputs and output are never taken from an earlier run. */
    public function testInputsThatCannotBeWrittenAndAnOldManifestAreNeverUsed(): void
    {
        mkdir($this->tmp . '/work/sources.txt', 0777, true);
        self::assertSame(3, $this->runCli(['--no-progress']));
        self::assertStringContainsString($this->tmp . '/work/sources.txt', $this->stderr);
        rmdir($this->tmp . '/work/sources.txt');

        // An old manifest, and a compilation that fails (it cannot create its variants directory).
        file_put_contents($this->tmp . '/work/cache/manifest.json', '{"files": {}, "mutants": [], "skippedFiles": {}}');
        touch($this->tmp . '/work/cache/variants');
        self::assertSame(2, $this->runCli(['--no-progress']));
        self::assertFileDoesNotExist($this->tmp . '/work/cache/manifest.json');
    }

    /** The precise scores come from the recording; without a readable one there are none to show. */
    public function testPreciseScoresNeedARecording(): void
    {
        $command = new RunCommand(null, $this->capture(...), self::fixture());
        $precise = new \ReflectionMethod($command, 'preciseStates');
        mkdir($this->tmp . '/cache');

        foreach ([null, '{"tests": ', '[]'] as $content) {
            if ($content !== null) {
                file_put_contents($this->tmp . '/cache/recording.json', $content);
            }
            $thrown = null;
            try {
                $precise->invoke($command, [], [], $this->tmp . '/cache', 10.0);
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            self::assertStringContainsString('recording.json', $thrown?->getMessage() ?? 'nothing thrown for ' . var_export($content, true));
        }
    }

    public function testMissingPcntlIsReportedBeforeAnyWork(): void
    {
        $tmpDir = $this->tmp . '/never';
        $command = new RunCommand(['Core', 'posix'], $this->capture(...), self::fixture());

        $code = $command->run(['--tmp-dir=' . $tmpDir]);

        self::assertSame(3, $code);
        self::assertStringContainsString('pcntl', $this->stderr);
        self::assertStringContainsString('docker-php-ext-install pcntl', $this->stderr);
        self::assertDirectoryDoesNotExist($tmpDir);
        self::assertSame('', $this->stdout);
    }

    /**
     * Through bin/strain, tests that write to STDERR and STDOUT through PHP's constants (phpunit.std-streams.xml) and
     * tests that read error_log (phpunit.error-log.xml) get their true states, the states of the same tests without the
     * writes, warm, with --no-warm and with --check-warm, which finds that warm and cold agree.
     */
    public function testTestsUsingTheStandardStreamsOrReadingErrorLogGetTheirTrueStatesInEveryMode(): void
    {
        $dir = $this->tmp . '/std-streams';
        $this->linkProject($dir, 'phpunit.std-streams.xml');
        [$code, , $err] = $this->strain(['--threads=2', '--no-progress', '--log-json=' . $this->tmp . '/truth.json'], $dir, ['FIXTURE_QUIET' => '1']);
        self::assertSame(0, $code, $err);
        $truth = (string) file_get_contents($this->tmp . '/truth.json');
        $stats = json_decode($truth, true, flags: JSON_THROW_ON_ERROR)['stats'];
        self::assertSame([3, 1], [$stats['killedCount'], $stats['escapedCount']]);

        foreach (['phpunit.std-streams.xml', 'phpunit.error-log.xml'] as $i => $phpunit) {
            $dir = $this->tmp . '/project-' . $i;
            $this->linkProject($dir, $phpunit);
            foreach ([[], ['--no-warm'], ['--check-warm']] as $options) {
                $label = $phpunit . ' ' . implode(' ', $options);
                @unlink($this->tmp . '/report.json');
                [$code, $out, $err] = $this->strain(['--threads=2', '--no-progress', '--log-json=' . $this->tmp . '/report.json', ...$options], $dir);

                self::assertSame(0, $code, "$label:\n$out\n$err");
                self::assertSame('', $err, $label);
                self::assertStringNotContainsString('fixture:', $out, $label);
                self::assertSame($truth, (string) file_get_contents($this->tmp . '/report.json'), $label);
                if ($options === ['--check-warm']) {
                    self::assertStringContainsString('Warm and cold runs agree on every mutant.', $out, $label);
                }
            }
        }
    }

    /**
     * What the project prints on its own (phpunit.php-output.xml: PHP's display or log of a notice, error_log(), writes
     * to STDERR and a subprocess's stderr, while the test file is loaded and in a test, so also while the mutate worker
     * builds the suite and runs the warm-up) never reaches bin/strain's output, which is the same as with nothing
     * printed, on every PHP configuration of errors, and so is the JSON report.
     */
    public function testWhatTheProjectPrintsOnItsOwnNeverReachesTheOutput(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.php-output.xml');
        $args = ['--threads=1', '--log-json=' . $this->tmp . '/report.json'];
        [$code, $quietOut, $quietErr] = $this->strain($args, $dir);
        self::assertSame(0, $code, $quietErr);
        self::assertMatchesRegularExpression('/^[.M]+\n\z/', $quietErr);
        $quietReport = (string) file_get_contents($this->tmp . '/report.json');

        $configurations = [
            'display_errors=stderr' => "display_errors=stderr\nlog_errors=0\nerror_log=\n",
            'log_errors=1 and no error_log' => "display_errors=0\nlog_errors=1\nerror_log=\n",
            'display_errors=1' => "display_errors=1\nlog_errors=0\nerror_log=\n",
        ];
        foreach ($configurations as $name => $ini) {
            unlink($this->tmp . '/report.json');
            [$code, $out, $err] = $this->strain($args, $dir, ['FIXTURE_PHP_OUTPUT' => '1'], $ini);

            self::assertSame(0, $code, "$name:\n$out\n$err");
            self::assertSame($quietErr, $err, $name);
            self::assertSame($quietOut, $out, $name);
            self::assertSame($quietReport, (string) file_get_contents($this->tmp . '/report.json'), $name);
        }
    }

    /**
     * A fatal error or exit() in the mutate worker's warm-up (phpunit.php-output.xml) ends the run with exit code 2 and
     * the tool's message naming it, PHP's own message of the fatal error going nowhere, on every configuration.
     */
    public function testAnEarlyEndInTheWarmUpIsNamed(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.php-output.xml');
        $prefix = 'Mutation run failed: the PHP process ended before the run was complete (exit() or a fatal error in the'
            . ' bootstrap, a test or the code it runs).';
        foreach (['display_errors=1' => "display_errors=1\nlog_errors=0\n", 'log_errors=1' => "display_errors=0\nlog_errors=1\nerror_log=\n"] as $name => $ini) {
            [$code, $out, $err] = $this->strain(['--no-progress'], $dir, ['FIXTURE_PHP_OUTPUT_END' => 'fatal'], $ini);
            self::assertSame(2, $code, "$name:\n$out\n$err");
            self::assertSame('', $out, $name);
            self::assertMatchesRegularExpression(
                '~^' . preg_quote($prefix, '~') . ' Fatal error: Allowed memory size of 33554432 bytes exhausted \(tried to'
                    . ' allocate \d+ bytes\) in \S+/tests-php-output/PhpOutputTest\.php on line \d+\.'
                    // Out of memory: how to give the workers more.
                    . ' The workers run with the memory_limit of PHP\'s ini files: php -d memory_limit=\S+ vendor/bin/strain does'
                    . ' not reach them\. Raise it in an ini file, for example memory_limit=512M in a file of a directory'
                    . ' added with PHP_INI_SCAN_DIR=:/that/directory \(see "PHP settings of fallback processes" in the README\)\.\n\z~',
                $err,
                $name,
            );

            [$code, $out, $err] = $this->strain([], $dir, ['FIXTURE_PHP_OUTPUT_END' => 'exit'], $ini);
            self::assertSame(2, $code, "$name:\n$out\n$err");
            self::assertSame([$prefix . "\n", ''], [$err, $out], $name);
        }
    }

    /** A configuration file outside the project root (no vendor/autoload.php next to it) is refused before any work. */
    public function testAConfigurationOutsideTheProjectRootIsRefusedWithExitCode3(): void
    {
        $elsewhere = $this->tmp . '/elsewhere';
        mkdir($elsewhere);
        file_put_contents($elsewhere . '/infection.json', json_encode([
            'source' => ['directories' => [self::fixture() . '/src']],
            'phpUnit' => ['configDir' => self::fixture()],
            'tmpDir' => $this->tmp . '/work',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        [$code, $out, $err] = $this->strain(['--configuration=' . $elsewhere . '/infection.json'], self::fixture());

        self::assertSame(3, $code, $err);
        self::assertSame('', $out);
        self::assertSame(
            "$elsewhere/vendor/autoload.php was not found: the configuration file must be in the project root, next to"
                . " vendor/ (a custom Composer vendor-dir is not supported).\n",
            $err,
        );
        self::assertDirectoryDoesNotExist($this->tmp . '/work/cache');
    }

    public function testInvalidOptionAndMissingConfigurationExitWith3(): void
    {
        self::assertSame(3, $this->runCli(['--bogus']));
        self::assertStringContainsString('[--precise] [--log-json=FILE] [--tmp-dir=DIR] [--no-warm]', $this->stderr);
        self::assertStringContainsString(' [--check-warm] [--fallback=PATTERN]... [--fallback-all] [--fallback-record=test|class] [--show-fallback]' . "\n", $this->stderr);
        self::assertSame(3, (new RunCommand(null, $this->capture(...), $this->tmp))->run([]));
        self::assertStringContainsString('infection.json5', $this->stderr);
    }

    /**
     * The tests the recording puts in the fallback run are counted by reason before the mutation phase, the mutants a
     * fallback run decided are counted in the summary, and <work dir>/fallback.json names both (phpunit.fallback-mutate.xml:
     * seven tests with process isolation). The states are those of FallbackRunTest.
     */
    public function testFallbackTestsAreCountedNamedAndWrittenToFallbackJson(): void
    {
        $dir = $this->tmp . '/project';
        $this->fallbackProject($dir, 'phpunit.fallback-mutate.xml');

        $code = $this->runCli(['--no-progress', '--threads=2', '--filter=MixedSubject.php'], $dir);

        self::assertSame(0, $code, $this->stderr);
        self::assertStringStartsWith("Fallback run: 7 tests (process isolation: 7)\n\n", $this->stdout);
        self::assertStringContainsString("Decided in the fallback run: 6 mutants\n", $this->stdout);
        self::assertSame('', $this->stderr);
        $isolated = array_fill_keys(self::FALLBACK_MUTATE_ISOLATED, 'process isolation');
        $fallbackDecided = [
            $this->mutantOn('return $n < 0;', 'LessThan'),
            $this->mutantOn('return $n * 2;', 'DecrementInteger'),
            $this->mutantOn('return $n * 2;', 'IncrementInteger'),
            $this->mutantOn('return $n - 1;', 'DecrementInteger'),
            $this->mutantOn('return $n - 1;', 'IncrementInteger'),
            $this->mutantOn('return $n - 1;', 'Minus'),
        ];
        sort($fallbackDecided);
        self::assertSame(['tests' => $isolated, 'excluded' => [], 'mutants' => $fallbackDecided], $this->fallbackJson());
        self::assertSame("{\n    \"tests\": {\n", substr((string) file_get_contents($this->tmp . '/work/fallback.json'), 0, 17));

        // --show-fallback names every test with its reason; recorded one PHPUnit process per test by default.
        $this->runCli(['--no-progress', '--threads=2', '--filter=MixedSubject.php', '--show-fallback'], $dir);
        $named = implode('', array_map(static fn (string $test): string => "  fallback: $test (process isolation)\n", self::FALLBACK_MUTATE_ISOLATED));
        self::assertStringStartsWith("Fallback run: 7 tests (process isolation: 7)\n$named\n", $this->stdout);
        self::assertCount(7, glob($this->tmp . '/work/cache/fallback/record/[0-9]*', GLOB_ONLYDIR) ?: []);
    }

    /**
     * --fallback (repeatable) adds the tests whose Class::method a pattern matches, --fallback-all every test (also with
     * --no-warm: nothing is warmed then anyway), --fallback-record=class records the fallback tests one PHPUnit process per
     * class; the states stay those of the shared run. Reasons with more tests come first, ties alphabetically.
     */
    public function testFallbackOptionsChooseTheTestsOfTheFallbackRunAndHowTheyAreRecorded(): void
    {
        $dir = $this->tmp . '/project';
        $this->fallbackProject($dir, 'phpunit.fallback-mutate.xml');
        $common = ['--no-progress', '--threads=2', '--filter=MixedSubject.php', '--log-json=' . $this->tmp . '/report.json'];
        self::assertSame(0, $this->runCli($common, $dir), $this->stderr);
        $truth = json_decode((string) file_get_contents($this->tmp . '/report.json'), true)['stats'];

        self::assertSame(0, $this->runCli([...$common, '--fallback=SharedTest::testAdd$', '--fallback=::testSeeded$'], $dir), $this->stderr);
        self::assertStringStartsWith("Fallback run: 9 tests (process isolation: 7, selected by --fallback: 2)\n\n", $this->stdout);
        self::assertSame($truth, json_decode((string) file_get_contents($this->tmp . '/report.json'), true)['stats']);
        $tests = $this->fallbackJson()['tests'];
        self::assertSame('selected by --fallback', $tests['Fixture\TestsFallbackMutate\SharedTest::testAdd']);
        self::assertSame('selected by --fallback', $tests['Fixture\TestsFallbackMutate\SharedTest::testSeeded with data set #0']);

        foreach ([[], ['--no-warm']] as $options) {
            self::assertSame(0, $this->runCli([...$common, '--fallback-all', ...$options], $dir), $this->stderr);
            self::assertStringStartsWith("Fallback run: 13 tests (process isolation: 7, --fallback-all: 6)\n\n", $this->stdout, implode(' ', $options));
            self::assertSame($truth, json_decode((string) file_get_contents($this->tmp . '/report.json'), true)['stats'], implode(' ', $options));
        }

        self::assertSame(0, $this->runCli([...$common, '--fallback-record=class'], $dir), $this->stderr);
        self::assertStringStartsWith("Fallback run: 7 tests (process isolation: 7)\n\n", $this->stdout);
        self::assertSame($truth, json_decode((string) file_get_contents($this->tmp . '/report.json'), true)['stats']);
        self::assertCount(2, glob($this->tmp . '/work/cache/fallback/record/[0-9]*', GLOB_ONLYDIR) ?: []);
    }

    /** PHPT tests are excluded, counted by kind before the mutation phase and named with --show-fallback and in fallback.json. */
    public function testExcludedTestsAreCountedAndNamed(): void
    {
        $dir = $this->tmp . '/project';
        $this->fallbackProject($dir, 'phpunit.fallback-phpt.xml');

        self::assertSame(0, $this->runCli(['--no-progress', '--filter=src-fallback/Subject.php', '--show-fallback'], $dir), $this->stderr);

        self::assertMatchesRegularExpression(
            '~^Fallback run: 0 tests; 1 tests excluded \(PHPT: 1\)\n  excluded: \S+/tests-fallback/phpt/triple\.phpt \(PHPT: runs in a process that cannot see mutants\)\n\n~',
            $this->stdout,
        );
        self::assertStringNotContainsString('Decided in the fallback run', $this->stdout);
        $json = $this->fallbackJson();
        self::assertSame([[], []], [$json['tests'], $json['mutants']]);
        self::assertSame(['PHPT: runs in a process that cannot see mutants'], array_values($json['excluded']));
        self::assertStringEndsWith('/tests-fallback/phpt/triple.phpt', (string) array_key_first($json['excluded']));
    }

    /**
     * A suite the shared process cannot run runs wholly in the fallback run: the one line names the one reason of all
     * its tests, which are not named one by one (the worker's lines about them are not shown).
     */
    public function testAWholeSuiteFallbackIsOneLineWithItsReason(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.extension-coverage.xml');

        self::assertSame(0, $this->runCli(['--no-progress', '--threads=2', '--filter=Calc.php'], $dir), $this->stderr);

        $reason = 'shared process not usable: the PHPUnit extension Fixture\Extension\RequiresCoverage, which requires'
            . ' code coverage collection; the PHPUnit extension Fixture\Extension\AlsoRequiresCoverage, which requires code'
            . ' coverage collection';
        self::assertStringStartsWith("Fallback run: 3 tests ($reason: 3)\n\n", $this->stdout);
        self::assertSame('', $this->stderr);
        self::assertSame(array_fill(0, 3, $reason), array_values($this->fallbackJson()['tests']));
    }

    /**
     * Over 200 tests recorded one PHPUnit process each, all of them (--fallback-all, or a suite the shared process cannot
     * run), get a hint naming --fallback-record=class; not with class, not for fewer tests or some only. Reasons with as
     * many tests are ordered alphabetically.
     */
    public function testManyTestsRecordedOneByOneGetAHint(): void
    {
        $command = new RunCommand(null, $this->capture(...), self::fixture());
        $print = new \ReflectionMethod($command, 'printFallback');
        $recording = static function (int $count, string $reason): array {
            $tests = [];
            for ($i = 0; $i < $count; $i++) {
                $tests["A\\T::test$i"] = ['class' => 'A\T', 'fallback' => $reason];
            }

            return ['tests' => $tests];
        };
        $hint = "Hint: the recording run started a PHPUnit process for each of the 201 tests in the fallback run;"
            . " --fallback-record=class starts one for each test class.\n";

        $this->stdout = '';
        $print->invoke($command, $recording(201, '--fallback-all'), false, true, 'test');
        self::assertSame("Fallback run: 201 tests (--fallback-all: 201)\n$hint", $this->stdout);

        $this->stdout = '';
        $print->invoke($command, $recording(201, 'shared process not usable: why'), false, false, 'test');
        self::assertSame("Fallback run: 201 tests (shared process not usable: why: 201)\n$hint", $this->stdout);

        foreach ([[201, true, 'class'], [200, true, 'test']] as [$count, $all, $granularity]) {
            $this->stdout = '';
            $print->invoke($command, $recording($count, '--fallback-all'), false, $all, $granularity);
            self::assertSame("Fallback run: $count tests (--fallback-all: $count)\n", $this->stdout, "$count $granularity");
        }

        $mixed = $recording(201, 'process isolation');
        $mixed['tests']['B\T::testShared'] = ['class' => 'B\T'];
        $this->stdout = '';
        $print->invoke($command, $mixed, false, false, 'test');
        self::assertSame("Fallback run: 201 tests (process isolation: 201)\n", $this->stdout);

        $ties = ['tests' => [
            'A\T::a' => ['fallback' => 'process isolation'],
            'A\T::b' => ['fallback' => '#[Repeat]'],
            'A\T::c' => ['fallback' => 'depends on a fallback test'],
            'A\T::d' => ['fallback' => 'process isolation'],
            'A\T::e' => ['fallback' => '#[Retry]'],
        ], 'excluded' => ['x.phpt' => 'PHPT: runs in a process that cannot see mutants']];
        $this->stdout = '';
        $print->invoke($command, $ties, false, false, 'test');
        self::assertSame(
            "Fallback run: 5 tests (process isolation: 2, #[Repeat]: 1, #[Retry]: 1, depends on a fallback test: 1); 1 tests excluded (PHPT: 1)\n",
            $this->stdout,
        );
    }

    /** An invalid --fallback pattern or --fallback-record value, or an empty pattern, stops the run before any work. */
    public function testInvalidFallbackOptionsExitWith3(): void
    {
        self::assertSame(3, $this->runCli(['--fallback=SharedTest::(']));
        self::assertStringStartsWith('The --fallback pattern SharedTest::( is not a valid regular expression: ', $this->stderr);
        self::assertSame(3, $this->runCli(['--fallback-record=method']));
        self::assertStringStartsWith("--fallback-record must be \"test\" or \"class\"\nUsage: strain ", $this->stderr);
        self::assertSame(3, $this->runCli(['--fallback=']));
        self::assertStringStartsWith("Unknown or malformed option --fallback=\nUsage: strain ", $this->stderr);
        self::assertSame(3, $this->runCli(['--show-fallback=yes']));
        self::assertDirectoryDoesNotExist($this->tmp . '/work');
    }

    /**
     * A fallback run's PHPUnit processes (PHPUnit's own and its child for an isolated test) do not have the report
     * descriptor of the mutation run: the worker has it on descriptor 9 and, when one of the descriptors below 9 is free
     * at its start, on one copy below 9; nothing that a fallback test's process descends from passes either on. That
     * holds for the fallback runs of the mutants (forked, phpunit.fallback-mutate.xml) and for the recording of a test
     * the mutation phase moves to the fallback run (proc_open, phpunit.warm.xml), whatever descriptors the run inherits.
     */
    public function testTheReportDescriptorNeverReachesAFallbackRun(): void
    {
        $this->assertTheReportReachesNoFallbackRun(null);
    }

    /**
     * With descriptors 3 to 8 already open when bin/strain starts (inherited, as on CI), the worker keeps no copy of the
     * report, as the copy would land on 10 or above, which the fallback runs do not close: the report reaches no
     * fallback run, and the run ends as usual.
     */
    public function testTheReportReachesNoFallbackRunWhenTheLowDescriptorsAreTaken(): void
    {
        if (!is_dir('/proc/self')) {
            self::markTestSkipped('needs /proc to see which descriptors are open');
        }
        $held = [];
        try {
            while (array_diff(range(3, 8), self::openDescriptors()) !== []) {
                $handle = fopen('/dev/null', 'r');
                self::assertIsResource($handle);
                $held[] = $handle;
                self::assertLessThan(64, count($held), 'cannot fill descriptors 3 to 8');
            }
            $this->assertTheReportReachesNoFallbackRun(false);
        } finally {
            array_map(fclose(...), $held);
        }
    }

    /**
     * @param bool|null $copy whether the worker must keep its copy of the report below 9; null = either, as the
     *                        descriptors this process inherited decide
     */
    private function assertTheReportReachesNoFallbackRun(?bool $copy): void
    {
        if (!is_dir('/proc/self')) {
            self::markTestSkipped('needs /proc to look at the descriptors of the processes');
        }
        $cases = [
            'phpunit.fallback-mutate.xml' => ['--no-progress', '--threads=2', '--filter=MixedSubject.php'],
            'phpunit.warm.xml' => ['--no-progress'],
        ];
        foreach ($cases as $config => $args) {
            $dir = $this->tmp . '/project-' . $config;
            $config === 'phpunit.warm.xml' ? $this->linkProject($dir, $config) : $this->fallbackProject($dir, $config);
            $fdsDir = $this->tmp . '/fds-' . $config;
            mkdir($fdsDir);

            [$code, , $err] = $this->strain($args, $dir, ['FIXTURE_FALLBACK_FDS' => $fdsDir]);

            self::assertSame(0, $code, "$config: $err");
            $outside = [];
            foreach (glob($fdsDir . '/fds.*') ?: [] as $file) {
                $fds = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
                // A process of a fallback run in the mutation phase, not the worker or one of its forks.
                if ($fds['mode'] === 'mutate' && $fds['chain'] > 0) {
                    $outside[] = $fds;
                }
            }
            self::assertNotSame([], $outside, $config);
            foreach ($outside as $fds) {
                $what = "$config: " . json_encode($fds, JSON_THROW_ON_ERROR);
                self::assertStringStartsWith('pipe:', (string) $fds['report'], $what);
                self::assertSame([], $fds['leaked'], $what);
                // Descriptor 9, and the copy the worker keeps for a write when none is free, if any, below 9.
                self::assertContains('9', $fds['inWorker'], $what);
                $copies = array_values(array_diff($fds['inWorker'], ['9']));
                self::assertLessThanOrEqual(1, count($copies), $what);
                foreach ($copies as $fd) {
                    self::assertLessThan(9, (int) $fd, $what);
                }
                if ($copy !== null) {
                    self::assertSame($copy, $copies !== [], $what);
                }
            }
        }
    }

    /** @return list<int> the descriptors open in this process */
    private static function openDescriptors(): array
    {
        return array_map('intval', array_map(basename(...), glob('/proc/self/fd/*') ?: []));
    }

    /** A worker ended by a signal is named, with exit code 2. */
    public function testAWorkerEndedByASignalIsNamed(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.php-output.xml');

        [$code, $out, $err] = $this->strain(['--no-progress'], $dir, ['FIXTURE_PHP_OUTPUT_END' => 'kill', 'FIXTURE_PHP_OUTPUT_END_IN' => 'record']);
        self::assertSame([2, '', "The recording run was ended by signal 9\n"], [$code, $out, $err]);

        [$code, $out, $err] = $this->strain(['--no-progress'], $dir, ['FIXTURE_PHP_OUTPUT_END' => 'kill']);
        self::assertSame([2, '', "The mutation run was ended by signal 9\n"], [$code, $out, $err]);
        self::assertFileExists($this->tmp . '/work/fallback.json');
        self::assertArrayNotHasKey('mutants', $this->fallbackJson());
    }

    /**
     * An early end of a worker (exit() in a test) is named with exit code 2, and the project's own shutdown functions
     * still run; also when one of them ends the process with exit code 0, or with 3, which a worker otherwise uses for
     * an unsupported environment or suite, and when the project left a line unfinished where the worker reports (in
     * record its stderr, which bin/strain shows as it is; in mutate the report descriptor, which the project does not
     * reach).
     */
    public function testAnEarlyEndLetsTheProjectsShutdownFunctionsRun(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.php-output.xml');
        $shutdown = $this->tmp . '/shutdown';
        $mutate = 'Mutation run failed: the PHP process ended before the run was complete (exit() or a fatal error in the'
            . ' bootstrap, a test or the code it runs).';
        $record = 'Recording run failed: the PHP process ended before the recording was complete (exit() or a fatal error'
            . ' in the bootstrap, a test or the code it runs).';

        $cases = [
            'mutate' => [[], "$mutate\n"],
            'mutate, the project exits 0' => [['FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT' => '0'], "$mutate\nThe mutation run wrote no results.\n"],
            'record' => [['FIXTURE_PHP_OUTPUT_END_IN' => 'record'], "$record\n"],
            'record, the project exits 0' => [['FIXTURE_PHP_OUTPUT_END_IN' => 'record', 'FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT' => '0'], "$record\nThe recording run wrote no recording.\n"],
            'mutate, the project exits 3' => [['FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT' => '3'], "$mutate\n"],
            'record, the project exits 3' => [['FIXTURE_PHP_OUTPUT_END_IN' => 'record', 'FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT' => '3'], "$record\n"],
            // The record worker reports on its stderr, where the project may have left a line unfinished.
            'record, a partial line, the project exits 3' => [['FIXTURE_PHP_OUTPUT_END_IN' => 'record', 'FIXTURE_PHP_OUTPUT_END_PARTIAL' => 'fixture: unfinished', 'FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT' => '3'], "fixture: unfinished$record\n"],
            'mutate, a partial line, the project exits 3' => [['FIXTURE_PHP_OUTPUT_END_PARTIAL' => 'fixture: unfinished', 'FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT' => '3'], "$mutate\n"],
        ];
        foreach ($cases as $name => [$env, $expected]) {
            @unlink($shutdown);
            [$code, $out, $err] = $this->strain(['--no-progress'], $dir, ['FIXTURE_PHP_OUTPUT_END' => 'exit', 'FIXTURE_PHP_OUTPUT_SHUTDOWN' => $shutdown, ...$env]);

            self::assertSame([2, '', $expected], [$code, $out, $err], $name);
            // The record worker ran it once; the mutate worker after the record worker, which ended normally.
            self::assertSame(str_starts_with($name, 'mutate') ? "ran\nran\n" : "ran\n", (string) @file_get_contents($shutdown), $name);
        }
    }

    /**
     * A fatal error of the worker after the tests ran, before it wrote its result (phpunit.late-fatal.xml: the recording
     * cannot be encoded), is named by the worker, with exit code 2, on every configuration.
     */
    public function testAFatalErrorOfTheWorkerAfterTheTestsIsNamed(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.late-fatal.xml');
        foreach (['display_errors=1' => "display_errors=1\nlog_errors=0\n", 'log_errors=1' => "display_errors=0\nlog_errors=1\nerror_log=\n"] as $name => $ini) {
            [$code, $out, $err] = $this->strain(['--no-progress'], $dir, [], $ini);

            self::assertSame([2, ''], [$code, $out], "$name:\n$err");
            self::assertMatchesRegularExpression(
                '~^Recording run failed: the PHP process ended before the recording was complete \(a fatal error after the'
                    . ' tests ran\)\. Fatal error: Uncaught JsonException: Malformed UTF-8 characters, possibly incorrectly'
                    . ' encoded in (\S+)\.php:(\d+) in \1\.php on line \2\.$~m',
                $err,
                $name,
            );
        }
    }

    /**
     * A worker that ends with an exit code of its own and no word of its own (here a fatal error in a shutdown function
     * of the project, after the worker wrote its result) is named by the step, with exit code 2; of the recording run,
     * the end of what it printed is shown.
     */
    public function testAWorkerThatEndsWithoutAWordIsNamed(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.php-output.xml');
        $env = ['FIXTURE_PHP_OUTPUT_SHUTDOWN' => $this->tmp . '/shutdown', 'FIXTURE_PHP_OUTPUT_SHUTDOWN_EXIT' => 'fatal'];

        [$code, $out, $err] = $this->strain(['--no-progress'], $dir, [...$env, 'FIXTURE_PHP_OUTPUT_END_IN' => 'record']);
        self::assertSame([2, ''], [$code, $out], $err);
        self::assertStringContainsString("The recording run ended with exit code 255 without a message of its own. The end of its output:\n", $err);
        self::assertStringContainsString('fixture: the last line before the fatal error', $err);
        self::assertStringContainsString('Allowed memory size of 33554432 bytes exhausted', $err);
        // Out of memory: how to give the workers more.
        self::assertStringContainsString('Raise it in an ini file, for example memory_limit=512M', $err);

        [$code, $out, $err] = $this->strain(['--no-progress'], $dir, $env);
        self::assertSame([2, '', "The mutation run ended with exit code 255 without a message of its own.\n"], [$code, $out, $err]);
    }

    /**
     * bin/strain raises its own memory_limit to 1536M when it is lower, as Composer does: it reads the whole recording,
     * which can need more than the tests. The workers keep the project's, which is part of how its tests behave.
     */
    public function testTheFrontEndRaisesItsOwnMemoryLimitOnly(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.php-output.xml');
        $log = $this->tmp . '/memory-limit';
        $prepend = dirname(__DIR__) . '/fixtures/front-end/memory-limit-prepend.php';

        foreach (['64M' => '1536M', '2G' => '2G', '-1' => '-1'] as $limit => $frontEnd) {
            @unlink($log);
            [$code, , $err] = $this->strain(['--no-progress'], $dir, ['STRAIN_TEST_MEMORY_LIMIT' => $log], "memory_limit=$limit
auto_prepend_file=$prepend
");

            self::assertSame(0, $code, $err);
            $seen = array_count_values(array_filter(explode("\n", (string) file_get_contents($log))));
            ksort($seen);
            self::assertSame(["strain $frontEnd" => 1, "strain-worker $limit" => 3], $seen, (string) $limit);
        }
    }

    /** A fatal error of bin/strain itself ends the run with exit code 2 and names the error. */
    public function testAFatalErrorOfTheFrontEndEndsWithExitCode2(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.php-output.xml');

        [$code, , $err] = $this->strain(['--no-progress'], $dir, [], 'auto_prepend_file=' . dirname(__DIR__) . "/fixtures/front-end/fatal-prepend.php\n");

        self::assertSame(2, $code, $err);
        self::assertMatchesRegularExpression(
            '~^php-strain failed: Fatal error: Uncaught Error: Call to undefined method Strain\\\\Config\\\\InfectionConfig::load\(\)'
                . ' in \S+/src/Cli/RunCommand\.php:\d+ in \S+/src/Cli/RunCommand\.php on line \d+\.$~m',
            $err,
        );
    }

    /**
     * A mutation run that ended with exit code 0 and wrote its results, but whose list of the mutants a fallback run
     * decided cannot be read (here a shutdown function of the project wrote over it), is named as such, exit 2.
     */
    public function testAnUnreadableListOfFallbackMutantsIsNamed(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.php-output.xml');

        foreach (['{"not": "a list"}', 'not json'] as $content) {
            [$code, $out, $err] = $this->strain(['--no-progress'], $dir, [
                'FIXTURE_PHP_OUTPUT_SHUTDOWN' => $this->tmp . '/shutdown',
                'FIXTURE_PHP_OUTPUT_SHUTDOWN_FALLBACK_MUTANTS' => $content,
            ]);

            self::assertSame(2, $code, $content);
            self::assertSame('', $out, $content);
            self::assertMatchesRegularExpression(
                '~^The mutation run ended with exit code 0, but its list of the mutants decided in the fallback run, \S+/fallback-mutants\.json, is not a JSON list of mutant ids\.\n\z~',
                $err,
                $content,
            );
        }
    }

    /**
     * A mutation phase that fails once its warm-up has used up every descriptor (the worker can open nothing, also not
     * the copy of its report descriptor it opens for each write) still says why: the worker writes over the one copy it
     * keeps for that. Which class PHPUnit then cannot load differs by major. The worker keeps that copy only below 9,
     * that is when one of descriptors 0 to 8 is free at its start; with 3 to 8 taken (inherited, as on CI) it keeps
     * none, and the message may be lost (it still comes when a descriptor is free again by the time it is written), as
     * the README says: the run still ends with exit code 2 either way, and bin/strain then says that the step ended
     * without a message.
     */
    public function testAFailureWithNoFreeDescriptorIsStillReported(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.php-output.xml');
        $run = fn (): array => $this->strain(['--no-progress'], $dir, ['FIXTURE_PHP_OUTPUT_END' => 'exhaust']);
        $reported = static function (array $result, bool $mayBeLost): void {
            [$code, $out, $err] = $result;
            self::assertSame([2, ''], [$code, $out], $err);
            // A lost message leaves bin/strain's own word that the step ended without one.
            if (!$mayBeLost || $err !== "The mutation run ended with exit code 2 without a message of its own.\n") {
                self::assertMatchesRegularExpression('/^Mutation run failed: \S.*\n\z/', $err);
            }
        };

        if (!is_dir('/proc/self')) {
            // Which descriptors the worker inherits cannot be seen: the message may be lost.
            $reported($run(), true);
            self::markTestIncomplete('needs /proc to tell whether the worker keeps its copy of the report');
        }
        // bin/strain and its worker inherit this process's descriptors, and the worker has those bin/strain opened for
        // it besides, so what is free here is only an upper bound of what is free there: on a CI runner, which starts
        // the tests with more descriptors open, the worker found none of 0 to 8 free although this process had some.
        $taken = array_diff(range(3, 8), self::openDescriptors()) === [];
        $reported($run(), $taken || getenv('CI') !== false);

        $held = [];
        try {
            while (array_diff(range(3, 8), self::openDescriptors()) !== []) {
                $handle = fopen('/dev/null', 'r');
                self::assertIsResource($handle);
                $held[] = $handle;
                self::assertLessThan(64, count($held), 'cannot fill descriptors 3 to 8');
            }
            $reported($run(), true);
        } finally {
            array_map(fclose(...), $held);
        }
    }

    /** @param list<string> $args */
    private function runCli(array $args, ?string $project = null): int
    {
        $this->stdout = $this->stderr = '';
        $command = new RunCommand(null, $this->capture(...), $project ?? self::fixture());

        return $command->run(['--tmp-dir=' . $this->tmp . '/work', ...$args]);
    }

    /**
     * Runs bin/strain in $cwd as a user would, with $env added to the environment and $ini as an extra php.ini file
     * that every PHP process of the run reads (PHP_INI_SCAN_DIR, after the usual ones).
     *
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function strain(array $args, string $cwd, array $env = [], ?string $ini = null): array
    {
        if ($ini !== null) {
            $iniDir = $this->tmp . '/ini-' . bin2hex(random_bytes(4));
            mkdir($iniDir);
            file_put_contents($iniDir . '/strain-test.ini', $ini);
            // The leading separator keeps the compiled-in scan directory (the extensions' ini files).
            $env['PHP_INI_SCAN_DIR'] = PATH_SEPARATOR . $iniDir;
        }
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/strain', '--tmp-dir=' . $this->tmp . '/work', ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $env + getenv(),
        );
        self::assertIsResource($process);
        $out = $err = '';
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        while (!feof($pipes[1]) || !feof($pipes[2])) {
            $read = array_filter([$pipes[1], $pipes[2]], static fn ($pipe): bool => !feof($pipe));
            $write = $except = null;
            if (stream_select($read, $write, $except, 1) === false) {
                break;
            }
            foreach ($read as $pipe) {
                $chunk = (string) fread($pipe, 65536);
                $pipe === $pipes[1] ? $out .= $chunk : $err .= $chunk;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    /** @return array<string, mixed> <work dir>/fallback.json */
    private function fallbackJson(): array
    {
        return json_decode((string) file_get_contents($this->tmp . '/work/fallback.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** The id of the $mutator mutant on the (last) line of src-fallback/MixedSubject.php that contains $needle, as compiled in the work directory. */
    private function mutantOn(string $needle, string $mutator): int
    {
        $source = self::fixture() . '/src-fallback/MixedSubject.php';
        $line = null;
        foreach (file($source) ?: [] as $i => $text) {
            if (str_contains($text, $needle)) {
                $line = $i + 1;
            }
        }
        $manifest = json_decode((string) file_get_contents($this->tmp . '/work/cache/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['mutants'] as $mutant) {
            if ($mutant['line'] === $line && $mutant['mutator'] === $mutator && str_ends_with($mutant['file'], '/MixedSubject.php')) {
                return $mutant['id'];
            }
        }
        self::fail("no $mutator mutant on the line containing $needle");
    }

    /** A project linked to the fixture (see linkProject()) that mutates src-fallback/. */
    private function fallbackProject(string $dir, string $phpunit): void
    {
        $this->linkProject($dir, $phpunit, '{"source": {"directories": ["src-fallback"]}, "phpUnit": {"configDir": "."}, "timeout": 10}');
    }

    private function capture(string $text, bool $error): void
    {
        $error ? $this->stderr .= $text : $this->stdout .= $text;
    }

    private static function fixture(): string
    {
        return dirname(__DIR__) . '/fixtures/project';
    }

    private static function notCovered(string $summary): int
    {
        self::assertSame(1, preg_match('/(\d+) not covered/', $summary, $m));

        return (int) $m[1];
    }

    /** A project with two classes that keep what they computed in a static property, one Plus mutant in each. */
    private function staticCacheProject(string $dir): void
    {
        $this->shortCircuitProject($dir);
        unlink($dir . '/src/T.php');
        unlink($dir . '/tests/TTest.php');
        file_put_contents($dir . '/infection.json', '{"source": {"directories": ["src"]}, "mutators": {"@default": false, "Plus": true, "Identical": true}}');
        foreach (['Rates', 'Labels', 'Once'] as $class) {
            file_put_contents("$dir/src/$class.php", <<<PHP
                <?php

                declare(strict_types=1);

                namespace Fixture;

                final class $class
                {
                    private static ?int \$value = null;

                    public static function get(): int
                    {
                        return self::\$value ??= self::compute(2, 1);
                    }

                    private static function compute(int \$a, int \$b): int
                    {
                        return \$a + \$b;
                    }
                }
                PHP);
        }
        file_put_contents($dir . '/src/Names.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Fixture;

            final class Names
            {
                private static ?string $name = null;

                public static function get(): string
                {
                    if (self::$name === null) {
                        self::$name = 'a';
                    }

                    return self::$name;
                }
            }
            PHP);
        file_put_contents($dir . '/tests/OnceTest.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Fixture\Tests;

            use Fixture\Names;
            use Fixture\Once;
            use PHPUnit\Framework\Attributes\DataProvider;
            use PHPUnit\Framework\TestCase;

            final class OnceTest extends TestCase
            {
                /** The first to ask, so the only one the recording sees computing the value. */
                public function testIsANumber(): void
                {
                    self::assertIsInt(Once::get());
                }

                public function testValue(): void
                {
                    self::assertSame(3, Once::get());
                }

                public static function randomNames(): array
                {
                    return ['set ' . bin2hex(random_bytes(8)) => [1]];
                }

                #[DataProvider('randomNames')]
                public function testRandomName(int $one): void
                {
                    self::assertSame(1, $one);
                }

                public function testName(): void
                {
                    self::assertSame('a', Names::get());
                }
            }
            PHP);
        file_put_contents($dir . '/tests/CacheTest.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Fixture\Tests;

            use Fixture\Labels;
            use Fixture\Rates;
            use PHPUnit\Framework\TestCase;

            final class CacheTest extends TestCase
            {
                private static bool $ready = false;

                public function testRate(): void
                {
                    self::assertSame(3, Rates::get());
                }

                public function testSetsUp(): void
                {
                    self::$ready = true;
                    self::assertTrue(self::$ready);
                }

                /** Needs testSetsUp() and does not say so; it does not look at the label. */
                public function testLabel(): void
                {
                    self::assertTrue(self::$ready);
                    self::assertIsInt(Labels::get());
                }
            }
            PHP);
    }

    /** A project whose only test leaves the unevaluated branches of one statement uncovered. */
    private function shortCircuitProject(string $dir): void
    {
        mkdir($dir . '/src', 0777, true);
        mkdir($dir . '/tests');
        // The fixture project's vendor (the PHPUnit STRAIN_FIXTURE_PHPUNIT chose), not the tool's.
        symlink(self::fixture() . '/vendor', $dir . '/vendor');
        copy(self::fixture() . '/phpunit.xml', $dir . '/phpunit.xml');
        copy(self::fixture() . '/bootstrap.php', $dir . '/bootstrap.php');
        file_put_contents($dir . '/infection.json', '{"source": {"directories": ["src"]}}');
        file_put_contents($dir . '/src/T.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Fixture;

            final class T
            {
                public function pick(bool $a, int $b): array
                {
                    return [
                        $b + 1,
                        $a ? $b + 2 : $b + 3,
                        $a || $b > 5,
                        $a ?: $b - 4,
                    ];
                }
            }
            PHP);
        file_put_contents($dir . '/tests/TTest.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Fixture\Tests;

            use Fixture\T;
            use PHPUnit\Framework\TestCase;

            final class TTest extends TestCase
            {
                public function testPick(): void
                {
                    self::assertSame([2, 3, true, true], (new T())->pick(true, 1));
                }
            }
            PHP);
    }

    /**
     * A project made of symlinks to the fixture whose phpunit.xml is another of its configurations,
     * with the fixture's infection.json5 or the given configuration.
     */
    private function linkProject(string $dir, string $phpunit, ?string $infectionJson = null): void
    {
        mkdir($dir);
        foreach (array_diff(scandir(self::fixture()), ['.', '..', 'phpunit.xml', 'infection.json5']) as $name) {
            symlink(self::fixture() . '/' . $name, $dir . '/' . $name);
        }
        $infectionJson === null
            ? symlink(self::fixture() . '/infection.json5', $dir . '/infection.json5')
            : file_put_contents($dir . '/infection.json', $infectionJson);
        symlink(self::fixture() . '/' . $phpunit, $dir . '/phpunit.xml');
    }
}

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
     * A test that fails its check after the warm-up moves to the fallback run: the output names it with its reason, and
     * the run ends with its summary.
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
        self::assertFileExists($this->tmp . '/report.json');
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
                    . ' allocate \d+ bytes\) in \S+/tests-php-output/PhpOutputTest\.php on line \d+\.\n\z~',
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
        self::assertSame(3, (new RunCommand(null, $this->capture(...), $this->tmp))->run([]));
        self::assertStringContainsString('infection.json5', $this->stderr);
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

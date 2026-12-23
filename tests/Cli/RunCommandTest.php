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

    /** A failed check after the warm-up leaves no summary and no report behind. */
    public function testFailingCheckAfterTheWarmUpExitsWith2WithoutSummaryOrReport(): void
    {
        $dir = $this->tmp . '/project';
        $this->linkProject($dir, 'phpunit.warm.xml');

        $code = $this->runCli(['--no-progress', '--log-json=' . $this->tmp . '/report.json'], $dir);

        self::assertSame(2, $code, $this->stderr);
        self::assertStringContainsString('Fixture\TestsWarm\WarmTest::testAddRegistersOnce', $this->stderr);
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

    public function testInvalidOptionAndMissingConfigurationExitWith3(): void
    {
        self::assertSame(3, $this->runCli(['--bogus']));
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
        foreach (['src', 'tests', 'tests-outcomes', 'tests-warm', 'bootstrap.php', 'vendor'] as $name) {
            symlink(self::fixture() . '/' . $name, $dir . '/' . $name);
        }
        $infectionJson === null
            ? symlink(self::fixture() . '/infection.json5', $dir . '/infection.json5')
            : file_put_contents($dir . '/infection.json', $infectionJson);
        symlink(self::fixture() . '/' . $phpunit, $dir . '/phpunit.xml');
    }
}

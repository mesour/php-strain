<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use Strain\Runtime\RecordRun;
use Strain\Tests\Support\FixturePhpunit;

/**
 * Compiles the fixture project into a temporary cache and runs bin/strain-worker over it,
 * so the whole chain compiler -> interceptor -> adapter -> recording is exercised in a fresh process.
 */
final class RecordRunTest extends TestCase
{
    private const CALC = 'Fixture\Tests\CalcTest';

    private string $cache = '';

    /** @var list<array<string, mixed>> */
    private array $mutants = [];

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/strain-record-' . bin2hex(random_bytes(4));
        mkdir($this->cache);
        $root = self::root();
        file_put_contents($this->cache . '/sources.txt', $root . '/tests/fixtures/project/src/Calc.php' . "\n");
        file_put_contents($this->cache . '/settings.json', '{"@default": true}');

        [$code, $out, $err] = self::php([
            $root . '/bin/strain-compile', $this->cache . '/cache', $this->cache . '/sources.txt', $this->cache . '/settings.json',
        ]);
        self::assertSame(0, $code, "compile failed:\n$out\n$err");
        $this->mutants = json_decode((string) file_get_contents($this->cache . '/cache/manifest.json'), true)['mutants'];
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->cache);
    }

    /** writeJson() writes what json_encode() gives with the worker's flags, in pieces. */
    public function testWriteJsonWritesWhatJsonEncodeGives(): void
    {
        $data = [
            'tests' => [
                'A\\B::test with data set "x/y"' => ['points' => [1, 2, 3], 'probes' => [], 'ms' => 1.5, 'depends' => ['é']],
                '12' => ['points' => [], 'fallback' => null],
                7 => [[]],
            ],
            'classes' => [],
            'outsidePoints' => [4, 5],
            'randomSeed' => 42,
            'list' => [['a' => 1], [2, 3]],
            'sparse' => [1 => 'one', 3 => 'three'],
        ];
        $file = $this->cache . '/data.json';
        foreach ([0, JSON_FORCE_OBJECT] as $flags) {
            foreach ([$data, [], [1, 2], [3 => [1]]] as $value) {
                self::assertTrue(RecordRun::writeJson($file, $value, $flags));
                self::assertSame(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | $flags), file_get_contents($file));
            }
        }
        self::assertSame(['data.json'], array_values(array_diff(scandir($this->cache), ['.', '..', 'cache', 'sources.txt', 'settings.json'])));

        self::assertFalse(RecordRun::writeJson($this->cache . '/missing/data.json', $data));
        try {
            RecordRun::writeJson($file, ['tests' => ["\xff" => []]]);
            self::fail('no JsonException');
        } catch (\JsonException) {
        }
        // Neither leaves its temporary file behind; the file written before stays.
        self::assertSame(['data.json'], array_values(array_diff(scandir($this->cache), ['.', '..', 'cache', 'sources.txt', 'settings.json'])));
        self::assertSame(json_encode([3 => [1]], JSON_FORCE_OBJECT), file_get_contents($file));
    }

    /** The JSON of a large recording is never held whole: the peak stays far below that of json_encode(). */
    public function testWriteJsonDoesNotHoldTheWholeJson(): void
    {
        $tests = [];
        for ($i = 0; $i < 2000; $i++) {
            $tests["Fixture\\T::test$i"] = ['points' => range($i, $i + 400), 'probes' => range(1, 50), 'ms' => 1.25];
        }
        $recording = ['tests' => $tests, 'outsidePoints' => []];
        $file = $this->cache . '/recording.json';

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $json = json_encode($recording, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $whole = memory_get_peak_usage() - $base;
        unset($json);

        memory_reset_peak_usage();
        $base = memory_get_usage();
        self::assertTrue(RecordRun::writeJson($file, $recording));
        $pieces = memory_get_peak_usage() - $base;

        self::assertGreaterThan(2 * 1024 * 1024, $whole);
        self::assertLessThan($whole / 10, $pieces, "whole: $whole, in pieces: $pieces");
    }

    public function testRecordsPointsProbesAndDurationsPerTest(): void
    {
        $recording = $this->record('phpunit.xml');

        $test = $recording['tests'][self::CALC . '::testAdd'];
        self::assertSame(self::CALC, $test['class']);
        self::assertGreaterThan(0, $test['ms']);
        self::assertSame($this->idsOnLine('return $a + $b;'), $test['points']);
        self::assertNotSame([], $test['points']);
        self::assertNotSame([], $test['probes']);

        // A test that never reaches Calc records nothing, and dependencies are carried over.
        $consumer = $recording['tests']['Fixture\Tests\DependsTest::testConsumer'];
        self::assertSame([], $consumer['points']);
        self::assertSame(['Fixture\Tests\DependsTest::testProducer'], $consumer['depends']);
    }

    public function testShortCircuitedExpressionIsProbeHitButNotPointHit(): void
    {
        $recording = $this->record('phpunit.xml');
        $test = $recording['tests'][self::CALC . '::testBothIsFalseWhenFirstIsFalse'];

        $skipped = array_values(array_filter(
            $this->mutantsOnLine('return $a && ($b === true);'),
            static fn (array $m): bool => str_starts_with($m['mutator'], 'Identical'),
        ));
        self::assertNotSame([], $skipped, 'the fixture must have mutants on the short-circuited operand');
        foreach ($skipped as $m) {
            self::assertContains($m['probe'], $test['probes'], $m['mutator']);
            self::assertNotContains($m['id'], $test['points'], $m['mutator']);
        }

        $evaluated = array_values(array_filter(
            $this->mutantsOnLine('return $a && ($b === true);'),
            static fn (array $m): bool => $m['mutator'] === 'LogicalAnd',
        ));
        self::assertNotSame([], $evaluated);
        self::assertContains($evaluated[0]['id'], $test['points']);
    }

    public function testPointsReachedOnlyOutsideTestsAreReportedSeparately(): void
    {
        $recording = $this->record('phpunit.xml');

        $outside = $this->idsOnLine('return $a * 2;');
        self::assertNotSame([], $outside);
        self::assertSame($outside, array_values(array_intersect($recording['outsidePoints'], $outside)));
        foreach ($recording['tests'] as $id => $test) {
            self::assertSame([], array_intersect($outside, $test['points']), $id);
        }
    }

    /** The output does not depend on the order in which points and probes were reached (ClassHooksTest reaches max() after the provider reached double()). */
    public function testPointsProbesAndOutsidePointsAreAscending(): void
    {
        $recording = $this->record('phpunit.xml');

        $sorted = static function (array $numbers): array {
            sort($numbers);

            return $numbers;
        };
        self::assertNotSame([], $recording['outsidePoints']);
        self::assertSame($sorted($recording['outsidePoints']), $recording['outsidePoints']);
        foreach ($recording['tests'] as $id => $test) {
            self::assertSame($sorted($test['points']), $test['points'], $id);
            self::assertSame($sorted($test['probes']), $test['probes'], $id);
        }
    }

    public function testFailingBaselineExitsWithCode2AndNamesTheTests(): void
    {
        [$code, , $err] = $this->worker('phpunit.outcomes.xml');

        self::assertSame(2, $code);
        self::assertStringContainsString('OutcomesTest::testFails', $err);
        self::assertStringContainsString('OutcomesTest::testThrows', $err);
        self::assertStringContainsString('OutcomesTest::testTriggersWarning', $err);
        self::assertStringNotContainsString('OutcomesTest::testPasses', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/recording.json');
    }

    /**
     * A test that ends the process makes the recording fail with a reason, on every PHPUnit major: PHPUnit 10 and 11
     * themselves then exit 0 without a result, PHPUnit 12 exits 2 (its ShutdownHandler) without saying so outside its output.
     */
    public function testTestThatEndsTheProcessFailsTheRecordingAndSaysSo(): void
    {
        [$code, $out, $err] = $this->worker('phpunit.ends-process.xml');

        self::assertSame(2, $code, "$out\n$err");
        self::assertSame('', $out);
        self::assertStringContainsString('Recording run failed: the PHP process ended before the recording was complete', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/recording.json');
    }

    /** A fatal error that ends the recording is named with its file and line, as PHP itself prints it. */
    public function testFatalErrorThatEndsTheRecordingIsNamed(): void
    {
        [$code, $out, $err] = $this->worker('phpunit.fatal.xml');

        self::assertSame(2, $code, "$out\n$err");
        self::assertStringContainsString('Recording run failed: the PHP process ended before the recording was complete', $err);
        self::assertMatchesRegularExpression(
            '~Allowed memory size of 33554432 bytes exhausted \\(tried to allocate \\d+ bytes\\) in \\S+/tests-fatal/FatalTest\\.php on line 15~',
            $err,
        );
        self::assertFileDoesNotExist($this->cache . '/cache/recording.json');
    }

    public function testPointReachedByProviderAndTestIsStillAttributedToTheTest(): void
    {
        $recording = $this->record('phpunit.xml');

        $add = $this->idsOnLine('return $a + $b;');
        self::assertSame($add, array_values(array_intersect($recording['outsidePoints'], $add)), 'the provider reaches add()');
        self::assertSame($add, $recording['tests'][self::CALC . '::testAdd']['points']);
    }

    public function testRelativeCacheDirDoesNotWriteIntoTheProject(): void
    {
        $project = self::root() . '/tests/fixtures/project';
        [$code, $out, $err] = self::php([
            self::root() . '/bin/strain-worker', 'record', $project, 'phpunit.xml', 'cache',
        ], ['-d', 'opcache.enable_cli=0'], $this->cache);

        self::assertSame(0, $code, "$out\n$err");
        self::assertFileExists($this->cache . '/cache/recording.json');
        self::assertFileDoesNotExist($project . '/cache/recording.json');
        self::assertSame([], glob($project . '/*.tmp'));
    }

    public function testUnreadablePhpunitConfigurationExitsWithCode2(): void
    {
        [$code, , $err] = $this->worker('does-not-exist.xml');

        self::assertSame(2, $code);
        self::assertStringContainsString('phpunit configuration', $err);
    }

    public function testBrokenPhpunitConfigurationExitsWithCode2NotAFatal(): void
    {
        file_put_contents($this->cache . '/broken.xml', '<phpunit><nope');
        [$code, , $err] = $this->worker($this->cache . '/broken.xml');

        self::assertSame(2, $code);
        self::assertStringContainsString('Recording run failed', $err);
    }

    public function testMalformedManifestEntryExitsWithCode2(): void
    {
        $file = $this->cache . '/cache/manifest.json';
        $manifest = json_decode((string) file_get_contents($file), true);
        $manifest['files'][array_key_first($manifest['files'])] = ['mutate' => 'x'];
        file_put_contents($file, json_encode($manifest));
        [$code, , $err] = $this->worker('phpunit.xml');

        self::assertSame(2, $code);
        self::assertStringContainsString('Malformed manifest entry', $err);
    }

    /**
     * Another `file` wrapper registered after the tool's (here in the bootstrap) serves the original
     * sources, so their mutants would all look uncovered; the run stops and names the files instead.
     */
    public function testSourcesLoadedAroundTheInterceptorStopTheRun(): void
    {
        [$code, , $err] = $this->worker('phpunit.foreign-wrapper.xml');

        self::assertSame(2, $code, $err);
        self::assertStringContainsString(self::root() . '/tests/fixtures/project/src/Calc.php', $err);
        self::assertStringContainsString('stream wrapper', $err);
        self::assertFileDoesNotExist($this->cache . '/cache/recording.json');
    }

    /**
     * A project's autoloader can load sources as it is included (Composer's `files`), so the
     * interceptor must be in place before it.
     */
    public function testSourcesTheProjectAutoloaderLoadsEagerlyAreServed(): void
    {
        $project = $this->cache . '/eager';
        mkdir($project . '/src', 0777, true);
        mkdir($project . '/vendor');
        mkdir($project . '/tests');
        file_put_contents($project . '/src/Early.php', "<?php\nnamespace EagerFixture;\nfinal class Early { public function add(int \$a, int \$b): int { return \$a + \$b; } }\n");
        file_put_contents($project . '/vendor/autoload.php', sprintf(
            "<?php\nrequire_once %s;\nrequire_once __DIR__ . '/../src/Early.php';\n",
            // The fixture project's vendor, so the project runs the PHPUnit STRAIN_FIXTURE_PHPUNIT chose.
            var_export(self::root() . '/tests/fixtures/project/vendor/autoload.php', true),
        ));
        file_put_contents($project . '/tests/EarlyTest.php', "<?php\nfinal class EarlyTest extends \\PHPUnit\\Framework\\TestCase { public function testAdd(): void { self::assertSame(5, (new \\EagerFixture\\Early())->add(2, 3)); } }\n");
        file_put_contents($project . '/phpunit.xml', '<phpunit bootstrap="vendor/autoload.php"><testsuites><testsuite name="t"><directory>tests</directory></testsuite></testsuites></phpunit>');
        file_put_contents($this->cache . '/eager.txt', realpath($project . '/src/Early.php') . "\n");
        [$code, $out, $err] = self::php([self::root() . '/bin/strain-compile', $this->cache . '/eager-cache', $this->cache . '/eager.txt', $this->cache . '/settings.json']);
        self::assertSame(0, $code, "$out\n$err");
        $plus = array_values(array_filter(
            json_decode((string) file_get_contents($this->cache . '/eager-cache/manifest.json'), true)['mutants'],
            static fn (array $m): bool => $m['mutator'] === 'Plus',
        ));
        self::assertCount(1, $plus);

        [$code, $out, $err] = self::php(
            [self::root() . '/bin/strain-worker', 'record', $project, 'phpunit.xml', $this->cache . '/eager-cache'],
            ['-d', 'opcache.enable_cli=0'],
        );

        self::assertSame(0, $code, "$out\n$err");
        $recording = json_decode((string) file_get_contents($this->cache . '/eager-cache/recording.json'), true);
        self::assertContains($plus[0]['id'], $recording['tests']['EarlyTest::testAdd']['points']);
    }

    /**
     * The suite factory the adapter picks comes from the running copy of the tool, also when the project's autoloader
     * (registered after the runtime's, and prepended, as Composer's is) knows the classes from another copy, as a project
     * that has php-strain installed while a clone runs it does; here that copy's classes refuse to be used.
     */
    public function testTheSuiteFactoryComesFromTheRunningCopy(): void
    {
        $project = $this->cache . '/other-copy';
        mkdir($project . '/vendor', 0777, true);
        mkdir($project . '/other');
        foreach (['SuiteFactory' => 'interface SuiteFactory {}', 'SuiteFactory10' => 'final class SuiteFactory10 { public function __construct() { throw new \\LogicException("SuiteFactory10 of another copy"); } }', 'SuiteFactory13' => 'final class SuiteFactory13 { public function __construct() { throw new \\LogicException("SuiteFactory13 of another copy"); } }'] as $class => $code) {
            file_put_contents("$project/other/$class.php", "<?php\nnamespace Strain\\Runtime;\n$code\n");
        }
        file_put_contents($project . '/vendor/autoload.php', sprintf(
            <<<'PHP'
                <?php
                require_once %s;
                spl_autoload_register(static function (string $class): void {
                    if (str_starts_with($class, 'Strain\\Runtime\\SuiteFactory')) {
                        require __DIR__ . '/../other/' . substr($class, strlen('Strain\\Runtime\\')) . '.php';
                    }
                }, prepend: true);
                PHP,
            // The fixture project's vendor, so the project runs the PHPUnit STRAIN_FIXTURE_PHPUNIT chose.
            var_export(self::root() . '/tests/fixtures/project/vendor/autoload.php', true),
        ));
        foreach (['src', 'tests', 'bootstrap.php', 'phpunit.xml'] as $entry) {
            symlink(self::root() . '/tests/fixtures/project/' . $entry, $project . '/' . $entry);
        }

        [$code, $out, $err] = self::php(
            [self::root() . '/bin/strain-worker', 'record', $project, 'phpunit.xml', $this->cache . '/cache'],
            ['-d', 'opcache.enable_cli=0'],
        );

        self::assertSame(0, $code, "$out\n$err");
        self::assertFileExists($this->cache . '/cache/recording.json');
    }

    /**
     * Tests in their own process (here every test, by processIsolation="true") are recorded in the fallback run, each
     * named with its reason; a PHPT test takes no part, named with its reason too.
     */
    public function testIsolatedAndPhptTestsAreRecordedWithTheirReasons(): void
    {
        $recording = $this->record('phpunit.unsupported.xml');

        $reasons = array_map(static fn (array $test): ?string => $test['fallback'] ?? null, $recording['tests']);
        ksort($reasons);
        self::assertSame(
            [
                'Fixture\TestsUnsupported\IsolatedClassTest::testAdd' => 'process isolation',
                'Fixture\TestsUnsupported\IsolatedTest::testAdd' => 'process isolation',
                'Fixture\TestsUnsupported\IsolatedTest::testAddInItsOwnProcess' => 'process isolation',
            ],
            $reasons,
        );
        self::assertSame($this->idsOnLine('return $a + $b;'), $recording['tests']['Fixture\TestsUnsupported\IsolatedTest::testAdd']['points']);
        self::assertSame(
            [self::root() . '/tests/fixtures/project/tests-unsupported/add.phpt' => 'PHPT: runs in a process that cannot see mutants'],
            $recording['excluded'],
        );
    }

    /**
     * A suite that cannot even be built without its PHPUnit extension (phpunit.extension-build.xml: the extension's
     * bootstrap declares the class the test extends) records from PHPUnit 11 on, which bootstraps the extensions before
     * it builds the suite, as php-strain does then. PHPUnit 10.5 builds the suite first and fails to load the test
     * file; so does php-strain on 10.5, and the recording run fails (exit 2) naming the class that is missing.
     */
    public function testASuiteThatCannotBeBuiltWithoutItsExtensionRecordsWherePhpunitBootstrapsItFirst(): void
    {
        [$code, $out, $err] = $this->worker('phpunit.extension-build.xml');

        if (FixturePhpunit::major() === 10) {
            self::assertSame(2, $code, "$out\n$err");
            self::assertStringStartsWith('Recording run failed: ', $err);
            self::assertStringContainsString('Fixture\TestsExtensionBuild\ProvidedTestCase', $err);
            self::assertFileDoesNotExist($this->cache . '/cache/recording.json');

            return;
        }
        self::assertSame(0, $code, "$out\n$err");
        self::assertSame('', $out . $err);
        self::assertSame(
            ['Fixture\TestsExtensionBuild\NeedsExtensionTest::testAdd'],
            array_keys(json_decode((string) file_get_contents($this->cache . '/cache/recording.json'), true)['tests']),
        );
    }

    /**
     * Extensions that require code coverage collection, which the shared process does not do, no longer refuse the
     * suite: every test is recorded in the fallback run, with the reason naming each extension, and none in the shared
     * process (see tests/Cli/FallbackRunTest.php for the mutation phase).
     */
    public function testAnExtensionThatRequiresCodeCoverageCollectionRecordsEveryTestInTheFallbackRun(): void
    {
        [$code, $out, $err] = $this->worker('phpunit.extension-coverage.xml');

        self::assertSame(0, $code, "$out\n$err");
        self::assertSame('', $out);
        $recording = json_decode((string) file_get_contents($this->cache . '/cache/recording.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(3, $recording['tests']);
        $reason = 'shared process not usable: the PHPUnit extension Fixture\Extension\RequiresCoverage, which requires'
            . ' code coverage collection; the PHPUnit extension Fixture\Extension\AlsoRequiresCoverage, which requires code'
            . ' coverage collection';
        foreach ($recording['tests'] as $id => $test) {
            self::assertSame($reason, $test['fallback'] ?? null, $id);
            self::assertStringContainsString("Moved to the fallback run: $id ($reason)\n", $err);
        }
        self::assertArrayHasKey('outsidePoints', $recording);
        self::assertArrayHasKey('outsideProbes', $recording);
    }

    /** Started directly on a directory with no vendor/autoload.php, the worker says so instead of a raw fatal error. */
    public function testAProjectWithoutAnAutoloaderIsRefusedWithExitCode3(): void
    {
        $project = $this->cache . '/no-vendor';
        mkdir($project);
        file_put_contents($project . '/phpunit.xml', '<phpunit/>');

        [$code, $out, $err] = self::php(
            [self::root() . '/bin/strain-worker', 'record', $project, 'phpunit.xml', $this->cache . '/cache'],
            ['-d', 'opcache.enable_cli=0'],
        );

        self::assertSame(3, $code, "$out\n$err");
        self::assertSame(
            realpath($project) . '/vendor/autoload.php was not found: the configuration file must be in the project root,'
                . " next to vendor/ (a custom Composer vendor-dir is not supported).\n",
            $err,
        );
        self::assertFileDoesNotExist($this->cache . '/cache/recording.json');
    }

    public function testMissingExtensionsAreDetected(): void
    {
        self::assertSame([], RecordRun::missingExtensions(['Core', 'pcntl', 'POSIX']));
        self::assertSame(['pcntl'], RecordRun::missingExtensions(['Core', 'posix']));
        self::assertSame(['pcntl', 'posix'], RecordRun::missingExtensions([]));
    }

    public function testWorkerRefusesToRunWithOpcacheEnabledForCli(): void
    {
        if (!extension_loaded('Zend OPcache')) {
            self::markTestSkipped('opcache is not loaded');
        }

        [$code, , $err] = self::php(
            [self::root() . '/bin/strain-worker', 'record', self::root() . '/tests/fixtures/project', 'phpunit.xml', $this->cache . '/cache'],
            ['-d', 'opcache.enable_cli=1'],
        );

        self::assertSame(3, $code);
        self::assertStringContainsString('opcache.enable_cli=0', $err);
    }

    /** @return array{tests: array<string, array<string, mixed>>, outsidePoints: list<int>} */
    private function record(string $config): array
    {
        [$code, $out, $err] = $this->worker($config);
        self::assertSame(0, $code, "worker failed:\n$out\n$err");
        self::assertSame('', $out);
        self::assertSame('', $err);

        return json_decode((string) file_get_contents($this->cache . '/cache/recording.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array{int, string, string} */
    private function worker(string $config): array
    {
        return self::php([
            self::root() . '/bin/strain-worker', 'record', self::root() . '/tests/fixtures/project', $config, $this->cache . '/cache',
        ], ['-d', 'opcache.enable_cli=0']);
    }

    /** @return list<array<string, mixed>> */
    private function mutantsOnLine(string $needle): array
    {
        $lines = file(self::root() . '/tests/fixtures/project/src/Calc.php');
        foreach ($lines as $i => $text) {
            if (str_contains($text, $needle)) {
                return array_values(array_filter($this->mutants, static fn (array $m): bool => $m['line'] === $i + 1 && $m['state'] === 'ok'));
            }
        }
        self::fail("no line containing $needle");
    }

    /** @return list<int> */
    private function idsOnLine(string $needle): array
    {
        return array_map(static fn (array $m): int => $m['id'], $this->mutantsOnLine($needle));
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param list<string> $args script and its arguments
     * @param list<string> $phpArgs
     * @param string|null $cwd working directory of the process
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private static function php(array $args, array $phpArgs = [], ?string $cwd = null): array
    {
        $process = proc_open([PHP_BINARY, ...$phpArgs, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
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
